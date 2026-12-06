/**
 * WATCHER SELF-CUSTODY (LECTURE SEULE — ZERO CLE PRIVEE)
 * 1. Expose une API locale (127.0.0.1) protegee par X-Wallet-Secret :
 *    - POST /api/derive   : derive l'adresse de depot d'un utilisateur depuis l'XPUB
 *    - POST /api/balances : lit les vrais soldes on-chain du Hot Wallet, Cold Wallet et adresses de depot
 * 2. Scanne les blocs EVM (natifs + logs Transfer filtres par adresse) avec failover multi-RPC.
 * 3. Suit les confirmations, verifie les reorgs et pousse `deposit_chain` vers engine.php.
 */
const http = require('http');
const crypto = require('crypto');
const { ethers } = require('ethers');
const cfg = require('./config');
const { query, setSetting, enqueueCommand } = require('./db');
const tronChain = require('./chains/tron');
const btcChain = require('./chains/btc');
const solChain = require('./chains/sol');

const EXTRA_CHAINS = {
  tron: tronChain,
  utxo: btcChain,
  sol: solChain,
};

let hdPublicNode = null;
const netBackoffUntil = new Map();
let balanceCache = { ts: 0, data: null };
let lastGasRefresh = 0;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/**
 * Met a jour automatiquement asset_networks.deposit_fee et withdraw_fee
 * a partir du vrai prix du gas on-chain (quand auto_gas=1).
 * - Natif (ETH/BNB/AVAX) : 21 000 gas (depot sweep & retrait)
 * - Token ERC-20/BEP-20  : 86 000 gas (depot sweep = top-up + transfer), 65 000 gas (retrait)
 */
async function refreshDynamicGasFees(nets) {
  const priceRows = await query('SELECT base, last_price FROM pairs WHERE quote="USDT"');
  const priceUsdt = { USDT: 1 };
  for (const p of priceRows) priceUsdt[p.base] = Number(p.last_price) || 0;

  for (const net of nets) {
    try {
      const provider = cfg.getProvider(net.code);
      const liveGasWei = await cfg.estimateLiveGasPrice(provider, net.code);
      const ans = await query('SELECT * FROM asset_networks WHERE network=? AND auto_gas=1', [net.code]);
      if (!ans.length) continue;

      const nativeUsd = priceUsdt[net.native_asset] || 0;
      for (const an of ans) {
        let depFeeStr = null;
        let wdFeeStr = null;
        if (Number(an.is_native) === 1) {
          const nativeCost = Number(ethers.formatEther(21000n * liveGasWei));
          depFeeStr = cfg.ceil8(nativeCost);
          wdFeeStr = cfg.ceil8(nativeCost);
        } else {
          const tokenUsd = priceUsdt[an.asset] || 0;
          if (nativeUsd > 0 && tokenUsd > 0) {
            const depNative = Number(ethers.formatEther(86000n * liveGasWei));
            const wdNative = Number(ethers.formatEther(65000n * liveGasWei));
            depFeeStr = cfg.ceil8((depNative * nativeUsd) / tokenUsd);
            wdFeeStr = cfg.ceil8((wdNative * nativeUsd) / tokenUsd);
          }
        }
        if (depFeeStr !== null && wdFeeStr !== null) {
          await query(
            'UPDATE asset_networks SET deposit_fee=?,withdraw_fee=?,gas_updated_at=NOW() WHERE asset=? AND network=? AND auto_gas=1',
            [depFeeStr, wdFeeStr, an.asset, net.code]
          );
        }
      }
    } catch (err) {
      console.error(`[watcher][${net.code}] MAJ gas reel echouee :`, cfg.formatRpcError(err));
    }
  }
}

async function refreshExtraGasFees(extraNets) {
  const priceRows = await query('SELECT base, last_price FROM pairs WHERE quote="USDT"');
  const priceUsdt = { USDT: 1 };
  for (const p of priceRows) priceUsdt[p.base] = Number(p.last_price) || 0;

  for (const net of extraNets) {
    const mod = EXTRA_CHAINS[net.family];
    if (!mod) continue;
    try {
      const ans = await query('SELECT * FROM asset_networks WHERE network=? AND auto_gas=1', [net.code]);
      if (ans.length) await mod.estimateFees(ans, priceUsdt);
    } catch (err) {
      console.error(`[watcher][${net.code}] MAJ frais reseau echouee :`, err.message);
    }
  }
}

