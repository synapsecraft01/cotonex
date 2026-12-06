const path = require('path');
const crypto = require('crypto');
const dotenv = require('dotenv');
const { ethers } = require('ethers');

// Charge le fichier .env racine de Cotonex
dotenv.config({ path: path.resolve(__dirname, '../../.env') });

const NETWORK_MODE = (process.env.NETWORK_MODE || 'testnet').toLowerCase() === 'mainnet' ? 'mainnet' : 'testnet';
const IS_MAINNET = NETWORK_MODE === 'mainnet';

function uniq(list) {
  return [...new Set(list.map((x) => (x || '').trim()).filter(Boolean))];
}

const RPC_LISTS = {
  BSC: IS_MAINNET
    ? uniq([
        process.env.BSC_MAINNET_RPC,
        'https://bsc-rpc.publicnode.com',
        'https://bsc-dataseed.binance.org',
        'https://bsc-dataseed1.defibit.io',
      ])
    : uniq([
        process.env.BSC_TESTNET_RPC,
        'https://bsc-testnet-rpc.publicnode.com',
        'https://data-seed-prebsc-1-s1.bnbchain.org:8545',
        'https://data-seed-prebsc-2-s1.bnbchain.org:8545',
      ]),
  ETH: IS_MAINNET
    ? uniq([
        process.env.ETH_MAINNET_RPC,
        'https://ethereum-rpc.publicnode.com',
        'https://1rpc.io/eth',
      ])
    : uniq([
        process.env.ETH_SEPOLIA_RPC,
        'https://ethereum-sepolia-rpc.publicnode.com',
        'https://1rpc.io/sepolia',
      ]),
  AVAX: IS_MAINNET
    ? uniq([
        process.env.AVAX_MAINNET_RPC,
        'https://avalanche-c-chain-rpc.publicnode.com',
        'https://api.avax.network/ext/bc/C/rpc',
      ])
    : uniq([
        process.env.AVAX_FUJI_RPC,
        'https://avalanche-fuji-c-chain-rpc.publicnode.com',
        'https://api.avax-test.network/ext/bc/C/rpc',
      ]),
};

const CHAIN_IDS = {
  BSC: IS_MAINNET ? 56 : 97,
  ETH: IS_MAINNET ? 1 : 11155111,
  AVAX: IS_MAINNET ? 43114 : 43113,
};

const ERC20_ABI = [
  'function balanceOf(address owner) view returns (uint256)',
  'function decimals() view returns (uint8)',
  'function transfer(address to, uint256 value) returns (bool)',
  'event Transfer(address indexed from, address indexed to, uint256 value)',
];

const TRANSFER_TOPIC = ethers.id('Transfer(address,address,uint256)');

const rpcCursor = new Map();
const providers = new Map();

function getProvider(code) {
  const list = RPC_LISTS[code];
  const chainId = CHAIN_IDS[code];
  if (!list || !list.length || !chainId) throw new Error(`Réseau EVM non configuré : ${code}`);
  const idx = (rpcCursor.get(code) || 0) % list.length;
  const key = `${code}:${idx}`;
  if (!providers.has(key)) {
    const net = new ethers.Network(code, chainId);
    providers.set(key, new ethers.JsonRpcProvider(list[idx], net, { staticNetwork: net, batchMaxCount: 1 }));
  }
  return providers.get(key);
}

function rotateProvider(code) {
  const list = RPC_LISTS[code] || [];
  if (list.length <= 1) return list[0] || '';
  const next = ((rpcCursor.get(code) || 0) + 1) % list.length;
  rpcCursor.set(code, next);
  return list[next];
}

function formatRpcError(err) {
  const nested = err?.info?.error?.message || err?.error?.message;
  const base = err?.shortMessage || err?.message || String(err);
  return nested && !base.includes(nested) ? `${base} (${nested})` : base;
}

/**
 * Calcule des parametres de gas compatibles EIP-1559 (ETH/AVAX) et legacy (BSC)
 * avec une marge de securite pour eviter les rejets "underpriced" ou "insufficient funds".
 */
async function buildFeeOverrides(provider, code) {
  const feeData = await provider.getFeeData();
  const useEip1559 = code !== 'BSC' && feeData.maxFeePerGas != null;

  if (useEip1559) {
    const minPrio = ethers.parseUnits('1', 'gwei');
    const rawPrio = feeData.maxPriorityFeePerGas && feeData.maxPriorityFeePerGas > 0n
      ? feeData.maxPriorityFeePerGas
      : minPrio;
    const maxPriorityFeePerGas = rawPrio > minPrio ? rawPrio : minPrio;
    const baseMax = feeData.maxFeePerGas > maxPriorityFeePerGas ? feeData.maxFeePerGas : maxPriorityFeePerGas * 2n;
    const maxFeePerGas = ((baseMax * 130n) / 100n) + maxPriorityFeePerGas;
    return {
      overrides: { type: 2, maxFeePerGas, maxPriorityFeePerGas },
      effectivePrice: maxFeePerGas,
    };
  }

  const minLegacy = ethers.parseUnits('1', 'gwei');
  const rawGas = feeData.gasPrice && feeData.gasPrice > 0n ? feeData.gasPrice : ethers.parseUnits('3', 'gwei');
  const gasPrice = (rawGas * 125n) / 100n;
  const finalGas = gasPrice > minLegacy ? gasPrice : minLegacy;
  return {
    overrides: { type: 0, gasPrice: finalGas },
    effectivePrice: finalGas,
  };
}

