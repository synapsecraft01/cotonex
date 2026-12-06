/**
 * Module Bitcoin SegWit (P2WPKH bc1... / tb1...) pour Watcher, Signer et Sweeper.
 * Utilise l'API Esplora (Mempool.space avec repli Blockstream, sans cle API).
 */
const bitcoin = require('bitcoinjs-lib');
const ecc = require('@bitcoinerlab/secp256k1');
const { BIP32Factory } = require('bip32');
const { ECPairFactory } = require('ecpair');
const cfg = require('../config');
const { query, enqueueCommand } = require('../db');

const bip32 = BIP32Factory(ecc);
const ECPair = ECPairFactory(ecc);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let apiIdx = 0;

function btcNet() {
  return cfg.IS_MAINNET ? bitcoin.networks.bitcoin : bitcoin.networks.testnet;
}

function btcPathPrefix() {
  return cfg.IS_MAINNET ? "m/84'/0'/0'/0" : "m/84'/1'/0'/0";
}

function getBaseApi() {
  return cfg.BTC_API_LIST[apiIdx % cfg.BTC_API_LIST.length].replace(/\/+$/, '');
}

function rotateRpc() {
  if (cfg.BTC_API_LIST.length > 1) apiIdx = (apiIdx + 1) % cfg.BTC_API_LIST.length;
  return getBaseApi();
}

async function esplora(path, method = 'GET', rawBody = null) {
  let lastErr;
  for (let i = 0; i < cfg.BTC_API_LIST.length; i++) {
    const base = getBaseApi();
    try {
      const res = await fetch(`${base}${path}`, {
        method,
        headers: rawBody ? { 'Content-Type': 'text/plain' } : undefined,
        body: rawBody || undefined,
        signal: AbortSignal.timeout(10000),
      });
      if (!res.ok) {
        const txt = await res.text().catch(() => '');
        throw new Error(`Esplora HTTP ${res.status}: ${txt.slice(0, 120)}`);
      }
      const ct = res.headers.get('content-type') || '';
      return ct.includes('application/json') ? res.json() : res.text();
    } catch (e) {
      lastErr = e;
      rotateRpc();
    }
  }
  throw lastErr;
}

function deriveAddress(index) {
  if (!cfg.BTC_DEPOSIT_XPUB) throw new Error('BTC_DEPOSIT_XPUB manquant dans .env');
  const idx = Number(index);
  if (!Number.isInteger(idx) || idx < 0 || idx >= 0x80000000) throw new Error('Index BTC invalide');
  const node = bip32.fromBase58(cfg.BTC_DEPOSIT_XPUB, btcNet()).derive(idx);
  return bitcoin.payments.p2wpkh({
    pubkey: Buffer.from(node.publicKey),
    network: btcNet(),
  }).address;
}

function deriveSigner(seed, index) {
  const net = btcNet();
  const child = bip32.fromSeed(seed, net).derivePath(`${btcPathPrefix()}/${index}`);
  const kp = ECPair.fromPrivateKey(Buffer.from(child.privateKey), { network: net });
  const pubBuf = Buffer.from(kp.publicKey);
  const payment = bitcoin.payments.p2wpkh({ pubkey: pubBuf, network: net });
  return {
    address: payment.address,
    script: payment.output,
    signer: {
      publicKey: pubBuf,
      sign: (hash) => Buffer.from(kp.sign(hash)),
    },
  };
}

function getHotWalletInfo(seed) {
  return deriveSigner(seed, 0);
}

async function readBalance(an, address) {
  if (!address) return '0.00000000';
  const info = await esplora(`/address/${address}`);
  const funded = BigInt(info?.chain_stats?.funded_txo_sum || 0);
  const spent = BigInt(info?.chain_stats?.spent_txo_sum || 0);
  const sats = funded > spent ? funded - spent : 0n;
  return cfg.formatUnitsTrunc8(sats, 8);
}

async function getSatPerVb() {
  try {
    const rec = await esplora('/v1/fees/recommended');
    const rate = Number(rec?.halfHourFee || rec?.fastestFee || 0);
    if (rate >= 1) return Math.min(300, Math.ceil(rate * 1.15));
  } catch (_) {}
  try {
    const est = await esplora('/fee-estimates');
    const rate = Number(est?.['3'] || est?.['6'] || 0);
    if (rate >= 1) return Math.min(300, Math.ceil(rate * 1.15));
  } catch (_) {}
  return 5;
}

async function estimateFees(ans) {
  const satPerVb = await getSatPerVb();
  const depFee = cfg.ceil8((110 * satPerVb) / 1e8);
  const wdFee = cfg.ceil8((141 * satPerVb) / 1e8);
  for (const an of ans) {
    await query(
      'UPDATE asset_networks SET deposit_fee=?,withdraw_fee=?,gas_updated_at=NOW() WHERE asset=? AND network="BTC" AND auto_gas=1',
      [depFee, wdFee, an.asset]
    );
  }
}

