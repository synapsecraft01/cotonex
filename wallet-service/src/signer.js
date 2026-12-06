/**
 * SIGNER SELF-CUSTODY (HOT WALLET ISOLE — RETRAITS UNIQUEMENT)
 * 1. Dechiffre le keystore V3 du Hot Wallet en memoire.
 * 2. Surveille `blockchain_withdrawals` (status='approved'), verifie les plafonds de securite
 *    et le solde on-chain, puis signe et diffuse (EIP-1559 / Legacy) avec verrouillage anti double-envoi.
 * 3. Suit les confirmations on-chain et pousse `wd_chain_confirm` vers engine.php pour finaliser le grand livre EXT.
 */
const fs = require('fs');
const http = require('http');
const crypto = require('crypto');
const { ethers } = require('ethers');
const cfg = require('./config');
const { query, setSetting, enqueueCommand } = require('./db');
const tronChain = require('./chains/tron');
const btcChain = require('./chains/btc');
const solChain = require('./chains/sol');
const { executeExternalSwap } = require('./swap');

const EXTRA_CHAINS = {
  tron: tronChain,
  utxo: btcChain,
  sol: solChain,
};

let hotWalletBase = null;
let hotMultichainSeed = null;

async function initHotWallet() {
  if (!fs.existsSync(cfg.HOT_WALLET_KEYSTORE)) {
    throw new Error(`Keystore Hot Wallet introuvable : ${cfg.HOT_WALLET_KEYSTORE}. Lancez npm run setup-wallets`);
  }
  if (!cfg.HOT_WALLET_PASSWORD) {
    throw new Error('HOT_WALLET_PASSWORD manquant dans .env');
  }
  const json = fs.readFileSync(cfg.HOT_WALLET_KEYSTORE, 'utf8');
  hotWalletBase = await ethers.Wallet.fromEncryptedJson(json, cfg.HOT_WALLET_PASSWORD);
  console.log(`[signer] Hot Wallet EVM charge : ${hotWalletBase.address} (mode=${cfg.NETWORK_MODE})`);
  if (cfg.EVM_HOT_WALLET_ADDRESS && hotWalletBase.address.toLowerCase() !== cfg.EVM_HOT_WALLET_ADDRESS.toLowerCase()) {
    throw new Error('Incoherence entre EVM_HOT_WALLET_ADDRESS (.env) et le keystore !');
  }
  if (fs.existsSync(cfg.HOT_MULTICHAIN_KEYSTORE) && cfg.HOT_MULTICHAIN_PASSWORD) {
    const mcEnc = JSON.parse(fs.readFileSync(cfg.HOT_MULTICHAIN_KEYSTORE, 'utf8'));
    const mcDec = cfg.decryptSecretJson(mcEnc, cfg.HOT_MULTICHAIN_PASSWORD);
    hotMultichainSeed = Buffer.from(ethers.Mnemonic.fromPhrase(mcDec.phrase).computeSeed().slice(2), 'hex');
    console.log(`[signer] Hot Wallets TRON/BTC/SOL charges (TRON=${cfg.TRON_HOT_WALLET_ADDRESS}, BTC=${cfg.BTC_HOT_WALLET_ADDRESS}, SOL=${cfg.SOL_HOT_WALLET_ADDRESS})`);
  } else {
    console.log('[signer] Hot Wallet multi-chaine (TRON/BTC/SOL) non configure -> EVM uniquement actif.');
  }
}

async function failWithdrawal(bwId, txRowId, reason) {
  const msg = String(reason || 'Erreur inconnue').slice(0, 240);
  await query('UPDATE blockchain_withdrawals SET status="failed",error_msg=? WHERE id=?', [msg, bwId]);
  await query('UPDATE transactions SET status="failed",error_msg=? WHERE id=?', [msg, txRowId]);
  console.error(`[signer] Retrait #${bwId} en echec : ${msg}`);
}