function initXpub() {
  if (!cfg.EVM_DEPOSIT_XPUB) {
    throw new Error('EVM_DEPOSIT_XPUB manquant dans .env. Lancez d abord : npm run setup-wallets');
  }
  hdPublicNode = ethers.HDNodeWallet.fromExtendedKey(cfg.EVM_DEPOSIT_XPUB);
  if (hdPublicNode.privateKey) {
    throw new Error('SECURITE : watcher.js refuse une cle privee etendue (xprv). Utilisez uniquement un XPUB.');
  }
  console.log(`[watcher] XPUB chargee (mode=${cfg.NETWORK_MODE}, lecture seule)`);
}

function deriveEvmAddress(index) {
  const idx = Number(index);
  if (!Number.isInteger(idx) || idx < 0 || idx >= 0x80000000) {
    throw new Error('Index de derivation invalide');
  }
  return hdPublicNode.deriveChild(idx).address;
}

function safeEqual(a, b) {
  const ba = Buffer.from(String(a || ''), 'utf8');
  const bb = Buffer.from(String(b || ''), 'utf8');
  if (ba.length !== bb.length || ba.length === 0) return false;
  return crypto.timingSafeEqual(ba, bb);
}

async function readAssetBalance(provider, an, address) {
  if (!address || !ethers.isAddress(address)) return '0.00000000';
  if (Number(an.is_native) === 1) {
    const raw = await provider.getBalance(address);
    return cfg.formatUnitsTrunc8(raw, Number(an.decimals));
  }
  const contract = cfg.IS_MAINNET ? an.contract_mainnet : an.contract_testnet;
  if (!contract || !ethers.isAddress(contract)) return '0.00000000';
  const token = new ethers.Contract(contract, cfg.ERC20_ABI, provider);
  const raw = await token.balanceOf(address);
  return cfg.formatUnitsTrunc8(raw, Number(an.decimals));
}

async function fetchLiveBalances(forceRefresh = false) {
  if (!forceRefresh && balanceCache.data && Date.now() - balanceCache.ts < 20000) {
    return balanceCache.data;
  }
  const nets = await query('SELECT code, name, family, native_asset, explorer_testnet, explorer_mainnet FROM networks WHERE active=1 ORDER BY code');
  const ans = await query('SELECT * FROM asset_networks ORDER BY network, asset');
  const depAddrs = await query('SELECT DISTINCT network, address FROM deposit_addresses LIMIT 100');
  const depByNet = new Map();
  for (const r of depAddrs) {
    if (!depByNet.has(r.network)) depByNet.set(r.network, []);
    depByNet.get(r.network).push(r.address);
  }

  const hotAddr = cfg.EVM_HOT_WALLET_ADDRESS && ethers.isAddress(cfg.EVM_HOT_WALLET_ADDRESS) ? ethers.getAddress(cfg.EVM_HOT_WALLET_ADDRESS) : '';
  const coldRows = await query('SELECT k, v FROM settings WHERE k IN ("cold_wallet_address","cold_wallet_tron","cold_wallet_btc","cold_wallet_sol")');
  const coldMap = {};
  for (const cr of coldRows) coldMap[cr.k] = (cr.v || '').trim();
  const rawColdEvm = coldMap.cold_wallet_address || cfg.EVM_COLD_WALLET_ADDRESS || '';
  const coldAddr = rawColdEvm && ethers.isAddress(rawColdEvm) ? ethers.getAddress(rawColdEvm) : '';

  const hotByFam = {
    evm: hotAddr,
    tron: cfg.TRON_HOT_WALLET_ADDRESS || '',
    utxo: cfg.BTC_HOT_WALLET_ADDRESS || '',
    sol: cfg.SOL_HOT_WALLET_ADDRESS || '',
  };
  const coldByFam = {
    evm: coldAddr,
    tron: coldMap.cold_wallet_tron || '',
    utxo: coldMap.cold_wallet_btc || '',
    sol: coldMap.cold_wallet_sol || '',
  };

  const rows = [];
  for (const net of nets) {
    const netAns = ans.filter((a) => a.network === net.code);
    const addrs = depByNet.get(net.code) || [];
    const famHot = hotByFam[net.family] || '';
    const famCold = coldByFam[net.family] || '';

    for (const an of netAns) {
      let hotBal = '0.00000000';
      let coldBal = '0.00000000';
      let depBal = '0.00000000';
      let errMsg = '';
      try {
        if (net.family === 'evm') {
          const provider = cfg.getProvider(net.code);
          hotBal = await readAssetBalance(provider, an, famHot);
          if (famCold) coldBal = await readAssetBalance(provider, an, famCold);
          let depSum = 0n;
          const decimals = Number(an.decimals);
          for (const da of addrs) {
            if (Number(an.is_native) === 1) {
              depSum += await provider.getBalance(da);
            } else {
              const c = cfg.IS_MAINNET ? an.contract_mainnet : an.contract_testnet;
              if (c && ethers.isAddress(c)) {
                const token = new ethers.Contract(c, cfg.ERC20_ABI, provider);
                depSum += await token.balanceOf(da);
              }
            }
          }
          depBal = cfg.formatUnitsTrunc8(depSum, decimals);
        } else {
          const mod = EXTRA_CHAINS[net.family];
          if (mod) {
            if (famHot) hotBal = await mod.readBalance(an, famHot);
            if (famCold) coldBal = await mod.readBalance(an, famCold);
            let depSum = 0;
            for (const da of addrs) {
              depSum += Number(await mod.readBalance(an, da));
            }
            depBal = (Math.floor(depSum * 1e8 + 1e-9) / 1e8).toFixed(8);
          }
        }
      } catch (err) {
        errMsg = cfg.formatRpcError(err);
        if (net.family === 'evm') cfg.rotateProvider(net.code);
        else if (EXTRA_CHAINS[net.family]) EXTRA_CHAINS[net.family].rotateRpc();
      }
      rows.push({
        network: net.code,
        asset: an.asset,
        hot: hotBal,
        cold: coldBal,
        deposit_addrs: depBal,
        error: errMsg,
      });
    }
  }

  const data = {
    mode: cfg.NETWORK_MODE,
    hot_address: hotAddr,
    cold_address: coldAddr,
    updated_at: new Date().toISOString(),
    rows,
  };
  balanceCache = { ts: Date.now(), data };
  return data;
}

