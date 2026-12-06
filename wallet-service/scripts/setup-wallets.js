#!/usr/bin/env node
/**
 * Utilitaire de creation / extension des wallets Self-Custody pour Cotonex :
 * - Installation neuve : `npm run setup-wallets`
 *   Genere les wallets EVM + TRON + Bitcoin + Solana et cree `.env`.
 * - Extension sans perte d'une installation EVM existante : `npm run setup-multichain`
 *   Conserve intactes vos cles EVM (`hot-wallet.json`, `deposit-master.json`, `EVM_*`)
 *   et ajoute uniquement la derivation XPUB TRON/BTC, les adresses publiques SOL et le Hot Wallet TRON/BTC/SOL.
 */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const dotenv = require('dotenv');
const { ethers } = require('ethers');
const bitcoin = require('bitcoinjs-lib');
const ecc = require('@bitcoinerlab/secp256k1');
const { BIP32Factory } = require('bip32');
const cfg = require('../src/config');
const tronChain = require('../src/chains/tron');
const btcChain = require('../src/chains/btc');
const solChain = require('../src/chains/sol');

const bip32 = BIP32Factory(ecc);
const ROOT_DIR = path.resolve(__dirname, '../..');
const KEYSTORE_DIR = path.resolve(__dirname, '../keystore');
const ENV_PATH = path.join(ROOT_DIR, '.env');
const ENV_EXAMPLE = path.join(ROOT_DIR, '.env.example');

function upsertEnv(envText, updates) {
  let out = envText;
  for (const [k, v] of Object.entries(updates)) {
    const re = new RegExp(`^${k}=.*$`, 'm');
    if (re.test(out)) {
      out = out.replace(re, `${k}=${v}`);
    } else {
      out += `\n${k}=${v}`;
    }
  }
  return out;
}

function generateSolPublicAddresses(depositSeed, count = 2000) {
  const { Keypair } = require('@solana/web3.js');
  const { derivePath } = require('ed25519-hd-key');
  const seedHex = depositSeed.toString('hex');
  const map = {};
  for (let i = 0; i < count; i++) {
    const { key } = derivePath(`m/44'/501'/${i}'/0'`, seedHex);
    map[String(i)] = Keypair.fromSeed(key).publicKey.toBase58();
  }
  return map;
}

