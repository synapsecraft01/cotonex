/**
 * Module Solana (SOL natif) pour Watcher, Signer et Sweeper.
 */
const fs = require('fs');
const {
  Connection,
  Keypair,
  PublicKey,
  SystemProgram,
  Transaction,
} = require('@solana/web3.js');
const { derivePath } = require('ed25519-hd-key');
const cfg = require('../config');
const { query, enqueueCommand } = require('../db');

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let rpcIdx = 0;
let pubMapCache = null;

function getConnection() {
  const url = cfg.SOL_RPC_LIST[rpcIdx % cfg.SOL_RPC_LIST.length];
  return new Connection(url, 'confirmed');
}

function rotateRpc() {
  if (cfg.SOL_RPC_LIST.length > 1) rpcIdx = (rpcIdx + 1) % cfg.SOL_RPC_LIST.length;
  return cfg.SOL_RPC_LIST[rpcIdx];
}

function loadPublicAddressMap() {
  if (pubMapCache) return pubMapCache;
  if (!fs.existsSync(cfg.SOL_ADDRESSES_FILE)) {
    throw new Error(`Fichier d adresses publiques Solana absent (${cfg.SOL_ADDRESSES_FILE}). Lancez : npm run setup-wallets -- --add-chains`);
  }
  pubMapCache = JSON.parse(fs.readFileSync(cfg.SOL_ADDRESSES_FILE, 'utf8'));
  return pubMapCache;
}

function deriveAddress(index) {
  const map = loadPublicAddressMap();
  const addr = map[String(index)];
  if (!addr) {
    throw new Error(`Index Solana ${index} absent de sol-addresses.json. Relancez : npm run setup-wallets -- --add-chains`);
  }
  return addr;
}

function deriveKeypair(seed, index) {
  const seedHex = Buffer.from(seed).toString('hex');
  const { key } = derivePath(`m/44'/501'/${index}'/0'`, seedHex);
  return Keypair.fromSeed(key);
}

function getHotWalletInfo(seed) {
  const kp = deriveKeypair(seed, 0);
  return { keypair: kp, address: kp.publicKey.toBase58() };
}

async function readBalance(an, address) {
  if (!address) return '0.00000000';
  const pk = new PublicKey(address);
  const conn = getConnection();
  const lamports = await conn.getBalance(pk, 'confirmed');
  return cfg.formatUnitsTrunc8(BigInt(lamports), 9);
}

async function estimateFees(ans) {
  let feeLamports = 5000;
  try {
    const conn = getConnection();
    const fees = await conn.getRecentPrioritizationFees();
    const maxPrio = (fees || []).reduce((m, f) => Math.max(m, Number(f.prioritizationFee || 0)), 0);
    if (maxPrio > 0) feeLamports += Math.min(50000, Math.ceil((maxPrio * 1000) / 1e6));
  } catch (_) {}
  const feeSol = cfg.ceil8(Math.max(5000, Math.ceil(feeLamports * 1.15)) / 1e9);
  for (const an of ans) {
    await query(
      'UPDATE asset_networks SET deposit_fee=?,withdraw_fee=?,gas_updated_at=NOW() WHERE asset=? AND network="SOL" AND auto_gas=1',
      [feeSol, feeSol, an.asset]
    );
  }
}

