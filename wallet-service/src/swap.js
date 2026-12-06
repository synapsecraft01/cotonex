/**
 * Routeur de swap externe Mainnet (Mode Zéro Capital / sans fonds d'avance sur un autre exchange).
 * 1. Meme chaine EVM (BSC / AVAX / ETH) : swap on-chain direct via ParaSwap v5 depuis le Hot Wallet.
 * 2. Inter-chaines (BTC, SOL, TRX, XRP, etc.) : swap via API ChangeNOW v2 directement entre nos Hot Wallets.
 */
const { ethers } = require('ethers');
const cfg = require('./config');
const { query } = require('./db');
const tronChain = require('./chains/tron');
const btcChain = require('./chains/btc');
const solChain = require('./chains/sol');

const NATIVE_SENTINEL = '0xEeeeeEeeeEeEeeEeEeEeeEEEeeeeEeeeeeeeEEeE';
const ERC20_APPROVE_ABI = [
  ...cfg.ERC20_ABI,
  'function allowance(address owner, address spender) view returns (uint256)',
  'function approve(address spender, uint256 value) returns (bool)',
];

const CN_ASSET_MAP = {
  BTC: { ticker: 'btc', net: 'btc', fam: 'utxo' },
  ETH: { ticker: 'eth', net: 'eth', fam: 'evm' },
  BNB: { ticker: 'bnb', net: 'bsc', fam: 'evm' },
  SOL: { ticker: 'sol', net: 'sol', fam: 'sol' },
  TRX: { ticker: 'trx', net: 'trx', fam: 'tron' },
  AVAX: { ticker: 'avax', net: 'cchain', fam: 'evm' },
  LINK: { ticker: 'link', net: 'eth', fam: 'evm' },
  USDT: { ticker: 'usdt', net: 'bsc', fam: 'evm' }, // Priorite BSC (frais bas)
  XRP: { ticker: 'xrp', net: 'xrp', fam: null },
  ADA: { ticker: 'ada', net: 'ada', fam: null },
  DOGE: { ticker: 'doge', net: 'doge', fam: null },
  DOT: { ticker: 'dot', net: 'dot', fam: null },
  LTC: { ticker: 'ltc', net: 'ltc', fam: null },
};

async function findCommonEvmPair(fromAsset, toAsset) {
  const rows = await query(
    `SELECT a1.network, n.chain_id_mainnet chain_id,
            a1.is_native f_native, a1.contract_mainnet f_contract, a1.decimals f_dec,
            a2.is_native t_native, a2.contract_mainnet t_contract, a2.decimals t_dec
     FROM asset_networks a1
     JOIN asset_networks a2 ON a2.network=a1.network
     JOIN networks n ON n.code=a1.network
     WHERE a1.asset=? AND a2.asset=? AND n.family="evm" AND n.active=1
     ORDER BY FIELD(a1.network,"BSC","AVAX","ETH") LIMIT 1`,
    [fromAsset, toAsset]
  );
  return rows[0] || null;
}