function readJsonBody(req) {
  return new Promise((resolve, reject) => {
    let raw = '';
    req.on('data', (chunk) => {
      raw += chunk;
      if (raw.length > 8192) {
        req.destroy();
        reject(new Error('Payload trop volumineux'));
      }
    });
    req.on('end', () => {
      try {
        resolve(JSON.parse(raw || '{}'));
      } catch (e) {
        reject(new Error('JSON invalide'));
      }
    });
  });
}

function startApiServer() {
  const server = http.createServer(async (req, res) => {
    res.setHeader('Content-Type', 'application/json');
    if (req.method === 'GET' && req.url === '/health') {
      res.end(JSON.stringify({ ok: true, mode: cfg.NETWORK_MODE, role: 'watcher' }));
      return;
    }
    if (req.method === 'POST' && (req.url === '/api/derive' || req.url === '/api/balances')) {
      if (!safeEqual(req.headers['x-wallet-secret'], cfg.WALLET_API_SECRET)) {
        res.statusCode = 401;
        res.end(JSON.stringify({ error: 'Non autorise' }));
        return;
      }
      try {
        const body = await readJsonBody(req);
        if (req.url === '/api/derive') {
          const uid = Number(body.user_id);
          const family = String(body.family || 'evm').toLowerCase();
          if (!Number.isInteger(uid) || uid <= 0) throw new Error('user_id invalide');
          let address;
          if (family === 'evm') {
            address = deriveEvmAddress(uid);
          } else if (EXTRA_CHAINS[family]) {
            address = EXTRA_CHAINS[family].deriveAddress(uid);
          } else {
            throw new Error(`Famille non supportee : ${family}`);
          }
          res.end(JSON.stringify({ address, index: uid, family }));
          return;
        }
        if (req.url === '/api/balances') {
          const data = await fetchLiveBalances(Boolean(body.force));
          res.end(JSON.stringify(data));
          return;
        }
      } catch (err) {
        res.statusCode = 400;
        res.end(JSON.stringify({ error: err.message }));
      }
      return;
    }
    res.statusCode = 404;
    res.end(JSON.stringify({ error: 'Endpoint inconnu' }));
  });

  server.listen(cfg.WALLET_API_PORT, '127.0.0.1', () => {
    console.log(`[watcher] API locale ecoute sur http://127.0.0.1:${cfg.WALLET_API_PORT}`);
  });
}