/**
 * Estime le prix du gas reel en temps reel (baseFee + priority ou gasPrice) avec une marge legere de 15 %.
 * Evite de sur-taxer les clients tout en couvrant les variations de blocs.
 */
async function estimateLiveGasPrice(provider, code) {
  const feeData = await provider.getFeeData();
  const minPrio = ethers.parseUnits('1', 'gwei');
  let basePrice = 0n;
  if (code !== 'BSC') {
    try {
      const blk = await provider.getBlock('latest');
      if (blk && blk.baseFeePerGas != null) {
        const rawPrio = feeData.maxPriorityFeePerGas && feeData.maxPriorityFeePerGas > 0n
          ? feeData.maxPriorityFeePerGas
          : minPrio;
        const prio = rawPrio > minPrio ? rawPrio : minPrio;
        basePrice = blk.baseFeePerGas + prio;
      }
    } catch (_) {}
  }
  if (basePrice <= 0n) {
    basePrice = (feeData.gasPrice && feeData.gasPrice > 0n)
      ? feeData.gasPrice
      : (feeData.maxFeePerGas && feeData.maxFeePerGas > 0n ? feeData.maxFeePerGas : ethers.parseUnits('2', 'gwei'));
    if (basePrice < minPrio) basePrice = minPrio;
  }
  const buffered = (basePrice * 115n) / 100n;
  return buffered > 0n ? buffered : minPrio;
}

/**
 * Estime dynamiquement la limite de gas d'un transfert natif (compatible EIP-2780/Glamsterdam
 * ou un nouveau compte vide peut necessiter > 21 000 gas, ainsi que les smart wallets).
 */
async function estimateNativeGasLimit(provider, from, to, value) {
  const probe = value > 0n ? value : 1n;
  try {
    const est = await provider.estimateGas({ from, to, value: probe });
    return (est * 120n) / 100n;
  } catch (_) {
    return 250000n;
  }
}

/**
 * Formate un nombre decimal (string ou number) arrondi au superieur a 8 decimales.
 */
function ceil8(num) {
  const n = Number(num);
  if (!Number.isFinite(n) || n <= 0) return '0.00000000';
  const scaled = Math.ceil(n * 1e8) / 1e8;
  return scaled.toFixed(8);
}

/**
 * Formate un BigInt on-chain vers une chaine decimale tronquee a 8 decimales (jamais arrondie au superieur).
 */
function formatUnitsTrunc8(rawBigInt, decimals) {
  const full = ethers.formatUnits(rawBigInt, decimals);
  const [intPart, fracPart = ''] = full.split('.');
  const frac8 = fracPart.slice(0, 8).padEnd(8, '0');
  return `${intPart}.${frac8}`;
}

/**
 * Convertit une chaine decimale (ex "12.50000000") en BigInt on-chain selon les decimales du token.
 */
function parseUnitsSafe(amountStr, decimals) {
  const s = String(amountStr).trim();
  const [intPart, fracPart = ''] = s.split('.');
  const trimmed = fracPart.length > decimals ? `${intPart}.${fracPart.slice(0, decimals)}` : s;
  return ethers.parseUnits(trimmed, decimals);
}

function resolveServicePath(relOrAbs) {
  if (!relOrAbs) return '';
  return path.isAbsolute(relOrAbs) ? relOrAbs : path.resolve(__dirname, '..', relOrAbs);
}

function encryptSecretJson(payloadObj, password) {
  const salt = crypto.randomBytes(32);
  const iv = crypto.randomBytes(12);
  const key = crypto.scryptSync(password, salt, 32, { N: 16384, r: 8, p: 1 });
  const cipher = crypto.createCipheriv('aes-256-gcm', key, iv);
  const plaintext = Buffer.from(JSON.stringify(payloadObj), 'utf8');
  const ciphertext = Buffer.concat([cipher.update(plaintext), cipher.final()]);
  const tag = cipher.getAuthTag();
  return {
    version: 1,
    cipher: 'aes-256-gcm',
    kdf: 'scrypt',
    salt: salt.toString('hex'),
    iv: iv.toString('hex'),
    tag: tag.toString('hex'),
    ciphertext: ciphertext.toString('hex'),
  };
}

