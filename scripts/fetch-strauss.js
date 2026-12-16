#!/usr/bin/env node
/**
 * Fetch the pinned Strauss phar into ./bin, refusing it if the checksum differs.
 *
 * Strauss runs from its phar rather than as a dev dependency so that its own
 * dependencies stay out of composer.lock. To upgrade, change both constants: the
 * digest is listed on the release's assets on GitHub.
 */
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const VERSION = '0.31.1';
const SHA256 = '17dc2baf27b9a3f52834e3db729c8365d8915a80e37a087d253cf705387aa887';

const url = `https://github.com/BrianHenryIE/strauss/releases/download/${VERSION}/strauss.phar`;
const target = path.resolve(__dirname, '..', 'bin', 'strauss.phar');

const sha256 = (contents) => crypto.createHash('sha256').update(contents).digest('hex');

async function main() {
  if (fs.existsSync(target) && sha256(fs.readFileSync(target)) === SHA256) {
    console.log(`✓ strauss.phar ${VERSION} already present`);
    return;
  }

  const response = await fetch(url);
  if (!response.ok) {
    throw new Error(`Could not download ${url}: HTTP ${response.status}`);
  }

  const phar = Buffer.from(await response.arrayBuffer());
  const actual = sha256(phar);
  if (actual !== SHA256) {
    throw new Error(`Checksum mismatch for ${url}: expected ${SHA256}, got ${actual}`);
  }

  fs.mkdirSync(path.dirname(target), { recursive: true });
  fs.writeFileSync(target, phar);
  console.log(`✓ Downloaded strauss.phar ${VERSION}`);
}

main().catch((error) => {
  console.error(`✗ ${error.message}`);
  process.exit(1);
});