async function scanDeposits(net) {
  const conn = getConnection();
  const latest = await conn.getSlot('finalized');
  if (latest > 0) {
    await query('INSERT INTO chain_state(network,last_block) VALUES("SOL",?) ON DUPLICATE KEY UPDATE last_block=VALUES(last_block)', [latest]);
  }

  const addrRows = await query('SELECT user_id, address FROM deposit_addresses WHERE network="SOL"');
  if (!addrRows.length) return;

  for (const r of addrRows) {
    const addr = r.address;
    const uid = Number(r.user_id);
    try {
      const pk = new PublicKey(addr);
      const sigs = await conn.getSignaturesForAddress(pk, { limit: 15 }, 'confirmed');
      for (const s of sigs) {
        if (s.err) continue;
        // Eviter de re-telecharger les transactions deja en base
        const exists = await query(
          'SELECT id FROM blockchain_deposits WHERE network="SOL" AND txid=? LIMIT 1',
          [s.signature]
        );
        if (exists.length) continue;

        const tx = await conn.getParsedTransaction(s.signature, { maxSupportedTransactionVersion: 0, commitment: 'confirmed' });
        if (!tx || !tx.meta || tx.meta.err) continue;
        const keys = tx.transaction.message.accountKeys || [];
        const idx = keys.findIndex((k) => (k.pubkey ? k.pubkey.toBase58() : String(k)) === addr);
        if (idx < 0) continue;
        const pre = BigInt(tx.meta.preBalances[idx] || 0);
        const post = BigInt(tx.meta.postBalances[idx] || 0);
        if (post <= pre) continue;
        const delta = post - pre;
        const amount = cfg.formatUnitsTrunc8(delta, 9);
        if (Number(amount) <= 0) continue;
        const blk = Number(tx.slot || s.slot || 0);
        const conf = s.confirmationStatus === 'finalized' ? Number(net.confirmations) : Math.max(1, latest - blk);
        await query(
          `INSERT IGNORE INTO blockchain_deposits
           (user_id,network,asset,address,txid,log_index,amount,block_number,confirmations,status)
           VALUES(?,"SOL","SOL",?,?,0,?,?,?,"seen")`,
          [uid, addr, s.signature, amount, blk, conf]
        );
        console.log(`[watcher][SOL] Depot detecte : user=${uid} ${amount} SOL tx=${s.signature}`);
      }
    } catch (e) {
      console.error(`[watcher][SOL] Scan ${addr} :`, e.message);
    }
    await sleep(200);
  }

  const seen = await query('SELECT * FROM blockchain_deposits WHERE network="SOL" AND status="seen" ORDER BY id ASC LIMIT 50');
  const reqConf = Number(net.confirmations);
  for (const d of seen) {
    const stRes = await conn.getSignatureStatus(d.txid, { searchTransactionHistory: true });
    const st = stRes && stRes.value;
    if (!st) continue;
    if (st.err) {
      await query('UPDATE blockchain_deposits SET status="reorged",confirmations=0 WHERE id=?', [d.id]);
      continue;
    }
    const isFinal = st.confirmationStatus === 'finalized';
    const conf = isFinal ? reqConf : Math.min(reqConf - 1, Number(st.confirmations || 1));
    if (!isFinal) {
      await query('UPDATE blockchain_deposits SET confirmations=? WHERE id=?', [conf, d.id]);
      continue;
    }
    const feeRows = await query('SELECT deposit_fee FROM asset_networks WHERE asset="SOL" AND network="SOL"');
    const depFee = feeRows.length ? String(feeRows[0].deposit_fee || '0') : '0';
    await query('UPDATE blockchain_deposits SET status="confirmed",confirmations=?,network_fee=? WHERE id=?', [reqConf, depFee, d.id]);
    await enqueueCommand(Number(d.user_id), 'deposit_chain', { deposit_id: Number(d.id) });
    console.log(`[watcher][SOL] Depot #${d.id} finalise (frais=${depFee} SOL) -> engine.php`);
  }

  const uncredited = await query('SELECT id, user_id FROM blockchain_deposits WHERE network="SOL" AND status="confirmed" ORDER BY id ASC LIMIT 20');
  for (const d of uncredited) {
    await enqueueCommand(Number(d.user_id), 'deposit_chain', { deposit_id: Number(d.id) });
  }
}

async function sweepGroup(net, grp, depositSeed, hotSeed) {
  const ids = grp.ids.split(',').map(Number);
  const placeholders = ids.map(() => '?').join(',');
  const anRows = await query('SELECT * FROM asset_networks WHERE asset="SOL" AND network="SOL"');
  if (!anRows.length) return;
  const an = anRows[0];
  if (Number(grp.total_amt) < Number(an.sweep_min)) return;

  const childKp = deriveKeypair(depositSeed, Number(grp.derivation_index));
  if (childKp.publicKey.toBase58() !== grp.address) {
    throw new Error(`Adresse SOL derivee differente pour index ${grp.derivation_index}`);
  }
  const hot = getHotWalletInfo(hotSeed);
  const conn = getConnection();
  const bal = await conn.getBalance(childKp.publicKey, 'confirmed');

  const { blockhash, lastValidBlockHeight } = await conn.getLatestBlockhash('confirmed');
  const tx = new Transaction({ feePayer: childKp.publicKey, blockhash, lastValidBlockHeight }).add(
    SystemProgram.transfer({
      fromPubkey: childKp.publicKey,
      toPubkey: hot.keypair.publicKey,
      lamports: Math.max(1, bal),
    })
  );
  const feeObj = await conn.getFeeForMessage(tx.compileMessage(), 'confirmed').catch(() => ({ value: 5000 }));
  const feeLamports = Number(feeObj?.value || 5000);

  if (bal <= feeLamports) {
    const st = bal === 0 ? 'swept' : 'skipped';
    await query(`UPDATE blockchain_deposits SET sweep_status=?,sweep_error=NULL WHERE id IN (${placeholders})`, [st, ...ids]);
    return;
  }

  const sendLamports = bal - feeLamports;
  const realTx = new Transaction({ feePayer: childKp.publicKey, blockhash, lastValidBlockHeight }).add(
    SystemProgram.transfer({
      fromPubkey: childKp.publicKey,
      toPubkey: hot.keypair.publicKey,
      lamports: sendLamports,
    })
  );
  realTx.sign(childKp);
  const sig = await conn.sendRawTransaction(realTx.serialize(), { skipPreflight: false });
  await conn.confirmTransaction({ signature: sig, blockhash, lastValidBlockHeight }, 'confirmed');

  await query(
    `UPDATE blockchain_deposits SET sweep_status="swept",sweep_txid=?,sweep_error=NULL WHERE id IN (${placeholders})`,
    [sig, ...ids]
  );
  console.log(`[sweeper][SOL] SOL consolide : ${cfg.formatUnitsTrunc8(BigInt(sendLamports), 9)} SOL tx=${sig}`);
}

