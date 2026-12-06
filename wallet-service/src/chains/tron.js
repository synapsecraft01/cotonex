/**
 * Module TRON (TRX + TRC-20 USDT) pour Watcher, Signer et Sweeper.
 */
const { TronWeb } = require('tronweb');
const ecc = require('@bitcoinerlab/secp256k1');
const { BIP32Factory } = require('bip32');
const { ethers } = require('ethers');
const cfg = require('../config');
const { query, enqueueCommand } = require('../db');

const bip32 = BIP32Factory(ecc);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let rpcIdx = 0;

function getBaseUrl() {
  return cfg.TRON_RPC_LIST[rpcIdx % cfg.TRON_RPC_LIST.length];
}

function rotateRpc() {
  if (cfg.TRON_RPC_LIST.length > 1) rpcIdx = (rpcIdx + 1) % cfg.TRON_RPC_LIST.length;
  return getBaseUrl();
}

function makeTronWeb(privateKeyHex = null) {
  const opts = { fullHost: getBaseUrl() };
  if (cfg.TRONGRID_API_KEY) opts.headers = { 'TRON-PRO-API-KEY': cfg.TRONGRID_API_KEY };
  if (privateKeyHex) opts.privateKey = privateKeyHex.replace(/^0x/, '');
  return new TronWeb(opts);
}

async function tronFetch(path, method = 'GET', bodyObj = null) {
  const url = `${getBaseUrl().replace(/\/+$/, '')}${path}`;
  const headers = { 'Content-Type': 'application/json' };
  if (cfg.TRONGRID_API_KEY) headers['TRON-PRO-API-KEY'] = cfg.TRONGRID_API_KEY;
  const res = await fetch(url, {
    method,
    headers,
    body: bodyObj ? JSON.stringify(bodyObj) : undefined,
    signal: AbortSignal.timeout(10000),
  });
  if (!res.ok) throw new Error(`TronGrid HTTP ${res.status}`);
  return res.json();
}

function pubKeyToTronAddress(compressedPubKey) {
  const hexPub = typeof compressedPubKey === 'string' ? compressedPubKey : ethers.hexlify(compressedPubKey);
  const uncompressed = ethers.SigningKey.computePublicKey(hexPub, false);
  const hash = ethers.keccak256('0x' + uncompressed.slice(4));
  const hexAddr = '41' + hash.slice(-40);
  return TronWeb.address.fromHex(hexAddr);
}

function deriveAddress(index) {
  if (!cfg.TRON_DEPOSIT_XPUB) throw new Error('TRON_DEPOSIT_XPUB manquant dans .env');
  const idx = Number(index);
  if (!Number.isInteger(idx) || idx < 0 || idx >= 0x80000000) throw new Error('Index TRON invalide');
  const node = bip32.fromBase58(cfg.TRON_DEPOSIT_XPUB).derive(idx);
  return pubKeyToTronAddress(node.publicKey);
}

function derivePrivateKeyHex(seed, index, pathPrefix = "m/44'/195'/0'/0") {
  const child = bip32.fromSeed(seed).derivePath(`${pathPrefix}/${index}`);
  return Buffer.from(child.privateKey).toString('hex');
}

function getHotWalletInfo(seed) {
  const priv = derivePrivateKeyHex(seed, 0);
  return { privateKey: priv, address: TronWeb.address.fromPrivateKey(priv) };
}

async function readBalance(an, address) {
  if (!address || !TronWeb.isAddress(address)) return '0.00000000';
  const tw = makeTronWeb();
  if (Number(an.is_native) === 1) {
    const sun = await tw.trx.getBalance(address);
    return cfg.formatUnitsTrunc8(BigInt(sun || 0), 6);
  }
  const contract = cfg.IS_MAINNET
    ? (process.env.TRON_MAINNET_USDT || an.contract_mainnet)
    : (process.env.TRON_TESTNET_USDT || an.contract_testnet);
  if (!contract || !TronWeb.isAddress(contract)) return '0.00000000';
  tw.setAddress(address);
  const c = await tw.contract().at(contract);
  const raw = await c.balanceOf(address).call();
  return cfg.formatUnitsTrunc8(BigInt(raw.toString()), Number(an.decimals));
}