async function scanDeposits(net) {
  const tipStr = await esplora('/blocks/tip/height');
  const latest = Number(String(tipStr).trim());
  if (!Number.isFinite(latest) || latest <= 0) return;
  await query('INSERT INTO chain_state(network,last_block) VALUES("BTC",?) ON DUPLICATE KEY UPDATE last_block=VALUES(last_block)', [latest]);

  const addrRows = await query('SELECT user_id, address FROM deposit_addresses WHERE network="BTC"');
  if (!addrRows.length) return;

  for (const r of addrRows) {
    const addr = r.address;
    const uid = Number(r.user_id);
    try {
      const txs = await esplora(`/address/${addr}/txs`);
      for (const tx of (Array.isArray(txs) ? txs : [])) {
        if (!tx.status?.confirmed || !tx.status?.block_height) continue;
        const blk = Number(tx.status.block_height);
        const conf = Math.max(1, latest - blk + 1);
        for (let vIdx = 0; vIdx < (tx.vout || []).length; vIdx++) {
          const v = tx.vout[vIdx];
          if (v.scriptpubkey_address !== addr || !v.value || v.value <= 0) continue;
          const amount = cfg.formatUnitsTrunc8(BigInt(v.value), 8);
          if (Number(amount) <= 0) continue;
          await query(
            `INSERT IGNORE INTO blockchain_deposits
             (user_id,network,asset,address,txid,log_index,amount,block_number,confirmations,status)
             VALUES(?,"BTC","BTC",?,?,?,?,?,?,"seen")`,
            [uid, addr, tx.txid, vIdx, amount, blk, conf]
          );
        }
      }
    } catch (e) {
      console.error(`[watcher][BTC] Scan ${addr} :`, e.message);
    }
    await sleep(150);
  }

  const seen = await query('SELECT * FROM blockchain_deposits WHERE network="BTC" AND status="seen" ORDER BY id ASC LIMIT 50');
  const reqConf = Number(net.confirmations);
  for (const d of seen) {
    const st = await esplora(`/tx/${d.txid}/status`);
    if (!st || !st.confirmed || !st.block_height) {
      await query('UPDATE blockchain_deposits SET confirmations=0 WHERE id=?', [d.id]);
      continue;
    }
    const conf = Math.max(1, latest - Number(st.block_height) + 1);
    if (conf < reqConf) {
      await query('UPDATE blockchain_deposits SET confirmations=?,block_number=? WHERE id=?', [conf, st.block_height, d.id]);
      continue;
    }
    const feeRows = await query('SELECT deposit_fee FROM asset_networks WHERE asset="BTC" AND network="BTC"');
    const depFee = feeRows.length ? String(feeRows[0].deposit_fee || '0') : '0';
    await query('UPDATE blockchain_deposits SET status="confirmed",confirmations=?,network_fee=? WHERE id=?', [conf, depFee, d.id]);
    await enqueueCommand(Number(d.user_id), 'deposit_chain', { deposit_id: Number(d.id) });
    console.log(`[watcher][BTC] Depot #${d.id} confirme (${conf} blocs, frais=${depFee} BTC) -> engine.php`);
  }

  const uncredited = await query('SELECT id, user_id FROM blockchain_deposits WHERE network="BTC" AND status="confirmed" ORDER BY id ASC LIMIT 20');
  for (const d of uncredited) {
    await enqueueCommand(Number(d.user_id), 'deposit_chain', { deposit_id: Number(d.id) });
  }
}