async function scanNetwork(net) {
  const code = net.code;
  const now = Date.now();
  if ((netBackoffUntil.get(code) || 0) > now) return;

  const provider = cfg.getProvider(code);
  const latest = await provider.getBlockNumber();

  // Adresses de depots connues sur ce reseau
  const addrRows = await query('SELECT user_id, address FROM deposit_addresses WHERE network=?', [code]);
  const addrMap = new Map();
  for (const r of addrRows) addrMap.set(r.address.toLowerCase(), Number(r.user_id));

  // Actifs actives en depot sur ce reseau
  const anRows = await query(
    'SELECT * FROM asset_networks WHERE network=? AND deposit_enabled=1',
    [code]
  );
  const nativeAn = anRows.find((a) => Number(a.is_native) === 1) || null;
  const tokenByContract = new Map();
  for (const a of anRows) {
    if (Number(a.is_native) === 1) continue;
    const contract = cfg.IS_MAINNET ? a.contract_mainnet : a.contract_testnet;
    if (contract && ethers.isAddress(contract)) {
      tokenByContract.set(contract.toLowerCase(), a);
    }
  }

  // Etat du dernier bloc scanne
  const stateRows = await query('SELECT last_block FROM chain_state WHERE network=?', [code]);
  let lastBlock = stateRows.length ? Number(stateRows[0].last_block) : 0;
  if (lastBlock === 0) {
    lastBlock = Math.max(0, latest - 2);
    await query('INSERT INTO chain_state(network,last_block) VALUES(?,?) ON DUPLICATE KEY UPDATE last_block=VALUES(last_block)', [code, lastBlock]);
  }

  const MAX_RANGE = 5;
  if (latest > lastBlock && addrMap.size > 0) {
    const fromBlock = lastBlock + 1;
    const toBlock = Math.min(latest, fromBlock + MAX_RANGE - 1);

    // 1. Depots natifs (BNB / ETH / AVAX) avec cadence douce pour menager les RPC publics
    if (nativeAn) {
      for (let b = fromBlock; b <= toBlock; b++) {
        const block = await provider.getBlock(b, true);
        if (block && block.prefetchedTransactions) {
          for (const tx of block.prefetchedTransactions) {
            if (!tx.to || tx.value === 0n) continue;
            const toLow = tx.to.toLowerCase();
            if (!addrMap.has(toLow)) continue;
            const receipt = await provider.getTransactionReceipt(tx.hash);
            if (!receipt || receipt.status !== 1) continue;
            const amount = cfg.formatUnitsTrunc8(tx.value, Number(nativeAn.decimals));
            if (Number(amount) <= 0) continue;
            const uid = addrMap.get(toLow);
            await query(
              `INSERT IGNORE INTO blockchain_deposits
               (user_id,network,asset,address,txid,log_index,amount,block_number,confirmations,status)
               VALUES(?,?,?,?,?,0,?,?,?,"seen")`,
              [uid, code, nativeAn.asset, ethers.getAddress(tx.to), tx.hash, amount, b, Math.max(1, latest - b + 1)]
            );
            console.log(`[watcher][${code}] Depot natif detecte : user=${uid} ${amount} ${nativeAn.asset} tx=${tx.hash}`);
          }
        }
        if (b < toBlock) await sleep(150);
      }
    }

    // 2. Depots tokens ERC-20 / BEP-20 filtres cote serveur par destinataires (topics[2])
    if (tokenByContract.size > 0) {
      const toTopics = addrMap.size <= 100
        ? [...addrMap.keys()].map((a) => ethers.zeroPadValue(a, 32))
        : null;
      const filter = {
        address: [...tokenByContract.keys()],
        topics: toTopics ? [cfg.TRANSFER_TOPIC, null, toTopics] : [cfg.TRANSFER_TOPIC],
        fromBlock,
        toBlock,
      };
      const logs = await provider.getLogs(filter);
      for (const log of logs) {
        if (!log.topics || log.topics.length < 3) continue;
        const toAddr = ethers.getAddress('0x' + log.topics[2].slice(26));
        const toLow = toAddr.toLowerCase();
        if (!addrMap.has(toLow)) continue;
        const an = tokenByContract.get(log.address.toLowerCase());
        if (!an) continue;
        const rawVal = BigInt(log.data);
        if (rawVal <= 0n) continue;
        const amount = cfg.formatUnitsTrunc8(rawVal, Number(an.decimals));
        if (Number(amount) <= 0) continue;
        const uid = addrMap.get(toLow);
        const logIdx = Number(log.index ?? 0);
        await query(
          `INSERT IGNORE INTO blockchain_deposits
           (user_id,network,asset,address,txid,log_index,amount,block_number,confirmations,status)
           VALUES(?,?,?,?,?,?,?,?,?,"seen")`,
          [uid, code, an.asset, toAddr, log.transactionHash, logIdx, amount, log.blockNumber, Math.max(1, latest - log.blockNumber + 1)]
        );
        console.log(`[watcher][${code}] Depot token detecte : user=${uid} ${amount} ${an.asset} tx=${log.transactionHash}`);
      }
    }

    await query('UPDATE chain_state SET last_block=? WHERE network=?', [toBlock, code]);
  } else if (latest > lastBlock && addrMap.size === 0) {
    await query('UPDATE chain_state SET last_block=? WHERE network=?', [latest, code]);
  }

  // 3. Mise a jour des confirmations + protection anti-reorg + credit via engine.php
  const seen = await query(
    'SELECT * FROM blockchain_deposits WHERE network=? AND status="seen" ORDER BY id ASC LIMIT 50',
    [code]
  );
  const reqConf = Number(net.confirmations);
  for (const d of seen) {
    const conf = Math.max(0, latest - Number(d.block_number) + 1);
    if (conf < reqConf) {
      await query('UPDATE blockchain_deposits SET confirmations=? WHERE id=?', [conf, d.id]);
      continue;
    }
    const receipt = await provider.getTransactionReceipt(d.txid);
    if (!receipt || receipt.status !== 1 || Number(receipt.blockNumber) !== Number(d.block_number)) {
      await query('UPDATE blockchain_deposits SET status="reorged",confirmations=0 WHERE id=?', [d.id]);
      console.warn(`[watcher][${code}] REORG / echec detecte sur depot #${d.id} tx=${d.txid}`);
      continue;
    }
    const feeRows = await query('SELECT deposit_fee FROM asset_networks WHERE asset=? AND network=?', [d.asset, code]);
    const depFee = feeRows.length ? String(feeRows[0].deposit_fee || '0') : '0';
    await query('UPDATE blockchain_deposits SET status="confirmed",confirmations=?,network_fee=? WHERE id=?', [conf, depFee, d.id]);
    await enqueueCommand(Number(d.user_id), 'deposit_chain', { deposit_id: Number(d.id) });
    console.log(`[watcher][${code}] Depot #${d.id} confirme (${conf} blocs, frais reseau=${depFee} ${d.asset}) -> file engine.php`);
  }

  // 4. Rattrapage : depots deja 'confirmed' mais pas encore credites
  const uncredited = await query(
    'SELECT id, user_id FROM blockchain_deposits WHERE network=? AND status="confirmed" ORDER BY id ASC LIMIT 20',
    [code]
  );
  for (const d of uncredited) {
    await enqueueCommand(Number(d.user_id), 'deposit_chain', { deposit_id: Number(d.id) });
  }
}