async function getEnergyFeeSun() {
  try {
    const data = await tronFetch('/wallet/getchainparameters');
    const p = (data.chainParameter || []).find((x) => x.key === 'getEnergyFee');
    return p && Number(p.value) > 0 ? Number(p.value) : 420;
  } catch (_) {
    return 420;
  }
}

async function estimateFees(ans, priceUsdt) {
  const energyFeeSun = await getEnergyFeeSun();
  const trxUsd = priceUsdt.TRX || 0;
  for (const an of ans) {
    let depFee = null;
    let wdFee = null;
    if (Number(an.is_native) === 1) {
      depFee = '0.35000000';
      wdFee = '1.10000000';
    } else {
      const tokenUsd = priceUsdt[an.asset] || 0;
      if (trxUsd > 0 && tokenUsd > 0) {
        const energyCostTrx = (65000 * energyFeeSun) / 1e6;
        const depTrx = energyCostTrx * 1.15 + 1.1;
        const wdTrx = energyCostTrx * 1.15 + 0.3;
        depFee = cfg.ceil8((depTrx * trxUsd) / tokenUsd);
        wdFee = cfg.ceil8((wdTrx * trxUsd) / tokenUsd);
      }
    }
    if (depFee !== null && wdFee !== null) {
      await query(
        'UPDATE asset_networks SET deposit_fee=?,withdraw_fee=?,gas_updated_at=NOW() WHERE asset=? AND network="TRX" AND auto_gas=1',
        [depFee, wdFee, an.asset]
      );
    }
  }
}