async function swapViaParaswap(pair, amountInStr, minOutStr, hotWalletBase) {
  const code = pair.network;
  const chainId = Number(pair.chain_id);
  const provider = cfg.getProvider(code);
  const signer = hotWalletBase.connect(provider);

  const srcToken = Number(pair.f_native) === 1 ? NATIVE_SENTINEL : pair.f_contract;
  const destToken = Number(pair.t_native) === 1 ? NATIVE_SENTINEL : pair.t_contract;
  if (!srcToken || !destToken) throw new Error(`Contrat manquant pour swap DEX sur ${code}`);

  const srcDec = Number(pair.f_dec);
  const destDec = Number(pair.t_dec);
  const srcAmount = cfg.parseUnitsSafe(amountInStr, srcDec).toString();

  const priceUrl = `https://apiv5.paraswap.io/prices?srcToken=${srcToken}&srcDecimals=${srcDec}&destToken=${destToken}&destDecimals=${destDec}&amount=${srcAmount}&side=SELL&network=${chainId}`;
  const priceRes = await fetch(priceUrl, { signal: AbortSignal.timeout(10000) });
  const priceJson = await priceRes.json();
  if (!priceRes.ok || !priceJson.priceRoute) {
    throw new Error(priceJson.error || `ParaSwap devis impossible sur ${code}`);
  }

  const route = priceJson.priceRoute;
  const expectedOutStr = cfg.formatUnitsTrunc8(BigInt(route.destAmount), destDec);
  if (Number(expectedOutStr) < Number(minOutStr) * 0.985) {
    throw new Error(`Glissement de prix trop élevé sur DEX (${expectedOutStr} < ${minOutStr})`);
  }

  // Approve ERC-20 si besoin
  if (Number(pair.f_native) !== 1) {
    const token = new ethers.Contract(srcToken, ERC20_APPROVE_ABI, signer);
    const spender = route.tokenTransferProxy;
    const curAllow = await token.allowance(signer.address, spender);
    if (curAllow < BigInt(srcAmount)) {
      const { overrides } = await cfg.buildFeeOverrides(provider, code);
      const appTx = await token.approve(spender, ethers.MaxUint256, { ...overrides });
      await appTx.wait(1);
    }
  }

  const txBuildRes = await fetch(`https://apiv5.paraswap.io/transactions/${chainId}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      srcToken,
      destToken,
      srcAmount,
      priceRoute: route,
      userAddress: signer.address,
      slippage: 100, // 1%
    }),
    signal: AbortSignal.timeout(10000),
  });
  const txBuild = await txBuildRes.json();
  if (!txBuildRes.ok || !txBuild.to || !txBuild.data) {
    throw new Error(txBuild.error || 'ParaSwap construction transaction échouée');
  }

  const { overrides } = await cfg.buildFeeOverrides(provider, code);
  const tx = await signer.sendTransaction({
    to: txBuild.to,
    data: txBuild.data,
    value: BigInt(txBuild.value || '0'),
    ...overrides,
  });
  const receipt = await tx.wait(1);
  if (!receipt || receipt.status !== 1) {
    throw new Error(`Swap DEX échoué on-chain (${tx.hash})`);
  }
  return {
    provider: `paraswap:${code}`,
    txid: tx.hash,
    amount_out: expectedOutStr,
  };
}

async function swapViaChangeNow(fromAsset, toAsset, amountInStr, hotWalletBase, hotMultichainSeed) {
  if (!cfg.CHANGENOW_API_KEY) {
    throw new Error('Conversion cross-chain en mode Zéro Capital : renseignez CHANGENOW_API_KEY dans .env ou activez le mode Pool.');
  }
  const fMeta = CN_ASSET_MAP[fromAsset];
  const tMeta = CN_ASSET_MAP[toAsset];
  if (!fMeta || !tMeta || !fMeta.fam || !tMeta.fam) {
    throw new Error(`Paire ${fromAsset}/${toAsset} non supportée en envoi automatique : activez le mode Pool.`);
  }

  const hotByFam = {
    evm: hotWalletBase.address,
    tron: hotMultichainSeed ? tronChain.getHotWalletInfo(hotMultichainSeed).address : '',
    utxo: hotMultichainSeed ? btcChain.getHotWalletInfo(hotMultichainSeed).address : '',
    sol: hotMultichainSeed ? solChain.getHotWalletInfo(hotMultichainSeed).address : '',
  };
  const payoutAddr = hotByFam[tMeta.fam];
  if (!payoutAddr) throw new Error(`Hot Wallet cible (${tMeta.fam}) non configuré.`);

  const createRes = await fetch('https://api.changenow.io/v2/exchange', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'x-changenow-api-key': cfg.CHANGENOW_API_KEY,
    },
    body: JSON.stringify({
      fromCurrency: fMeta.ticker,
      toCurrency: tMeta.ticker,
      fromNetwork: fMeta.net,
      toNetwork: tMeta.net,
      fromAmount: String(amountInStr),
      address: payoutAddr,
      flow: 'standard',
    }),
    signal: AbortSignal.timeout(12000),
  });
  const order = await createRes.json();
  if (!createRes.ok || !order.payinAddress || !order.id) {
    throw new Error(order.message || 'ChangeNOW création échange refusée');
  }

  // Envoyer le montant exact depuis le Hot Wallet source vers order.payinAddress
  const netCode = fMeta.net.toUpperCase() === 'CCHAIN' ? 'AVAX' : fMeta.net.toUpperCase();
  const anRows = await query('SELECT * FROM asset_networks WHERE asset=? AND network=?', [fromAsset, netCode]);
  if (!anRows.length) throw new Error(`Réseau source ${netCode} non configuré`);
  const an = anRows[0];

  let txid;
  if (fMeta.fam === 'evm') {
    const provider = cfg.getProvider(netCode);
    const signer = hotWalletBase.connect(provider);
    const { overrides } = await cfg.buildFeeOverrides(provider, netCode);
    const rawAmt = cfg.parseUnitsSafe(amountInStr, Number(an.decimals));
    if (Number(an.is_native) === 1) {
      const tx = await signer.sendTransaction({ to: order.payinAddress, value: rawAmt, ...overrides });
      txid = tx.hash;
    } else {
      const token = new ethers.Contract(an.contract_mainnet, cfg.ERC20_ABI, signer);
      const tx = await token.transfer(order.payinAddress, rawAmt, { ...overrides });
      txid = tx.hash;
    }
  } else {
    const mod = fMeta.fam === 'tron' ? tronChain : (fMeta.fam === 'utxo' ? btcChain : solChain);
    const res = await mod.sendWithdrawal({ code: netCode, native_asset: netCode }, { to_address: order.payinAddress, amount_net: amountInStr, asset: fromAsset }, an, hotMultichainSeed);
    txid = res.txid;
  }

  return {
    provider: 'changenow',
    external_id: order.id,
    txid,
    amount_out: cfg.formatUnitsTrunc8(cfg.parseUnitsSafe(String(order.toAmount || '0'), 8), 8),
  };
}

async function executeExternalSwap({ from, to, amount_in, min_out }, hotWalletBase, hotMultichainSeed) {
  if (!cfg.IS_MAINNET) {
    throw new Error('Swap externe réel disponible uniquement en Mainnet.');
  }
  const commonEvm = await findCommonEvmPair(from, to);
  if (commonEvm) {
    return swapViaParaswap(commonEvm, amount_in, min_out, hotWalletBase);
  }
  return swapViaChangeNow(from, to, amount_in, hotWalletBase, hotMultichainSeed);
}

module.exports = { executeExternalSwap };
