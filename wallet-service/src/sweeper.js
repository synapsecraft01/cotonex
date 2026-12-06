/**
 * SWEEPER SELF-CUSTODY (CONSOLIDATION DES DEPOTS VERS LE HOT WALLET)
 * Regroupe periodiquement les fonds recus sur les adresses utilisateurs vers EVM_HOT_WALLET_ADDRESS.
 * Compatible EIP-1559 (ETH/AVAX) et legacy (BSC), avec injection de gas automatique pour les tokens ERC-20.
 */
const fs = require('fs');
const { ethers } = require('ethers');
const cfg = require('./config');
const { query, setSetting } = require('./db');
const tronChain = require('./chains/tron');
const btcChain = require('./chains/btc');
const solChain = require('./chains/sol');

const EXTRA_CHAINS = {
  tron: tronChain,
  utxo: btcChain,
  sol: solChain,
};

let depositRootNode = null;
let depositSeed = null;
let hotWalletBase = null;
let hotMultichainSeed = null;
const retryCooldown = new Map();

async function init() {
  if (!fs.existsSync(cfg.DEPOSIT_WALLET_KEYSTORE)) {
    throw new Error(`Keystore deposit-master introuvable : ${cfg.DEPOSIT_WALLET_KEYSTORE}`);
  }
  const enc = JSON.parse(fs.readFileSync(cfg.DEPOSIT_WALLET_KEYSTORE, 'utf8'));
  const dec = cfg.decryptSecretJson(enc, cfg.DEPOSIT_WALLET_PASSWORD);
  const mnemonic = ethers.Mnemonic.fromPhrase(dec.phrase);
  depositRootNode = ethers.HDNodeWallet.fromMnemonic(mnemonic, dec.path || "m/44'/60'/0'/0");
  depositSeed = Buffer.from(mnemonic.computeSeed().slice(2), 'hex');

  const hotJson = fs.readFileSync(cfg.HOT_WALLET_KEYSTORE, 'utf8');
  hotWalletBase = await ethers.Wallet.fromEncryptedJson(hotJson, cfg.HOT_WALLET_PASSWORD);
  console.log(`[sweeper] Pret -> consolidation EVM vers Hot Wallet ${hotWalletBase.address}`);

  if (fs.existsSync(cfg.HOT_MULTICHAIN_KEYSTORE) && cfg.HOT_MULTICHAIN_PASSWORD) {
    const mcEnc = JSON.parse(fs.readFileSync(cfg.HOT_MULTICHAIN_KEYSTORE, 'utf8'));
    const mcDec = cfg.decryptSecretJson(mcEnc, cfg.HOT_MULTICHAIN_PASSWORD);
    hotMultichainSeed = Buffer.from(ethers.Mnemonic.fromPhrase(mcDec.phrase).computeSeed().slice(2), 'hex');
    console.log('[sweeper] Consolidation TRON/BTC/SOL activee.');
  }
}