async function scanDeposits(net) {
  const nowBlk = await tronFetch('/wallet/getnowblock', 'POST', {});
  const latest = Number(nowBlk?.block_header?.raw_data?.number || 0);
  if (latest <= 0) return;
  await query('INSERT INTO chain_state(network,last_block) VALUES("TRX",?) ON DUPLICATE KEY UPDATE last_block=VALUES(last_block)', [latest]);

  const addrRows = await query('SELECT user_id, address FROM deposit_addresses WHERE network="TRX"');
  if (!addrRows.length) return;

  const anRows = await query('SELECT * FROM asset_networks WHERE network="TRX" AND deposit_enabled=1');
  const nativeAn = anRows.find((a) => Number(a.is_native) === 1) || null;
  const tokenMap = new Map();
  for (const a of anRows) {
    if (Number(a.is_native) === 1) continue;
    const c = cfg.IS_MAINNET
      ? (process.env.TRON_MAINNET_USDT || a.contract_mainnet)
      : (process.env.TRON_TESTNET_USDT || a.contract_testnet);
    if (c && TronWeb.isAddress(c)) tokenMap.set(c, a);
  }

  for (const r of addrRows) {
    const addr = r.address;
    const uid = Number(r.user_id);
    const hexAddr = TronWeb.address.toHex(addr).toLowerCase();

    if (nativeAn) {
      try {
        const j = await tronFetch(`/v1/accounts/${addr}/transactions?only_to=true&limit=20`);
        for (const tx of (j.data || [])) {
          const ct = tx.raw_data?.contract?.[0];
          if (!ct || ct.type !== 'TransferContract') continue;
          if (tx.ret?.[0]?.contractRet !== 'SUCCESS') continue;
          const v = ct.parameter?.value;
          if (!v || String(v.to_address || '').toLowerCase() !== hexAddr) continue;
          const blk = Number(tx.blockNumber || 0);
          if (!blk || !v.amount) continue;
          const amount = cfg.formatUnitsTrunc8(BigInt(v.amount), 6);
          if (Number(amount) <= 0) continue;
          await query(
            `INSERT IGNORE INTO blockchain_deposits
             (user_id,network,asset,address,txid,log_index,amount,block_number,confirmations,status)
             VALUES(?,"TRX",?,?,?,0,?,?,?,"seen")`,
            [uid, nativeAn.asset, addr, tx.txID, amount, blk, Math.max(1, latest - blk + 1)]
          );
        }
      } catch (e) {
        console.error(`[watcher][TRX] Scan natif ${addr} :`, e.message);
      }
    }

    if (tokenMap.size > 0) {
      try {
        const j = await tronFetch(`/v1/accounts/${addr}/transactions/trc20?only_to=true&limit=20`);
        for (const ev of (j.data || [])) {
          if (ev.type !== 'Transfer' || ev.to !== addr) continue;
          const contract = ev.token_info?.address;
          const an = tokenMap.get(contract);
          if (!an) continue;
          const rawVal = BigInt(ev.value || '0');
          if (rawVal <= 0n) continue;
          const info = await tronFetch('/wallet/gettransactioninfobyid', 'POST', { value: ev.transaction_id });
          if (info?.receipt?.result && info.receipt.result !== 'SUCCESS') continue;
          const blk = Number(info?.blockNumber || 0);
          if (!blk) continue;
          const amount = cfg.formatUnitsTrunc8(rawVal, Number(an.decimals));
          if (Number(amount) <= 0) continue;
          await query(
            `INSERT IGNORE INTO blockchain_deposits
             (user_id,network,asset,address,txid,log_index,amount,block_number,confirmations,status)
             VALUES(?,"TRX",?,?,?,0,?,?,?,"seen")`,
            [uid, an.asset, addr, ev.transaction_id, amount, blk, Math.max(1, latest - blk + 1)]
          );
        }
      } catch (e) {
        console.error(`[watcher][TRX] Scan TRC20 ${addr} :`, e.message);
      }
    }
    await sleep(150);
  }

  const seen = await query('SELECT * FROM blockchain_deposits WHERE network="TRX" AND status="seen" ORDER BY id ASC LIMIT 50');
  const reqConf = Number(net.confirmations);
  for (const d of seen) {
    const conf = Math.max(0, latest - Number(d.block_number) + 1);
    if (conf < reqConf) {
      await query('UPDATE blockchain_deposits SET confirmations=? WHERE id=?', [conf, d.id]);
      continue;
    }
    const info = await tronFetch('/wallet/gettransactioninfobyid', 'POST', { value: d.txid });
    if (!info || !info.blockNumber || (info.receipt?.result && info.receipt.result !== 'SUCCESS')) {
      await query('UPDATE blockchain_deposits SET status="reorged",confirmations=0 WHERE id=?', [d.id]);
      continue;
    }
    const feeRows = await query('SELECT deposit_fee FROM asset_networks WHERE asset=? AND network="TRX"', [d.asset]);
    const depFee = feeRows.length ? String(feeRows[0].deposit_fee || '0') : '0';
    await query('UPDATE blockchain_deposits SET status="confirmed",confirmations=?,network_fee=? WHERE id=?', [conf, depFee, d.id]);
    await enqueueCommand(Number(d.user_id), 'deposit_chain', { deposit_id: Number(d.id) });
    console.log(`[watcher][TRX] Depot #${d.id} confirme (${conf} blocs, frais=${depFee} ${d.asset}) -> engine.php`);
  }

  const uncredited = await query('SELECT id, user_id FROM blockchain_deposits WHERE network="TRX" AND status="confirmed" ORDER BY id ASC LIMIT 20');
  for (const d of uncredited) {
    await enqueueCommand(Number(d.user_id), 'deposit_chain', { deposit_id: Number(d.id) });
  }
}

