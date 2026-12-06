const assert = require('assert');
const crypto = require('crypto');
const { ethers } = require('ethers');
const bitcoin = require('bitcoinjs-lib');
const ecc = require('@bitcoinerlab/secp256k1');
const { BIP32Factory } = require('bip32');
const { TronWeb } = require('tronweb');
const cfg = require('../src/config');
const tronChain = require('../src/chains/tron');
const btcChain = require('../src/chains/btc');
const solChain = require('../src/chains/sol');

const bip32 = BIP32Factory(ecc);

async function run() {
  const m = ethers.Mnemonic.fromEntropy(crypto.randomBytes(32));
  const seed = Buffer.from(m.computeSeed().slice(2), 'hex');

  // 1. EVM XPUB derivation === Private seed derivation
  const root = ethers.HDNodeWallet.fromMnemonic(m, "m/44'/60'/0'/0");
  const xpub = root.neuter().extendedKey;
  const pubNode = ethers.HDNodeWallet.fromExtendedKey(xpub);
  assert.strictEqual(pubNode.privateKey, undefined, 'XPUB must not expose privateKey');
  for (const idx of [0, 1, 2, 42, 9999]) {
    assert.strictEqual(pubNode.deriveChild(idx).address, root.deriveChild(idx).address);
  }

  // 2. TRON XPUB derivation === Private seed derivation
  const tronXpub = bip32.fromSeed(seed).derivePath("m/44'/195'/0'/0").neutered().toBase58();
  const tronPubNode = bip32.fromBase58(tronXpub);
  for (const idx of [0, 1, 5]) {
    const privChild = bip32.fromSeed(seed).derivePath(`m/44'/195'/0'/0/${idx}`);
    const privAddr = TronWeb.address.fromPrivateKey(Buffer.from(privChild.privateKey).toString('hex'));
    const uncompressed = ethers.SigningKey.computePublicKey(ethers.hexlify(tronPubNode.derive(idx).publicKey), false);
    const pubAddr = TronWeb.address.fromHex('41' + ethers.keccak256('0x' + uncompressed.slice(4)).slice(-40));
    assert.strictEqual(pubAddr, privAddr, `TRON mismatch at index ${idx}`);
    assert(TronWeb.isAddress(pubAddr), 'Valid TRON address');
  }

  // 3. Bitcoin SegWit XPUB derivation === Private seed derivation
  const btcNet = cfg.IS_MAINNET ? bitcoin.networks.bitcoin : bitcoin.networks.testnet;
  const btcPath = cfg.IS_MAINNET ? "m/84'/0'/0'/0" : "m/84'/1'/0'/0";
  const btcXpub = bip32.fromSeed(seed, btcNet).derivePath(btcPath).neutered().toBase58();
  const btcPubNode = bip32.fromBase58(btcXpub, btcNet);
  for (const idx of [0, 1, 5]) {
    const privChild = bip32.fromSeed(seed, btcNet).derivePath(`${btcPath}/${idx}`);
    const privAddr = bitcoin.payments.p2wpkh({ pubkey: Buffer.from(privChild.publicKey), network: btcNet }).address;
    const pubAddr = bitcoin.payments.p2wpkh({ pubkey: Buffer.from(btcPubNode.derive(idx).publicKey), network: btcNet }).address;
    assert.strictEqual(pubAddr, privAddr, `BTC mismatch at index ${idx}`);
  }

  // 4. Solana SLIP-0010 derivation
  const solHot = solChain.getHotWalletInfo(seed);
  assert(/^[1-9A-HJ-NP-Za-km-z]{32,44}$/.test(solHot.address), 'Valid Solana Base58 address');

  // 5. Verify decimal truncation (never rounds up) and parsing across 6, 8, 9 & 18 decimals
  assert.strictEqual(cfg.formatUnitsTrunc8(ethers.parseUnits('12.123456789999', 18), 18), '12.12345678');
  assert.strictEqual(cfg.formatUnitsTrunc8(ethers.parseUnits('50.5', 6), 6), '50.50000000');
  assert.strictEqual(cfg.formatUnitsTrunc8(123456789n, 9), '0.12345678');
  assert.strictEqual(cfg.parseUnitsSafe('50.12345678', 6).toString(), '50123456');
  assert.strictEqual(cfg.parseUnitsSafe('1.5', 18).toString(), '1500000000000000000');

  // 6. Verify AES-256-GCM multichain keystore & V3 keystore round-trip
  const pwd = crypto.randomBytes(16).toString('hex');
  const enc = cfg.encryptSecretJson({ phrase: m.phrase }, pwd);
  const dec = cfg.decryptSecretJson(enc, pwd);
  assert.strictEqual(dec.phrase, m.phrase);

  const hot = ethers.Wallet.createRandom();
  const ks = await hot.encrypt(pwd);
  const restored = await ethers.Wallet.fromEncryptedJson(ks, pwd);
  assert.strictEqual(restored.address, hot.address);

  // 7. Verify all modules load cleanly
  require('../src/watcher');
  require('../src/signer');
  require('../src/sweeper');
  assert(tronChain && btcChain && solChain);

  console.log('OK: EVM, TRON, BTC, SOL derivations, decimal precision, keystores, and modules verified.');
}

run().catch((err) => {
  console.error('TEST FAILED:', err);
  process.exit(1);
});