async function sweepNetwork(net) {
  const code = net.code;
  const provider = cfg.getProvider(code);
  const hotSigner = hotWalletBase.connect(provider);

  const pending = await query(
    `SELECT d.user_id, d.address, d.asset, da.derivation_index,
            GROUP_CONCAT(d.id) ids, SUM(d.amount) total_amt,
            MAX(d.sweep_status) max_st
     FROM blockchain_deposits d
     JOIN deposit_addresses da ON da.user_id=d.user_id AND da.network=d.network
     WHERE d.network=? AND d.status="credited" AND d.sweep_status IN ("pending","gas_sent","failed")
     GROUP BY d.user_id, d.address, d.asset, da.derivation_index
     LIMIT 10`,
    [code]
  );
  if (!pending.length) return;

  const { overrides, effectivePrice } = await cfg.buildFeeOverrides(provider, code);

  for (const grp of pending) {
    const coolKey = `${code}:${grp.address}:${grp.asset}`;
    if (grp.max_st === 'failed' && (retryCooldown.get(coolKey) || 0) > Date.now()) {
      continue;
    }

    const ids = grp.ids.split(',').map(Number);
    const placeholders = ids.map(() => '?').join(',');
    try {
      const anRows = await query('SELECT * FROM asset_networks WHERE asset=? AND network=?', [grp.asset, code]);
      if (!anRows.length) continue;
      const an = anRows[0];
      if (Number(grp.total_amt) < Number(an.sweep_min)) continue;

      const childWallet = depositRootNode.deriveChild(Number(grp.derivation_index)).connect(provider);
      if (childWallet.address.toLowerCase() !== grp.address.toLowerCase()) {
        throw new Error(`Adresse derivee differente pour index ${grp.derivation_index}`);
      }

      if (Number(an.is_native) === 1) {
        const bal = await provider.getBalance(childWallet.address);
        const probeVal = bal > 2n ? bal / 2n : 1n;
        const gasLimit = await cfg.estimateNativeGasLimit(provider, childWallet.address, hotWalletBase.address, probeVal);
        const gasCost = gasLimit * effectivePrice;
        if (bal <= gasCost) {
          // Si deja vide (ex: deja consolide), marquer skipped/swept proprement
          const st = bal === 0n ? 'swept' : 'skipped';
          await query(`UPDATE blockchain_deposits SET sweep_status=?,sweep_error=NULL WHERE id IN (${placeholders})`, [st, ...ids]);
          continue;
        }
        const sendVal = bal - gasCost;
        const nonce = await provider.getTransactionCount(childWallet.address, 'pending');
        const tx = await childWallet.sendTransaction({
          to: hotWalletBase.address,
          value: sendVal,
          gasLimit,
          nonce,
          ...overrides,
        });
        console.log(`[sweeper][${code}] Diffusion consolidation : ${cfg.formatUnitsTrunc8(sendVal, 18)} ${grp.asset} -> Hot Wallet tx=${tx.hash}`);
        const receipt = await tx.wait(1);
        if (!receipt || receipt.status !== 1) {
          throw new Error(`Transaction sweep echouee on-chain (${tx.hash})`);
        }
        await query(
          `UPDATE blockchain_deposits SET sweep_status="swept",sweep_txid=?,sweep_error=NULL WHERE id IN (${placeholders})`,
          [tx.hash, ...ids]
        );
        retryCooldown.delete(coolKey);
        console.log(`[sweeper][${code}] Natif consolide avec succes : ${cfg.formatUnitsTrunc8(sendVal, 18)} ${grp.asset} tx=${tx.hash}`);
      } else {
        const contractAddr = cfg.IS_MAINNET ? an.contract_mainnet : an.contract_testnet;
        if (!contractAddr || !ethers.isAddress(contractAddr)) continue;
        const token = new ethers.Contract(contractAddr, cfg.ERC20_ABI, childWallet);
        const tokenBal = await token.balanceOf(childWallet.address);
        if (tokenBal === 0n) {
          await query(`UPDATE blockchain_deposits SET sweep_status="swept",sweep_error=NULL WHERE id IN (${placeholders})`, ids);
          continue;
        }

        const estGas = await token.transfer.estimateGas(hotWalletBase.address, tokenBal).catch(() => 65000n);
        const gasLimit = (estGas * 130n) / 100n;
        const neededGas = gasLimit * effectivePrice;
        const childNativeBal = await provider.getBalance(childWallet.address);

        if (childNativeBal < neededGas) {
          const topUp = ((neededGas - childNativeBal) * 120n) / 100n;
          const topUpGasLimit = await cfg.estimateNativeGasLimit(provider, hotSigner.address, childWallet.address, topUp);
          const hotBal = await provider.getBalance(hotSigner.address);
          if (hotBal < topUp + topUpGasLimit * effectivePrice) {
            throw new Error(`Hot Wallet sans gas (${net.native_asset}) pour alimenter le sweep ERC-20`);
          }
          const gNonce = await provider.getTransactionCount(hotSigner.address, 'pending');
          const gtx = await hotSigner.sendTransaction({
            to: childWallet.address,
            value: topUp,
            gasLimit: topUpGasLimit,
            nonce: gNonce,
            ...overrides,
          });
          await gtx.wait(1);
          await query(`UPDATE blockchain_deposits SET sweep_status="gas_sent",sweep_error=NULL WHERE id IN (${placeholders})`, ids);
          console.log(`[sweeper][${code}] Gas envoye a ${childWallet.address} tx=${gtx.hash}`);
          continue;
        }

        const tNonce = await provider.getTransactionCount(childWallet.address, 'pending');
        const tx = await token.transfer(hotWalletBase.address, tokenBal, { gasLimit, nonce: tNonce, ...overrides });
        const receipt = await tx.wait(1);
        if (!receipt || receipt.status !== 1) {
          throw new Error(`Transaction sweep token echouee on-chain (${tx.hash})`);
        }
        await query(
          `UPDATE blockchain_deposits SET sweep_status="swept",sweep_txid=?,sweep_error=NULL WHERE id IN (${placeholders})`,
          [tx.hash, ...ids]
        );
        retryCooldown.delete(coolKey);
        console.log(`[sweeper][${code}] Token consolide : ${cfg.formatUnitsTrunc8(tokenBal, Number(an.decimals))} ${grp.asset} tx=${tx.hash}`);
      }
    } catch (err) {
      const msg = cfg.formatRpcError(err).slice(0, 240);
      retryCooldown.set(coolKey, Date.now() + 180000);
      cfg.rotateProvider(code);
      await query(
        `UPDATE blockchain_deposits SET sweep_status="failed",sweep_error=? WHERE id IN (${placeholders})`,
        [msg, ...ids]
      );
      console.error(`[sweeper][${code}] Echec sweep ${grp.address} (${grp.asset}) :`, msg);
    }
  }
}

