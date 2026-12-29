<?php
/**
 * Aucteeno Main Class
 *
 * Main plugin class that acts as a singleton container for dependencies.
 *
 * @package Aucteeno
 * @since 1.0.0
 */

namespace The_Another\Plugin\Aucteeno;

use Exception;

/**
 * Class Aucteeno
 *
 * Main plugin class with singleton pattern for dependency access.
 */
class Aucteeno {

	/**
	 * Plugin instance.
	 *
	 * @var Aucteeno|null
	 */
	private static ?Aucteeno $instance = null;

	/**
	 * Container instance.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Get the plugin instance.
	 *
	 * @return Aucteeno Plugin instance.
	 */
	public static function get_instance(): Aucteeno {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor to prevent direct instantiation.
	 */
	private function __construct() {
		// Prevent direct instantiation.
	}

	/**
	 * Start the plugin initialization.
	 *
	 * @throws Exception If a service cannot be registered or retrieved from the container.
	 *
	 * @since 1.0.0
	 */
	public function start(): void {
		// Initialize container.
		$this->container = Container::get_instance();

		// Register database services.
		$this->register_database_services();

		// Initialize database tables.
		Database\Database::maybe_migrate();

		// Register taxonomies on init hook to ensure rewrite object is available.
		add_action( 'init', array( $this, 'register_taxonomies' ), 10 );

		// Register Gutenberg blocks on init hook.
		add_action( 'init', array( $this, 'register_blocks' ), 10 );

		// Register product types.
		$this->register_product_types();

		// Register datastores.
		$this->register_datastores();

		// Initialize admin components.
		$this->register_admin_fields();
		$this->register_settings();

		// Initialize permalinks.
		$this->register_permalinks();

		// Initialize breadcrumbs.
		$this->register_breadcrumbs();

		// Register REST API on rest_api_init hook to ensure REST infrastructure is available.
		add_action( 'rest_api_init', array( $this, 'register_rest_api' ) );

		// Initialize query orderer for custom ordering.
		$this->register_query_orderer();

		// Initialize bidding status reconciler.
		$this->register_status_reconciler();

		// Register query loop empty message service.
		$this->register_query_loop_empty_message();

		// Register Aucteeno Search services.
		$this->register_search_services();

		// Register salebill accordion services.
		$this->register_salebill_services();
		$this->register_ended_listing_message();

		// Refresh the rewrite rules behind the category and tag archive URLs.
		( new Permalinks\Term_Permalinks( $this->container->get_hook_manager() ) )->init();

		// Register the category/tag term index services.
		$this->register_term_index_services();
	}

	/**
	 * Register database service singletons.
	 *
	 * @since TBD
	 */
	private function register_database_services(): void {
		$this->container->register(
			'database_items',
			function () {
				return new Database\Database_Items();
			},
			true // Singleton.
		);

		$this->container->register(
			'database_auctions',
			function () {
				return new Database\Database_Auctions();
			},
			true // Singleton.
		);
	}

	/**
	 * Register taxonomies.
	 *
	 * @since 1.0.0
	 */
	public function register_taxonomies(): void {
		Taxonomies\Taxonomy_Auction_Type::register();
		Taxonomies\Taxonomy_Location::register();
		Taxonomies\Taxonomy_Auction_Bidding_Status::register();
		Taxonomies\Taxonomy_Category::register();
		Taxonomies\Taxonomy_Tag::register();
	}

	/**
	 * Register Gutenberg blocks.
	 *
	 * @since 1.0.0
	 */
	public function register_blocks(): void {
		Blocks::register();
	}

	/**
	 * Register product types.
	 *
	 * @throws Exception If product type services cannot be registered or instantiated.
	 *
	 * @since 1.0.0
	 */
	private function register_product_types(): void {

		// Register Product_Type_Register_Auction with lazy loading.
		$this->container->register(
			'product_type_register_auction',
			function ( Container $c ) {
				return new Product_Types\Product_Type_Register_Auction( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Register Product_Type_Register_Item with lazy loading.
		$this->container->register(
			'product_type_register_item',
			function ( Container $c ) {
				return new Product_Types\Product_Type_Register_Item( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Initialize product type registers (triggers lazy instantiation).
		$this->container->get( 'product_type_register_auction' )->register();
		$this->container->get( 'product_type_register_item' )->register();
	}

	/**
	 * Register datastores.
	 *
	 * @since 1.0.0
	 */
	private function register_datastores(): void {
		$hook_manager = $this->container->get_hook_manager();

		// Register product class filter.
		$hook_manager->register_filter(
			'woocommerce_product_class',
			function ( $classname, $product_type ) {
				if ( Product_Types\Product_Auction::PRODUCT_TYPE === $product_type ) {
					return Product_Types\Product_Auction::class;
				}
				if ( Product_Types\Product_Item::PRODUCT_TYPE === $product_type ) {
					return Product_Types\Product_Item::class;
				}
				return $classname;
			},
			10,
			2
		);

		// Register custom datastores via woocommerce_data_stores filter.
		// WooCommerce resolves datastore keys as 'product-{product_type}'.
		$hook_manager->register_filter(
			'woocommerce_data_stores',
			function ( $stores ) {
				// Map product-aucteeno-ext-auction to our custom datastore class.
				$auction_store_key            = 'product-' . Product_Types\Product_Auction::PRODUCT_TYPE;
				$stores[ $auction_store_key ] = Product_Types\Datastores\Datastore_Auction::class;

				// Map product-aucteeno-ext-item to our custom item datastore class.
				$item_store_key            = 'product-' . Product_Types\Product_Item::PRODUCT_TYPE;
				$stores[ $item_store_key ] = Product_Types\Datastores\Datastore_Item::class;

				return $stores;
			},
			10,
			1
		);
	}

	/**
	 * Register admin fields.
	 *
	 * @throws Exception If admin field services cannot be registered or instantiated.
	 *
	 * @since 1.0.0
	 */
	private function register_admin_fields(): void {

		// Register Meta_Fields_Auction with lazy loading.
		$this->container->register(
			'meta_fields_auction',
			function ( Container $c ) {
				return new Admin\Custom_Fields_Auction( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Register Meta_Fields_Item with lazy loading.
		$this->container->register(
			'meta_fields_item',
			function ( Container $c ) {
				return new Admin\Custom_Fields_Item( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Register Item_Parent_Relationship with lazy loading.
		$this->container->register(
			'item_parent_relationship',
			function ( Container $c ) {
				return new Admin\Item_Parent_Relationship( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Register Product_Type_Filter with lazy loading.
		$this->container->register(
			'product_type_filter',
			function ( Container $c ) {
				return new Admin\Product_Type_Filter( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Register Product_Tab_Aucteeno with lazy loading.
		$this->container->register(
			'product_tab_aucteeno',
			function ( Container $c ) {
				return new Admin\Product_Tab_Aucteeno( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Register Disable_Reviews_Comments with lazy loading.
		$this->container->register(
			'disable_reviews_comments',
			function ( Container $c ) {
				return new Admin\Disable_Reviews_Comments( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Register HPS_Sync_Handler with lazy loading.
		$this->container->register(
			'hps_sync_handler',
			function ( Container $c ) {
				return new Services\HPS_Sync_Handler( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Initialize services (triggers lazy instantiation).
		$this->container->get( 'meta_fields_auction' )->init();
		$this->container->get( 'meta_fields_item' )->init();
		$this->container->get( 'item_parent_relationship' )->init();
		$this->container->get( 'product_type_filter' )->init();
		$this->container->get( 'product_tab_aucteeno' )->init();
		$this->container->get( 'disable_reviews_comments' )->init();
		$this->container->get( 'hps_sync_handler' )->init();
	}

	/**
	 * Register settings.
	 *
	 * @throws Exception If the settings service cannot be registered or instantiated.
	 *
	 * @since 1.0.0
	 */
	private function register_settings(): void {

		// Register Settings with lazy loading.
		$this->container->register(
			'settings',
			function ( Container $c ) {
				return new Admin\Settings( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Initialize Settings (triggers lazy instantiation).
		$this->container->get( 'settings' )->init();
	}

	/**
	 * Register permalinks.
	 *
	 * @throws Exception If the permalinks service cannot be registered or instantiated.
	 *
	 * @since 1.0.0
	 */
	private function register_permalinks(): void {
		// Register Auction_Item_Permalinks with lazy loading.
		$this->container->register(
			'permalinks',
			function ( Container $c ) {
				return new Permalinks\Auction_Item_Permalinks( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Initialize Permalinks (triggers lazy instantiation).
		$this->container->get( 'permalinks' )->init();
	}

	/**
	 * Register breadcrumbs.
	 *
	 * @throws Exception If the breadcrumbs service cannot be registered or instantiated.
	 *
	 * @since 1.0.0
	 */
	private function register_breadcrumbs(): void {
		// Register Breadcrumbs with lazy loading.
		$this->container->register(
			'breadcrumbs',
			function ( Container $c ) {
				return new Breadcrumbs( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Initialize Breadcrumbs (triggers lazy instantiation).
		$this->container->get( 'breadcrumbs' )->init();
	}

	/**
	 * Register REST API.
	 *
	 * @since 1.0.0
	 */
	public function register_rest_api(): void {
		$rest_controller = new REST_API\REST_Controller();
		$rest_controller->register_routes();
		add_filter( 'rest_post_dispatch', array( $rest_controller, 'prevent_error_caching' ), 10, 3 );
	}

	/**
	 * Register query orderer for custom ordering.
	 *
	 * @since 2.2.0
	 */
	private function register_query_orderer(): void {
		$query_orderer = new Database\Query_Orderer();
		$query_orderer->init();
	}

	/**
	 * Register status reconciler for periodic bidding status correction.
	 *
	 * @throws Exception If service cannot be registered.
	 * @since 1.1.0
	 */
	private function register_status_reconciler(): void {
		$this->container->register(
			'status_reconciler',
			function ( Container $c ) {
				return new Services\Status_Reconciler(
					$c->get_hook_manager(),
					$c->get( 'database_auctions' ),
					$c->get( 'database_items' )
				);
			},
			true // Singleton.
		);

		$this->container->get( 'status_reconciler' )->init();
	}

	/**
	 * Register the query loop empty message service.
	 *
	 * @since TBD
	 */
	private function register_query_loop_empty_message(): void {
		$this->container->register(
			'query_loop_empty_message',
			function ( Container $c ) {
				return new Blocks\Query_Loop_Empty_Message( $c->get_hook_manager() );
			},
			true // Singleton.
		);
	}

	/**
	 * Register the term index maintenance, rebuild, count and CLI services.
	 *
	 * @throws Exception If a service cannot be registered or retrieved from the container.
	 * @since TBD
	 */
	private function register_term_index_services(): void {
		$this->container->register(
			'term_index_sync',
			function ( Container $c ) {
				return new Services\Term_Index_Sync( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		$this->container->register(
			'term_index_rebuilder',
			function ( Container $c ) {
				return new Services\Term_Index_Rebuilder( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		$this->container->register(
			'term_count_provider',
			function () {
				return new Services\Term_Count_Provider();
			},
			true // Singleton.
		);

		$this->container->register(
			'term_write_guard',
			function ( Container $c ) {
				return new Services\Term_Write_Guard( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		$this->container->get( 'term_write_guard' )->init();
		$this->container->get( 'term_index_sync' )->init();
		$this->container->get( 'term_index_rebuilder' )->init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'aucteeno term-index', CLI\Term_Index_Command::class );
		}
	}

	/**
	 * Register Aucteeno Search block services.
	 *
	 * @since TBD
	 */
	private function register_search_services(): void {
		$this->container->register(
			'search_count_provider',
			function ( Container $c ) {
				return new Services\Search_Count_Provider( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		$this->container->register(
			'search_block_service',
			function ( Container $c ) {
				return new Services\Search_Block_Service( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		$this->container->register(
			'location_count_provider',
			function ( Container $c ) {
				return new Services\Location_Count_Provider( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		$this->container->register(
			'core_search_redirect',
			function ( Container $c ) {
				return new Services\Core_Search_Redirect( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		$this->container->register(
			'product_api_scope',
			function ( Container $c ) {
				return new Services\Product_Api_Scope( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		$this->container->get( 'search_count_provider' )->init();
		$this->container->get( 'search_block_service' )->init();
		$this->container->get( 'core_search_redirect' )->init();
		$this->container->get( 'product_api_scope' )->init();
		$this->container->get( 'location_count_provider' )->init();
	}

	/**
	 * Register salebill accordion services.
	 *
	 * @since TBD
	 */
	private function register_salebill_services(): void {
		$this->container->register(
			'salebill_accordion_open_state',
			function ( Container $c ) {
				return new Blocks\Salebill_Accordion_Open_State( $c->get_hook_manager() );
			},
			true // Singleton.
		);

		// Initialize service (triggers lazy instantiation).
		$this->container->get( 'salebill_accordion_open_state' )->init();
	}

	/**
	 * Register the message shown on ended lot and auction pages.
	 *
	 * @throws Exception If the service cannot be registered or retrieved from the container.
	 * @since TBD
	 */
	private function register_ended_listing_message(): void {
		$this->container->register(
			'ended_listing_message',
			function ( Container $c ) {
				return new Blocks\Ended_Listing_Message( $c->get_hook_manager(), $c->get( 'database_auctions' ) );
			},
			true // Singleton.
		);

		$this->container->get( 'ended_listing_message' )->init();
	}

	/**
	 * Get meta fields auction instance.
	 *
	 * @return Admin\Custom_Fields_Auction|null Meta fields auction instance.
	 *
	 * @throws Exception If the meta_fields_auction service is not found in the container.
	 *
	 * @since 1.0.0
	 */
	public function get_meta_fields_auction(): ?Admin\Custom_Fields_Auction {
		return $this->container?->get( 'meta_fields_auction' );
	}

	/**
	 * Get meta fields item instance.
	 *
	 * @return Admin\Custom_Fields_Item|null Meta fields item instance.
	 *
	 * @throws Exception If the meta_fields_item service is not found in the container.
	 *
	 * @since 1.0.0
	 */
	public function get_meta_fields_item(): ?Admin\Custom_Fields_Item {
		return $this->container?->get( 'meta_fields_item' );
	}

	/**
	 * Prevent cloning of the instance.
	 */
	private function __clone() {
		// Prevent cloning.
	}

	/**
	 * Prevent unserialization of the instance.
	 *
	 * @throws Exception Always, to prevent unserialization of the singleton.
	 */
	public function __wakeup() {
		throw new Exception( 'Cannot unserialize singleton' );
	}
}