async function sweepGroup(net, grp, depositSeed, hotSeed) {
  const ids = grp.ids.split(',').map(Number);
  const placeholders = ids.map(() => '?').join(',');
  const anRows = await query('SELECT * FROM asset_networks WHERE asset=? AND network="TRX"', [grp.asset]);
  if (!anRows.length) return;
  const an = anRows[0];
  if (Number(grp.total_amt) < Number(an.sweep_min)) return;

  const childPriv = derivePrivateKeyHex(depositSeed, Number(grp.derivation_index));
  const childAddr = TronWeb.address.fromPrivateKey(childPriv);
  if (childAddr !== grp.address) throw new Error(`Adresse TRON derivee differente pour index ${grp.derivation_index}`);

  const hot = getHotWalletInfo(hotSeed);
  const twChild = makeTronWeb(childPriv);

  if (Number(an.is_native) === 1) {
    const balSun = BigInt(await twChild.trx.getBalance(childAddr));
    const hotAcc = await twChild.trx.getAccount(hot.address).catch(() => null);
    const reserve = hotAcc && hotAcc.address ? 350000n : 1150000n;
    if (balSun <= reserve) {
      const st = balSun === 0n ? 'swept' : 'skipped';
      await query(`UPDATE blockchain_deposits SET sweep_status=?,sweep_error=NULL WHERE id IN (${placeholders})`, [st, ...ids]);
      return;
    }
    const sendSun = Number(balSun - reserve);
    const unsigned = await twChild.transactionBuilder.sendTrx(hot.address, sendSun, childAddr);
    const signed = await twChild.trx.sign(unsigned);
    const res = await twChild.trx.sendRawTransaction(signed);
    if (!res.result) throw new Error(res.message || 'Echec diffusion sweep TRX');
    await query(
      `UPDATE blockchain_deposits SET sweep_status="swept",sweep_txid=?,sweep_error=NULL WHERE id IN (${placeholders})`,
      [res.txid, ...ids]
    );
    console.log(`[sweeper][TRX] TRX consolide : ${cfg.formatUnitsTrunc8(BigInt(sendSun), 6)} TRX tx=${res.txid}`);
  } else {
    const contractAddr = cfg.IS_MAINNET
      ? (process.env.TRON_MAINNET_USDT || an.contract_mainnet)
      : (process.env.TRON_TESTNET_USDT || an.contract_testnet);
    if (!contractAddr) return;
    const cChild = await twChild.contract().at(contractAddr);
    const tokenBal = BigInt((await cChild.balanceOf(childAddr).call()).toString());
    if (tokenBal === 0n) {
      await query(`UPDATE blockchain_deposits SET sweep_status="swept",sweep_error=NULL WHERE id IN (${placeholders})`, ids);
      return;
    }

    const energyFee = await getEnergyFeeSun();
    const neededTrxSun = BigInt(65000 * energyFee + 2000000);
    const childTrxSun = BigInt(await twChild.trx.getBalance(childAddr));
    if (childTrxSun < neededTrxSun) {
      const twHot = makeTronWeb(hot.privateKey);
      const hotTrxSun = BigInt(await twHot.trx.getBalance(hot.address));
      const topUp = Number(neededTrxSun - childTrxSun + 500000n);
      if (hotTrxSun < BigInt(topUp) + 1200000n) {
        throw new Error('Hot Wallet TRON sans TRX suffisant pour alimenter le sweep TRC-20');
      }
      const unsigned = await twHot.transactionBuilder.sendTrx(childAddr, topUp, hot.address);
      const signed = await twHot.trx.sign(unsigned);
      const res = await twHot.trx.sendRawTransaction(signed);
      if (!res.result) throw new Error(res.message || 'Echec top-up TRX');
      await query(`UPDATE blockchain_deposits SET sweep_status="gas_sent",sweep_error=NULL WHERE id IN (${placeholders})`, ids);
      console.log(`[sweeper][TRX] Gas TRX envoye a ${childAddr} tx=${res.txid}`);
      return;
    }

    const txid = await cChild.transfer(hot.address, tokenBal.toString()).send({ feeLimit: 100000000 });
    await query(
      `UPDATE blockchain_deposits SET sweep_status="swept",sweep_txid=?,sweep_error=NULL WHERE id IN (${placeholders})`,
      [txid, ...ids]
    );
    console.log(`[sweeper][TRX] Token TRC20 consolide : ${cfg.formatUnitsTrunc8(tokenBal, Number(an.decimals))} ${grp.asset} tx=${txid}`);
  }
}