async function sendWithdrawal(net, bw, an, hotSeed) {
  const hot = getHotWalletInfo(hotSeed);
  const toPubkey = new PublicKey(bw.to_address);
  const conn = getConnection();

  const sendLamports = Number(cfg.parseUnitsSafe(bw.amount_net, 9));
  if (sendLamports <= 0) throw new Error('Montant SOL nul');

  const bal = await conn.getBalance(hot.keypair.publicKey, 'confirmed');
  const { blockhash, lastValidBlockHeight } = await conn.getLatestBlockhash('confirmed');
  const tx = new Transaction({ feePayer: hot.keypair.publicKey, blockhash, lastValidBlockHeight }).add(
    SystemProgram.transfer({
      fromPubkey: hot.keypair.publicKey,
      toPubkey,
      lamports: sendLamports,
    })
  );
  const feeObj = await conn.getFeeForMessage(tx.compileMessage(), 'confirmed').catch(() => ({ value: 5000 }));
  const feeLamports = Number(feeObj?.value || 5000);
  const rentMin = await conn.getMinimumBalanceForRentExemption(0);

  if (bal < sendLamports + feeLamports) {
    throw new Error(`Solde Hot Wallet SOL insuffisant (${cfg.formatUnitsTrunc8(BigInt(bal), 9)} SOL)`);
  }
  const remain = bal - sendLamports - feeLamports;
  if (remain > 0 && remain < rentMin) {
    throw new Error(`Le solde restant du Hot Wallet passerait sous la réserve de loyer Solana (${(rentMin / 1e9).toFixed(6)} SOL)`);
  }

  tx.sign(hot.keypair);
  const sig = await conn.sendRawTransaction(tx.serialize(), { skipPreflight: false });
  return { txid: sig, nonce: null, gasPaid: cfg.formatUnitsTrunc8(BigInt(feeLamports), 9) };
}

async function checkConfirmations(net, sentRows) {
  if (!sentRows.length) return;
  const conn = getConnection();
  const reqConf = Number(net.confirmations);

  for (const bw of sentRows) {
    if (!bw.txid) continue;
    const stRes = await conn.getSignatureStatus(bw.txid, { searchTransactionHistory: true });
    const st = stRes && stRes.value;
    if (!st) continue;
    if (st.err) {
      const msg = `Transaction SOL echouee (${JSON.stringify(st.err)})`.slice(0, 240);
      await query('UPDATE blockchain_withdrawals SET status="failed",error_msg=? WHERE id=?', [msg, bw.id]);
      await query('UPDATE transactions SET status="failed",error_msg=? WHERE id=?', [msg, bw.tx_row_id]);
      continue;
    }
    const isFinal = st.confirmationStatus === 'finalized';
    const conf = isFinal ? reqConf : Math.min(reqConf - 1, Number(st.confirmations || 1));
    await query('UPDATE transactions SET confirmations=? WHERE id=?', [conf, bw.tx_row_id]);
    if (!isFinal) continue;

    await enqueueCommand(Number(bw.user_id), 'wd_chain_confirm', { bw_id: Number(bw.id) });
    console.log(`[signer][SOL] Retrait #${bw.id} finalise -> engine.php`);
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