async function sweepExtraNetwork(net) {
  if (!hotMultichainSeed || !depositSeed) return;
  const mod = EXTRA_CHAINS[net.family];
  if (!mod) return;

  const pending = await query(
    `SELECT d.user_id, d.address, d.asset, da.derivation_index,
            GROUP_CONCAT(d.id) ids, SUM(d.amount) total_amt,
            MAX(d.sweep_status) max_st
     FROM blockchain_deposits d
     JOIN deposit_addresses da ON da.user_id=d.user_id AND da.network=d.network
     WHERE d.network=? AND d.status="credited" AND d.sweep_status IN ("pending","gas_sent","failed")
     GROUP BY d.user_id, d.address, d.asset, da.derivation_index
     LIMIT 10`,
    [net.code]
  );
  if (!pending.length) return;

  for (const grp of pending) {
    const coolKey = `${net.code}:${grp.address}:${grp.asset}`;
    if (grp.max_st === 'failed' && (retryCooldown.get(coolKey) || 0) > Date.now()) continue;
    const ids = grp.ids.split(',').map(Number);
    const placeholders = ids.map(() => '?').join(',');
    try {
      await mod.sweepGroup(net, grp, depositSeed, hotMultichainSeed);
      retryCooldown.delete(coolKey);
    } catch (err) {
      const msg = cfg.formatRpcError(err).slice(0, 240);
      retryCooldown.set(coolKey, Date.now() + 180000);
      mod.rotateRpc();
      await query(
        `UPDATE blockchain_deposits SET sweep_status="failed",sweep_error=? WHERE id IN (${placeholders})`,
        [msg, ...ids]
      );
      console.error(`[sweeper][${net.code}] Echec sweep ${grp.address} (${grp.asset}) :`, msg);
    }
  }
}

async function loop() {
  await init();
  let running = false;
  const tick = async () => {
    if (running) return;
    running = true;
    try {
      await setSetting('sweeper_hb', Math.floor(Date.now() / 1000));
      const nets = await query('SELECT * FROM networks WHERE active=1 AND family="evm"');
      const extraNets = await query('SELECT * FROM networks WHERE active=1 AND family IN ("tron","utxo","sol")');
      for (const net of nets) {
        try {
          await sweepNetwork(net);
        } catch (err) {
          cfg.rotateProvider(net.code);
          console.error(`[sweeper][${net.code}] Erreur :`, cfg.formatRpcError(err));
        }
      }
      for (const net of extraNets) {
        try {
          await sweepExtraNetwork(net);
        } catch (err) {
          if (EXTRA_CHAINS[net.family]) EXTRA_CHAINS[net.family].rotateRpc();
          console.error(`[sweeper][${net.code}] Erreur :`, cfg.formatRpcError(err));
        }
      }
    } catch (err) {
      console.error('[sweeper] Erreur boucle :', err.message);
    } finally {
      running = false;
    }
  };
  await tick();
  setInterval(tick, cfg.SWEEPER_POLL_MS);
}

if (require.main === module) {
  loop().catch((err) => {
    console.error('[sweeper] Arret fatal :', err.message);
    process.exit(1);
  });
}

module.exports = { loop };