async function sendWithdrawal(net, bw, an, hotSeed) {
  const hot = getHotWalletInfo(hotSeed);
  const tw = makeTronWeb(hot.privateKey);
  if (!TronWeb.isAddress(bw.to_address)) throw new Error('Adresse TRON invalide');

  const rawAmt = cfg.parseUnitsSafe(bw.amount_net, Number(an.decimals));
  let txid;
  if (Number(an.is_native) === 1) {
    const balSun = BigInt(await tw.trx.getBalance(hot.address));
    if (balSun < rawAmt + 1200000n) {
      throw new Error(`Solde Hot Wallet TRX insuffisant (${cfg.formatUnitsTrunc8(balSun, 6)} TRX)`);
    }
    const unsigned = await tw.transactionBuilder.sendTrx(bw.to_address, Number(rawAmt), hot.address);
    const signed = await tw.trx.sign(unsigned);
    const res = await tw.trx.sendRawTransaction(signed);
    if (!res.result) throw new Error(res.message || 'Echec diffusion TRX');
    txid = res.txid;
  } else {
    const contractAddr = cfg.IS_MAINNET
      ? (process.env.TRON_MAINNET_USDT || an.contract_mainnet)
      : (process.env.TRON_TESTNET_USDT || an.contract_testnet);
    if (!contractAddr) throw new Error('Contrat TRC-20 manquant');
    const c = await tw.contract().at(contractAddr);
    const tokenBal = BigInt((await c.balanceOf(hot.address).call()).toString());
    if (tokenBal < rawAmt) {
      throw new Error(`Solde Hot Wallet ${bw.asset} (TRX) insuffisant (${cfg.formatUnitsTrunc8(tokenBal, Number(an.decimals))})`);
    }
    const trxBal = BigInt(await tw.trx.getBalance(hot.address));
    if (trxBal < 15000000n) {
      throw new Error('TRX insuffisant sur le Hot Wallet TRON pour payer l’énergie TRC-20');
    }
    txid = await c.transfer(bw.to_address, rawAmt.toString()).send({ feeLimit: 100000000 });
  }
  return { txid, nonce: null };
}

async function checkConfirmations(net, sentRows) {
  if (!sentRows.length) return;
  const nowBlk = await tronFetch('/wallet/getnowblock', 'POST', {});
  const latest = Number(nowBlk?.block_header?.raw_data?.number || 0);
  const reqConf = Number(net.confirmations);

  for (const bw of sentRows) {
    if (!bw.txid) continue;
    const info = await tronFetch('/wallet/gettransactioninfobyid', 'POST', { value: bw.txid });
    if (!info || !info.blockNumber) continue;
    const conf = Math.max(0, latest - Number(info.blockNumber) + 1);
    await query('UPDATE transactions SET confirmations=? WHERE id=?', [conf, bw.tx_row_id]);

    if (info.receipt?.result && info.receipt.result !== 'SUCCESS') {
      const msg = `Transaction TRON echouee (${info.receipt.result})`;
      await query('UPDATE blockchain_withdrawals SET status="failed",error_msg=? WHERE id=?', [msg, bw.id]);
      await query('UPDATE transactions SET status="failed",error_msg=? WHERE id=?', [msg, bw.tx_row_id]);
      continue;
    }
    if (conf < reqConf) continue;

    const feePaid = cfg.formatUnitsTrunc8(BigInt(info.fee || 0), 6);
    await query('UPDATE blockchain_withdrawals SET gas_paid=? WHERE id=?', [feePaid, bw.id]);
    await enqueueCommand(Number(bw.user_id), 'wd_chain_confirm', { bw_id: Number(bw.id) });
    console.log(`[signer][TRX] Retrait #${bw.id} confirme (${conf} blocs, frais=${feePaid} TRX) -> engine.php`);
  }
}

module.exports = {
  rotateRpc,
  deriveAddress,
  getHotWalletInfo,
  readBalance,
  estimateFees,
  scanDeposits,
  sweepGroup,
  sendWithdrawal,
  checkConfirmations,
};