async function loop() {
  initXpub();
  startApiServer();

  let running = false;
  const tick = async () => {
    if (running) return;
    running = true;
    try {
      await setSetting('watcher_hb', Math.floor(Date.now() / 1000));
      const nets = await query('SELECT * FROM networks WHERE active=1 AND family="evm"');
      const extraNets = await query('SELECT * FROM networks WHERE active=1 AND family IN ("tron","utxo","sol")');
      if (Date.now() - lastGasRefresh >= 60000) {
        lastGasRefresh = Date.now();
        await refreshDynamicGasFees(nets);
        await refreshExtraGasFees(extraNets);
      }
      for (const net of nets) {
        try {
          await scanNetwork(net);
        } catch (err) {
          const nextUrl = cfg.rotateProvider(net.code);
          netBackoffUntil.set(net.code, Date.now() + 20000);
          console.error(`[watcher][${net.code}] RPC erreur (${cfg.formatRpcError(err)}) -> bascule sur ${nextUrl} (pause 20s)`);
        }
      }
      for (const net of extraNets) {
        if ((netBackoffUntil.get(net.code) || 0) > Date.now()) continue;
        const mod = EXTRA_CHAINS[net.family];
        if (!mod) continue;
        try {
          await mod.scanDeposits(net);
        } catch (err) {
          const nextUrl = mod.rotateRpc();
          netBackoffUntil.set(net.code, Date.now() + 20000);
          console.error(`[watcher][${net.code}] API/RPC erreur (${err.message}) -> bascule sur ${nextUrl} (pause 20s)`);
        }
      }
    } catch (err) {
      console.error('[watcher] Erreur boucle :', err.message);
    } finally {
      running = false;
    }
  };

  await tick();
  setInterval(tick, cfg.WATCHER_POLL_MS);
}

if (require.main === module) {
  loop().catch((err) => {
    console.error('[watcher] Arret fatal :', err.message);
    process.exit(1);
  });
}

module.exports = { loop, fetchLiveBalances };