async function sweepGroup(net, grp, depositSeed, hotSeed) {
  const ids = grp.ids.split(',').map(Number);
  const placeholders = ids.map(() => '?').join(',');
  const anRows = await query('SELECT * FROM asset_networks WHERE asset="BTC" AND network="BTC"');
  if (!anRows.length) return;
  const an = anRows[0];
  if (Number(grp.total_amt) < Number(an.sweep_min)) return;

  const child = deriveSigner(depositSeed, Number(grp.derivation_index));
  if (child.address !== grp.address) throw new Error(`Adresse BTC derivee differente pour index ${grp.derivation_index}`);
  const hot = getHotWalletInfo(hotSeed);

  const utxos = (await esplora(`/address/${child.address}/utxo`)).filter((u) => u.status?.confirmed);
  if (!utxos.length) {
    const info = await esplora(`/address/${child.address}`);
    const unspent = BigInt(info?.chain_stats?.funded_txo_sum || 0) - BigInt(info?.chain_stats?.spent_txo_sum || 0);
    if (unspent === 0n) {
      await query(`UPDATE blockchain_deposits SET sweep_status="swept",sweep_error=NULL WHERE id IN (${placeholders})`, ids);
    }
    return;
  }

  const satPerVb = await getSatPerVb();
  const totalIn = utxos.reduce((acc, u) => acc + u.value, 0);
  const estVbytes = utxos.length * 68 + 1 * 31 + 11;
  const feeSats = estVbytes * satPerVb;
  const sendSats = totalIn - feeSats;
  if (sendSats <= 546) {
    await query(`UPDATE blockchain_deposits SET sweep_status="skipped",sweep_error=NULL WHERE id IN (${placeholders})`, ids);
    return;
  }

  const psbt = new bitcoin.Psbt({ network: btcNet() });
  for (const u of utxos) {
    psbt.addInput({
      hash: u.txid,
      index: u.vout,
      witnessUtxo: { script: child.script, value: u.value },
    });
  }
  psbt.addOutput({ address: hot.address, value: sendSats });
  psbt.signAllInputs(child.signer);
  psbt.finalizeAllInputs();
  const rawHex = psbt.extractTransaction().toHex();
  const txid = String(await esplora('/tx', 'POST', rawHex)).trim();

  await query(
    `UPDATE blockchain_deposits SET sweep_status="swept",sweep_txid=?,sweep_error=NULL WHERE id IN (${placeholders})`,
    [txid, ...ids]
  );
  console.log(`[sweeper][BTC] BTC consolide : ${cfg.formatUnitsTrunc8(BigInt(sendSats), 8)} BTC tx=${txid}`);
}

async function sendWithdrawal(net, bw, an, hotSeed) {
  const hot = getHotWalletInfo(hotSeed);
  // Validation stricte par bitcoinjs-lib
  bitcoin.address.toOutputScript(bw.to_address, btcNet());

  const targetSats = Number(cfg.parseUnitsSafe(bw.amount_net, 8));
  if (targetSats <= 546) throw new Error('Montant BTC inférieur au dust limit (546 sats)');

  const utxos = (await esplora(`/address/${hot.address}/utxo`)).filter((u) => u.status?.confirmed);
  if (!utxos.length) throw new Error('Aucun UTXO confirmé disponible sur le Hot Wallet BTC');
  utxos.sort((a, b) => b.value - a.value);

  const satPerVb = await getSatPerVb();
  const selected = [];
  let sumIn = 0;
  let feeSats = 0;

  for (const u of utxos) {
    selected.push(u);
    sumIn += u.value;
    const estVbytes = selected.length * 68 + 2 * 31 + 11;
    feeSats = estVbytes * satPerVb;
    if (sumIn >= targetSats + feeSats) break;
  }

  if (sumIn < targetSats + feeSats) {
    throw new Error(`Solde Hot Wallet BTC insuffisant (${cfg.formatUnitsTrunc8(BigInt(sumIn), 8)} BTC disponible)`);
  }

  const psbt = new bitcoin.Psbt({ network: btcNet() });
  for (const u of selected) {
    psbt.addInput({
      hash: u.txid,
      index: u.vout,
      witnessUtxo: { script: hot.script, value: u.value },
    });
  }
  psbt.addOutput({ address: bw.to_address, value: targetSats });

  const changeSats = sumIn - targetSats - feeSats;
  if (changeSats > 546) {
    psbt.addOutput({ address: hot.address, value: changeSats });
  }

  psbt.signAllInputs(hot.signer);
  psbt.finalizeAllInputs();
  const rawHex = psbt.extractTransaction().toHex();
  const txid = String(await esplora('/tx', 'POST', rawHex)).trim();
  return { txid, nonce: null, gasPaid: cfg.formatUnitsTrunc8(BigInt(feeSats), 8) };
}

async function checkConfirmations(net, sentRows) {
  if (!sentRows.length) return;
  const latest = Number(String(await esplora('/blocks/tip/height')).trim());
  const reqConf = Number(net.confirmations);

  for (const bw of sentRows) {
    if (!bw.txid) continue;
    const st = await esplora(`/tx/${bw.txid}/status`);
    if (!st || !st.confirmed || !st.block_height) continue;
    const conf = Math.max(1, latest - Number(st.block_height) + 1);
    await query('UPDATE transactions SET confirmations=? WHERE id=?', [conf, bw.tx_row_id]);
    if (conf < reqConf) continue;

    const txInfo = await esplora(`/tx/${bw.txid}`).catch(() => null);
    const feePaid = txInfo && txInfo.fee ? cfg.formatUnitsTrunc8(BigInt(txInfo.fee), 8) : (bw.gas_paid || '0.00000000');
    await query('UPDATE blockchain_withdrawals SET gas_paid=? WHERE id=?', [feePaid, bw.id]);
    await enqueueCommand(Number(bw.user_id), 'wd_chain_confirm', { bw_id: Number(bw.id) });
    console.log(`[signer][BTC] Retrait #${bw.id} confirme (${conf} blocs, frais=${feePaid} BTC) -> engine.php`);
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