async function processSent(net) {
  const provider = cfg.getProvider(net.code);
  const sentRows = await query(
    'SELECT * FROM blockchain_withdrawals WHERE network=? AND status="sent" ORDER BY id ASC LIMIT 30',
    [net.code]
  );
  if (!sentRows.length) return;
  const latest = await provider.getBlockNumber();
  const reqConf = Number(net.confirmations);

  for (const bw of sentRows) {
    if (!bw.txid) continue;
    const receipt = await provider.getTransactionReceipt(bw.txid);
    if (!receipt) continue;
    const conf = Math.max(0, latest - Number(receipt.blockNumber) + 1);
    await query('UPDATE transactions SET confirmations=? WHERE id=?', [conf, bw.tx_row_id]);

    if (receipt.status === 0) {
      await failWithdrawal(bw.id, bw.tx_row_id, 'Transaction revertie sur la blockchain (status=0)');
      continue;
    }
    if (conf < reqConf) continue;

    const gasWei = receipt.gasUsed * (receipt.gasPrice ?? receipt.effectiveGasPrice ?? 0n);
    const gasPaid = cfg.formatUnitsTrunc8(gasWei, 18);
    await query('UPDATE blockchain_withdrawals SET gas_paid=? WHERE id=?', [gasPaid, bw.id]);
    await enqueueCommand(Number(bw.user_id), 'wd_chain_confirm', { bw_id: Number(bw.id) });
    console.log(`[signer][${net.code}] Retrait #${bw.id} confirme (${conf} blocs, gas=${gasPaid}) -> engine.php`);
  }
}

async function processApproved(net) {
  const code = net.code;
  const rows = await query(
    'SELECT * FROM blockchain_withdrawals WHERE network=? AND status="approved" ORDER BY id ASC LIMIT 5',
    [code]
  );
  if (!rows.length) return;

  const provider = cfg.getProvider(code);
  const signer = hotWalletBase.connect(provider);

  for (const bw of rows) {
    const claim = await query(
      'UPDATE blockchain_withdrawals SET status="broadcasting" WHERE id=? AND status="approved"',
      [bw.id]
    );
    if (!claim.affectedRows) continue;
    await query('UPDATE transactions SET status="broadcasting" WHERE id=?', [bw.tx_row_id]);

    try {
      const anRows = await query(
        'SELECT * FROM asset_networks WHERE asset=? AND network=? AND withdraw_enabled=1',
        [bw.asset, code]
      );
      if (!anRows.length) throw new Error(`Retrait ${bw.asset}/${code} desactive`);
      const an = anRows[0];

      const toAddress = ethers.getAddress(bw.to_address);
      const amtNum = Number(bw.amount_net);
      if (amtNum <= 0) throw new Error('Montant net nul');
      if (amtNum > Number(an.max_withdraw_auto)) {
        throw new Error(`Plafond Hot Wallet depasse (${an.max_withdraw_auto} ${bw.asset}) : reglez depuis le Cold Wallet.`);
      }

      const dayRows = await query(
        `SELECT COALESCE(SUM(amount_net),0) s FROM blockchain_withdrawals
         WHERE asset=? AND network=? AND status IN ("sent","confirmed") AND created_at>=NOW()-INTERVAL 1 DAY`,
        [bw.asset, code]
      );
      if (Number(dayRows[0].s) + amtNum > Number(an.daily_withdraw_cap)) {
        throw new Error(`Plafond journalier Hot Wallet atteint (${an.daily_withdraw_cap} ${bw.asset}/24h).`);
      }

      const decimals = Number(an.decimals);
      const rawAmount = cfg.parseUnitsSafe(bw.amount_net, decimals);
      const { overrides, effectivePrice } = await cfg.buildFeeOverrides(provider, code);
      const nativeBal = await provider.getBalance(signer.address);
      const nonce = await provider.getTransactionCount(signer.address, 'pending');

      let tx;
      if (Number(an.is_native) === 1) {
        const gasLimit = await cfg.estimateNativeGasLimit(provider, signer.address, toAddress, rawAmount);
        const gasCost = gasLimit * effectivePrice;
        if (nativeBal < rawAmount + gasCost) {
          throw new Error(`Solde Hot Wallet insuffisant (${cfg.formatUnitsTrunc8(nativeBal, 18)} ${bw.asset} disponible).`);
        }
        tx = await signer.sendTransaction({ to: toAddress, value: rawAmount, gasLimit, nonce, ...overrides });
      } else {
        const contractAddr = cfg.IS_MAINNET ? an.contract_mainnet : an.contract_testnet;
        if (!contractAddr || !ethers.isAddress(contractAddr)) {
          throw new Error(`Contrat token absent pour ${bw.asset}/${code} (${cfg.NETWORK_MODE})`);
        }
        const token = new ethers.Contract(contractAddr, cfg.ERC20_ABI, signer);
        const tokenBal = await token.balanceOf(signer.address);
        if (tokenBal < rawAmount) {
          throw new Error(`Solde token Hot Wallet insuffisant (${cfg.formatUnitsTrunc8(tokenBal, decimals)} ${bw.asset}).`);
        }
        const estGas = await token.transfer.estimateGas(toAddress, rawAmount);
        const gasLimit = (estGas * 125n) / 100n;
        const gasCost = gasLimit * effectivePrice;
        if (nativeBal < gasCost) {
          throw new Error(`Gas natif (${net.native_asset}) insuffisant sur le Hot Wallet.`);
        }
        tx = await token.transfer(toAddress, rawAmount, { gasLimit, nonce, ...overrides });
      }

      await query(
        'UPDATE blockchain_withdrawals SET status="sent",txid=?,nonce=?,error_msg=NULL WHERE id=?',
        [tx.hash, nonce, bw.id]
      );
      await query(
        'UPDATE transactions SET status="sent",txid=?,error_msg=NULL WHERE id=?',
        [tx.hash, bw.tx_row_id]
      );
      console.log(`[signer][${code}] Retrait #${bw.id} diffuse : ${bw.amount_net} ${bw.asset} -> ${toAddress} tx=${tx.hash}`);
    } catch (err) {
      cfg.rotateProvider(code);
      await failWithdrawal(bw.id, bw.tx_row_id, cfg.formatRpcError(err));
    }
  }
}