function decryptSecretJson(enc, password) {
  const key = crypto.scryptSync(password, Buffer.from(enc.salt, 'hex'), 32, { N: 16384, r: 8, p: 1 });
  const decipher = crypto.createDecipheriv('aes-256-gcm', key, Buffer.from(enc.iv, 'hex'));
  decipher.setAuthTag(Buffer.from(enc.tag, 'hex'));
  const out = Buffer.concat([decipher.update(Buffer.from(enc.ciphertext, 'hex')), decipher.final()]);
  return JSON.parse(out.toString('utf8'));
}

const TRON_RPC_LIST = uniq(
  IS_MAINNET
    ? [process.env.TRON_MAINNET_RPC, 'https://api.trongrid.io']
    : [process.env.TRON_TESTNET_RPC, 'https://api.shasta.trongrid.io']
);

const BTC_API_LIST = uniq(
  IS_MAINNET
    ? [process.env.BTC_MAINNET_API, 'https://mempool.space/api', 'https://blockstream.info/api']
    : [process.env.BTC_TESTNET_API, 'https://mempool.space/testnet/api', 'https://blockstream.info/testnet/api']
);

const SOL_RPC_LIST = uniq(
  IS_MAINNET
    ? [process.env.SOL_MAINNET_RPC, 'https://api.mainnet-beta.solana.com']
    : [process.env.SOL_TESTNET_RPC, 'https://api.devnet.solana.com']
);

module.exports = {
  NETWORK_MODE,
  IS_MAINNET,
  RPC_LISTS,
  CHAIN_IDS,
  TRON_RPC_LIST,
  TRONGRID_API_KEY: process.env.TRONGRID_API_KEY || '',
  BTC_API_LIST,
  SOL_RPC_LIST,
  ERC20_ABI,
  TRANSFER_TOPIC,
  getProvider,
  rotateProvider,
  formatRpcError,
  buildFeeOverrides,
  estimateLiveGasPrice,
  estimateNativeGasLimit,
  ceil8,
  formatUnitsTrunc8,
  parseUnitsSafe,
  resolveServicePath,
  encryptSecretJson,
  decryptSecretJson,
  DB: {
    host: process.env.DB_HOST || '127.0.0.1',
    port: Number(process.env.DB_PORT || 3306),
    database: process.env.DB_NAME || 'cotonex',
    user: process.env.DB_USER || 'root',
    password: process.env.DB_PASS || '',
  },
  WALLET_API_PORT: Number(process.env.WALLET_API_PORT || 3100),
  SIGNER_API_PORT: Number(process.env.SIGNER_API_PORT || 3101),
  WALLET_API_SECRET: process.env.WALLET_API_SECRET || '',
  CHANGENOW_API_KEY: process.env.CHANGENOW_API_KEY || '',
  EVM_DEPOSIT_XPUB: process.env.EVM_DEPOSIT_XPUB || '',
  EVM_HOT_WALLET_ADDRESS: process.env.EVM_HOT_WALLET_ADDRESS || '',
  EVM_COLD_WALLET_ADDRESS: process.env.EVM_COLD_WALLET_ADDRESS || '',
  TRON_DEPOSIT_XPUB: process.env.TRON_DEPOSIT_XPUB || '',
  TRON_HOT_WALLET_ADDRESS: process.env.TRON_HOT_WALLET_ADDRESS || '',
  BTC_DEPOSIT_XPUB: process.env.BTC_DEPOSIT_XPUB || '',
  BTC_HOT_WALLET_ADDRESS: process.env.BTC_HOT_WALLET_ADDRESS || '',
  SOL_ADDRESSES_FILE: resolveServicePath(process.env.SOL_ADDRESSES_FILE || './keystore/sol-addresses.json'),
  SOL_HOT_WALLET_ADDRESS: process.env.SOL_HOT_WALLET_ADDRESS || '',
  HOT_WALLET_KEYSTORE: resolveServicePath(process.env.HOT_WALLET_KEYSTORE || './keystore/hot-wallet.json'),
  HOT_WALLET_PASSWORD: process.env.HOT_WALLET_PASSWORD || '',
  HOT_MULTICHAIN_KEYSTORE: resolveServicePath(process.env.HOT_MULTICHAIN_KEYSTORE || './keystore/hot-multichain.json'),
  HOT_MULTICHAIN_PASSWORD: process.env.HOT_MULTICHAIN_PASSWORD || '',
  DEPOSIT_WALLET_KEYSTORE: resolveServicePath(process.env.DEPOSIT_WALLET_KEYSTORE || './keystore/deposit-master.json'),
  DEPOSIT_WALLET_PASSWORD: process.env.DEPOSIT_WALLET_PASSWORD || '',
  WATCHER_POLL_MS: Math.max(8000, Number(process.env.WATCHER_POLL_MS || 10000)),
  SIGNER_POLL_MS: Number(process.env.SIGNER_POLL_MS || 5000),
  SWEEPER_POLL_MS: Number(process.env.SWEEPER_POLL_MS || 45000),
};