async function main() {
  const force = process.argv.includes('--force');
  const addChains = process.argv.includes('--add-chains');
  fs.mkdirSync(KEYSTORE_DIR, { recursive: true });

  if (fs.existsSync(ENV_PATH)) {
    dotenv.config({ path: ENV_PATH, override: true });
  }

  const hotPath = path.join(KEYSTORE_DIR, 'hot-wallet.json');
  const depPath = path.join(KEYSTORE_DIR, 'deposit-master.json');
  const mcHotPath = path.join(KEYSTORE_DIR, 'hot-multichain.json');
  const solAddrPath = path.join(KEYSTORE_DIR, 'sol-addresses.json');

  let envContent = fs.existsSync(ENV_PATH)
    ? fs.readFileSync(ENV_PATH, 'utf8')
    : fs.readFileSync(ENV_EXAMPLE, 'utf8');

  let depMnemonic;
  let depPassword = process.env.DEPOSIT_WALLET_PASSWORD || '';
  let evmHotAddress = process.env.EVM_HOT_WALLET_ADDRESS || '';
  let evmXpub = process.env.EVM_DEPOSIT_XPUB || '';
  let evmHotMnemonicPhrase = null;
  let createdFreshDeposit = false;

  if (addChains) {
    if (!fs.existsSync(depPath) || !depPassword) {
      console.error('deposit-master.json ou DEPOSIT_WALLET_PASSWORD introuvable. Lancez sans --add-chains pour une base neuve.');
      process.exit(1);
    }
    const enc = JSON.parse(fs.readFileSync(depPath, 'utf8'));
    const dec = cfg.decryptSecretJson(enc, depPassword);
    depMnemonic = ethers.Mnemonic.fromPhrase(dec.phrase);
    console.log('Mode --add-chains : conservation de votre Hot Wallet EVM et de votre Deposit Master existants.\n');
  } else {
    if (!force && (fs.existsSync(hotPath) || fs.existsSync(depPath))) {
      console.error('Des keystores existent deja dans wallet-service/keystore/.');
      console.error('Pour ajouter TRON/BTC/SOL sans toucher a vos fonds EVM : npm run setup-multichain');
      console.error('Ou utilisez --force UNIQUEMENT s il n y a aucun fonds dessus.');
      process.exit(1);
    }
    console.log('Generation des portefeuilles Self-Custody (24 mots + chiffrement fort)...\n');
    depMnemonic = ethers.Mnemonic.fromEntropy(crypto.randomBytes(32));
    const depAccount = ethers.HDNodeWallet.fromMnemonic(depMnemonic, "m/44'/60'/0'/0");
    evmXpub = depAccount.neuter().extendedKey;
    depPassword = crypto.randomBytes(24).toString('hex');
    const depEncrypted = cfg.encryptSecretJson(
      { phrase: depMnemonic.phrase, path: "m/44'/60'/0'/0", xpub: evmXpub },
      depPassword
    );
    fs.writeFileSync(depPath, JSON.stringify(depEncrypted, null, 2), { mode: 0o600 });
    createdFreshDeposit = true;

    const hotMnemonic = ethers.Mnemonic.fromEntropy(crypto.randomBytes(32));
    evmHotMnemonicPhrase = hotMnemonic.phrase;
    const hotWallet = ethers.HDNodeWallet.fromMnemonic(hotMnemonic, "m/44'/60'/0'/0/0");
    evmHotAddress = hotWallet.address;
    const hotPassword = crypto.randomBytes(24).toString('hex');
    const hotKeystoreJson = await hotWallet.encrypt(hotPassword);
    fs.writeFileSync(hotPath, hotKeystoreJson, { mode: 0o600 });

    envContent = upsertEnv(envContent, {
      SECRET: crypto.randomBytes(32).toString('hex'),
      WALLET_API_SECRET: crypto.randomBytes(32).toString('hex'),
      EVM_DEPOSIT_XPUB: evmXpub,
      EVM_HOT_WALLET_ADDRESS: evmHotAddress,
      HOT_WALLET_KEYSTORE: './keystore/hot-wallet.json',
      HOT_WALLET_PASSWORD: hotPassword,
      DEPOSIT_WALLET_KEYSTORE: './keystore/deposit-master.json',
      DEPOSIT_WALLET_PASSWORD: depPassword,
    });
  }

  // Derivation lecture seule TRON, Bitcoin, Solana depuis la meme phrase Deposit Master
  const depSeed = Buffer.from(depMnemonic.computeSeed().slice(2), 'hex');
  const btcNet = cfg.IS_MAINNET ? bitcoin.networks.bitcoin : bitcoin.networks.testnet;
  const btcPath = cfg.IS_MAINNET ? "m/84'/0'/0'/0" : "m/84'/1'/0'/0";

  const tronXpub = bip32.fromSeed(depSeed).derivePath("m/44'/195'/0'/0").neutered().toBase58();
  const btcXpub = bip32.fromSeed(depSeed, btcNet).derivePath(btcPath).neutered().toBase58();

  console.log('Export des adresses publiques Solana (0..1999, sans aucune cle privee)...');
  const solMap = generateSolPublicAddresses(depSeed, 2000);
  fs.writeFileSync(solAddrPath, JSON.stringify(solMap), { mode: 0o600 });

  // Hot Wallet Multi-chaine (TRON / BTC / SOL)
  let mcHotPhrase = null;
  let mcPassword = process.env.HOT_MULTICHAIN_PASSWORD || '';
  if (!fs.existsSync(mcHotPath) || force) {
    const mcMnemonic = ethers.Mnemonic.fromEntropy(crypto.randomBytes(32));
    mcHotPhrase = mcMnemonic.phrase;
    mcPassword = crypto.randomBytes(24).toString('hex');
    const mcEnc = cfg.encryptSecretJson({ phrase: mcHotPhrase }, mcPassword);
    fs.writeFileSync(mcHotPath, JSON.stringify(mcEnc, null, 2), { mode: 0o600 });
  } else {
    const mcEnc = JSON.parse(fs.readFileSync(mcHotPath, 'utf8'));
    mcHotPhrase = cfg.decryptSecretJson(mcEnc, mcPassword).phrase;
  }

  const mcSeed = Buffer.from(ethers.Mnemonic.fromPhrase(mcHotPhrase).computeSeed().slice(2), 'hex');
  const tronHot = tronChain.getHotWalletInfo(mcSeed).address;
  const btcHot = btcChain.getHotWalletInfo(mcSeed).address;
  const solHot = solChain.getHotWalletInfo(mcSeed).address;

  envContent = upsertEnv(envContent, {
    TRON_DEPOSIT_XPUB: tronXpub,
    TRON_HOT_WALLET_ADDRESS: tronHot,
    BTC_DEPOSIT_XPUB: btcXpub,
    BTC_HOT_WALLET_ADDRESS: btcHot,
    SOL_ADDRESSES_FILE: './keystore/sol-addresses.json',
    SOL_HOT_WALLET_ADDRESS: solHot,
    HOT_MULTICHAIN_KEYSTORE: './keystore/hot-multichain.json',
    HOT_MULTICHAIN_PASSWORD: mcPassword,
  });
  fs.writeFileSync(ENV_PATH, envContent, { mode: 0o600 });

  console.log('\n======================================================================');
  console.log('  WALLETS SELF-CUSTODY MULTI-CHAINES CONFIGURES');
  console.log('======================================================================');
  console.log(`Mode reseau               : ${cfg.NETWORK_MODE.toUpperCase()}`);
  console.log(`Hot Wallet EVM (inchange) : ${evmHotAddress}`);
  console.log(`Hot Wallet TRON           : ${tronHot}`);
  console.log(`Hot Wallet Bitcoin        : ${btcHot}`);
  console.log(`Hot Wallet Solana         : ${solHot}`);
  console.log(`Adresses SOL exportees    : 2000 (lecture seule -> sol-addresses.json)`);
  console.log(`Fichier .env mis a jour   : ${ENV_PATH}`);
  console.log('----------------------------------------------------------------------');
  if (createdFreshDeposit) {
    console.log('[1] Phrase 24 mots — DEPOSIT MASTER (toutes chaines) :');
    console.log(`    ${depMnemonic.phrase}\n`);
  }
  if (evmHotMnemonicPhrase) {
    console.log('[2] Phrase 24 mots — HOT WALLET EVM :');
    console.log(`    ${evmHotMnemonicPhrase}\n`);
  }
  if (mcHotPhrase && (!addChains || !process.env.HOT_MULTICHAIN_PASSWORD)) {
    console.log('[3] Phrase 24 mots — HOT WALLET TRON / BTC / SOL (NOTEZ HORS-LIGNE) :');
    console.log(`    ${mcHotPhrase}\n`);
  }
  console.log('======================================================================');
}

main().catch((err) => {
  console.error('Erreur setup-wallets :', err);
  process.exit(1);
});