async function checkColdWalletAlerts(nets) {
  const alerts = [];
  for (const net of nets) {
    try {
      const provider = cfg.getProvider(net.code);
      const ans = await query('SELECT * FROM asset_networks WHERE network=?', [net.code]);
      for (const an of ans) {
        const threshold = Number(an.daily_withdraw_cap) * 1.5;
        if (threshold <= 0) continue;
        let bal = 0;
        if (Number(an.is_native) === 1) {
          bal = Number(cfg.formatUnitsTrunc8(await provider.getBalance(hotWalletBase.address), 18));
        } else {
          const c = cfg.IS_MAINNET ? an.contract_mainnet : an.contract_testnet;
          if (!c || !ethers.isAddress(c)) continue;
          const token = new ethers.Contract(c, cfg.ERC20_ABI, provider);
          bal = Number(cfg.formatUnitsTrunc8(await token.balanceOf(hotWalletBase.address), Number(an.decimals)));
        }
        if (bal > threshold) {
          alerts.push(`${an.asset} (${net.code}) : ${bal} sur Hot Wallet > seuil ${threshold} — transférer l'excédent vers le Cold Wallet`);
        }
      }
    } catch (_) {}
  }
  await setSetting('cold_wallet_alert', alerts.join(' | ').slice(0, 250));
}

async function processExtraNetwork(net) {
  if (!hotMultichainSeed) return;
  const mod = EXTRA_CHAINS[net.family];
  if (!mod) return;

  const sentRows = await query(
    'SELECT * FROM blockchain_withdrawals WHERE network=? AND status="sent" ORDER BY id ASC LIMIT 30',
    [net.code]
  );
  if (sentRows.length) await mod.checkConfirmations(net, sentRows);

  const rows = await query(
    'SELECT * FROM blockchain_withdrawals WHERE network=? AND status="approved" ORDER BY id ASC LIMIT 5',
    [net.code]
  );
  for (const bw of rows) {
    const claim = await query(
      'UPDATE blockchain_withdrawals SET status="broadcasting" WHERE id=? AND status="approved"',
      [bw.id]
    );
    if (!claim.affectedRows) continue;
    await query('UPDATE transactions SET status="broadcasting" WHERE id=?', [bw.tx_row_id]);
    try {
      const anRows = await query(
        'SELECT * FROM asset_networks WHERE asset=? AND network=? AND withdraw_enabled=1',
        [bw.asset, net.code]
      );
      if (!anRows.length) throw new Error(`Retrait ${bw.asset}/${net.code} desactive`);
      const an = anRows[0];
      const amtNum = Number(bw.amount_net);
      if (amtNum <= 0) throw new Error('Montant net nul');
      if (amtNum > Number(an.max_withdraw_auto)) {
        throw new Error(`Plafond Hot Wallet depasse (${an.max_withdraw_auto} ${bw.asset}) : reglez depuis le Cold Wallet.`);
      }
      const dayRows = await query(
        `SELECT COALESCE(SUM(amount_net),0) s FROM blockchain_withdrawals
         WHERE asset=? AND network=? AND status IN ("sent","confirmed") AND created_at>=NOW()-INTERVAL 1 DAY`,
        [bw.asset, net.code]
      );
      if (Number(dayRows[0].s) + amtNum > Number(an.daily_withdraw_cap)) {
        throw new Error(`Plafond journalier Hot Wallet atteint (${an.daily_withdraw_cap} ${bw.asset}/24h).`);
      }

      const res = await mod.sendWithdrawal(net, bw, an, hotMultichainSeed);
      await query(
        'UPDATE blockchain_withdrawals SET status="sent",txid=?,nonce=?,gas_paid=COALESCE(?,gas_paid),error_msg=NULL WHERE id=?',
        [res.txid, res.nonce ?? null, res.gasPaid ?? null, bw.id]
      );
      await query(
        'UPDATE transactions SET status="sent",txid=?,error_msg=NULL WHERE id=?',
        [res.txid, bw.tx_row_id]
      );
      console.log(`[signer][${net.code}] Retrait #${bw.id} diffuse : ${bw.amount_net} ${bw.asset} -> ${bw.to_address} tx=${res.txid}`);
    } catch (err) {
      mod.rotateRpc();
      await failWithdrawal(bw.id, bw.tx_row_id, cfg.formatRpcError(err));
    }
  }
}

function safeEqual(a, b) {
  const ba = Buffer.from(String(a || ''), 'utf8');
  const bb = Buffer.from(String(b || ''), 'utf8');
  if (ba.length !== bb.length || ba.length === 0) return false;
  return crypto.timingSafeEqual(ba, bb);
}

function startSwapServer() {
  const server = http.createServer((req, res) => {
    res.setHeader('Content-Type', 'application/json');
    if (req.method === 'GET' && req.url === '/health') {
      res.end(JSON.stringify({ ok: true, mode: cfg.NETWORK_MODE, role: 'signer' }));
      return;
    }
    if (req.method === 'POST' && req.url === '/api/swap') {
      if (!safeEqual(req.headers['x-wallet-secret'], cfg.WALLET_API_SECRET)) {
        res.statusCode = 401;
        res.end(JSON.stringify({ error: 'Non autorise' }));
        return;
      }
      let raw = '';
      req.on('data', (chunk) => {
        raw += chunk;
        if (raw.length > 8192) req.destroy();
      });
      req.on('end', async () => {
        try {
          const body = JSON.parse(raw || '{}');
          const out = await executeExternalSwap(body, hotWalletBase, hotMultichainSeed);
          res.end(JSON.stringify(out));
        } catch (err) {
          res.statusCode = 400;
          res.end(JSON.stringify({ error: cfg.formatRpcError(err) }));
        }
      });
      return;
    }
    res.statusCode = 404;
    res.end(JSON.stringify({ error: 'Endpoint inconnu' }));
  });
  server.listen(cfg.SIGNER_API_PORT, '127.0.0.1', () => {
    console.log(`[signer] API swap ecoute sur http://127.0.0.1:${cfg.SIGNER_API_PORT}`);
  });
}

async function loop() {
  await initHotWallet();
  startSwapServer();
  let running = false;
  let lastAlertCheck = 0;

  const tick = async () => {
    if (running) return;
    running = true;
    try {
      await setSetting('signer_hb', Math.floor(Date.now() / 1000));
      const nets = await query('SELECT * FROM networks WHERE active=1 AND family="evm"');
      const extraNets = await query('SELECT * FROM networks WHERE active=1 AND family IN ("tron","utxo","sol")');
      for (const net of nets) {
        try {
          await processSent(net);
          await processApproved(net);
        } catch (err) {
          cfg.rotateProvider(net.code);
          console.error(`[signer][${net.code}] Erreur :`, cfg.formatRpcError(err));
        }
      }
      for (const net of extraNets) {
        try {
          await processExtraNetwork(net);
        } catch (err) {
          if (EXTRA_CHAINS[net.family]) EXTRA_CHAINS[net.family].rotateRpc();
          console.error(`[signer][${net.code}] Erreur :`, cfg.formatRpcError(err));
        }
      }
      if (Date.now() - lastAlertCheck > 300000) {
        lastAlertCheck = Date.now();
        await checkColdWalletAlerts(nets);
      }
    } catch (err) {
      console.error('[signer] Erreur boucle :', err.message);
    } finally {
      running = false;
    }
  };

  await tick();
  setInterval(tick, cfg.SIGNER_POLL_MS);
}

if (require.main === module) {
  loop().catch((err) => {
    console.error('[signer] Arret fatal :', err.message);
    process.exit(1);
  });
}

module.exports = { loop };
