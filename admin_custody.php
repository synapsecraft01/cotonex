<?php require 'inc/admin.php';$u=admin_user();$msg='';$forceBal=false;
if(post_ok()){try{
 $do=$_POST['do']??'';
 if($do==='save_an'){
  $asset=strtoupper(trim($_POST['asset']??''));$net=strtoupper(trim($_POST['network']??''));
  $minDep=dec(str_replace(',','.',$_POST['min_deposit']??'0'),'Min dépôt');
  $depFee=dec(str_replace(',','.',$_POST['deposit_fee']??'0'),'Frais dépôt');
  $minWd=dec(str_replace(',','.',$_POST['min_withdraw']??'0'),'Min retrait');
  $fee=dec(str_replace(',','.',$_POST['withdraw_fee']??'0'),'Frais retrait');
  $autoGas=!empty($_POST['auto_gas'])?1:0;
  $maxA=dec(str_replace(',','.',$_POST['max_withdraw_auto']??'0'),'Plafond auto');
  $dayC=dec(str_replace(',','.',$_POST['daily_withdraw_cap']??'0'),'Plafond jour');
  $depEn=!empty($_POST['deposit_enabled'])?1:0;
  $wdEn=!empty($_POST['withdraw_enabled'])?1:0;
  q('UPDATE asset_networks SET min_deposit=?,deposit_fee=?,min_withdraw=?,withdraw_fee=?,auto_gas=?,max_withdraw_auto=?,daily_withdraw_cap=?,deposit_enabled=?,withdraw_enabled=? WHERE asset=? AND network=?',
   [$minDep,$depFee,$minWd,$fee,$autoGas,$maxA,$dayC,$depEn,$wdEn,$asset,$net]);
  audit($u['id'],'custody_config',"$asset/$net depFee=$depFee wdFee=$fee autoGas=$autoGas dep=$depEn wd=$wdEn");
  $msg="Configuration $asset sur $net mise à jour.";
 }elseif($do==='retry_sweep'){
  $did=(int)($_POST['dep_id']??0);
  if($did>0){
   q('UPDATE blockchain_deposits SET sweep_status="pending",sweep_error=NULL WHERE id=? AND status="credited" AND sweep_status="failed"',[$did]);
   audit($u['id'],'sweep_retry','#'.$did);
   $msg="Consolidation du dépôt #$did remise en file pour le Sweeper.";
  }
 }elseif($do==='refresh_bal'){
  $forceBal=true;
 }elseif($do==='save_cold'){
  $map=['evm'=>['cold_wallet_address','cold_evm'],'tron'=>['cold_wallet_tron','cold_tron'],'utxo'=>['cold_wallet_btc','cold_btc'],'sol'=>['cold_wallet_sol','cold_sol']];
  foreach($map as $fam=>$pair){
   if(!array_key_exists($pair[1],$_POST))continue;
   $val=trim($_POST[$pair[1]]??'');
   if($val!=='')$val=validate_chain_address($fam,$val);
   set_setting($pair[0],$val);
  }
  audit($u['id'],'cold_wallet_set','multi-chain updated');
  $forceBal=true;
  $msg='Adresses Cold Wallet enregistrées (lecture seule on-chain).';
 }elseif($do==='toggle_auto_wd'){
  $on=($_POST['val']??'')==='1';
  set_setting('auto_withdraw_enabled',$on?'1':'0');
  audit($u['id'],'auto_withdraw_'.($on?'on':'off'));
  $msg=$on?'Retraits automatiques ACTIVÉS (mode hybride sous le plafond par transaction).':'Retraits automatiques DÉSACTIVÉS (tous les retraits nécessitent désormais une validation manuelle).';
 }elseif($do==='save_convert'){
  $cvOn=!empty($_POST['convert_enabled'])?'1':'0';
  $cvMode=($_POST['convert_mode']??'')==='pool'?'pool':'external';
  $cvPct=dec(str_replace(',','.',$_POST['convert_fee_pct']??'0.5'),'Pourcentage de marge');
  if(bccomp($cvPct,'20',4)>0)throw new Exception('Marge maximale autorisée : 20 %');
  $cvSim=!empty($_POST['convert_testnet_sim'])?'1':'0';
  set_setting('convert_enabled',$cvOn);
  set_setting('convert_mode',$cvMode);
  set_setting('convert_fee_pct',$cvPct);
  set_setting('convert_testnet_sim',$cvSim);
  audit($u['id'],'convert_config',"on=$cvOn mode=$cvMode pct=$cvPct sim=$cvSim");
  $msg='Paramètres de conversion enregistrés (mode : '.($cvMode==='pool'?'Pool interne':'Zéro Capital / Externe').', marge : '.$cvPct.' %).';
 }elseif($do==='fund_pool'){
  $src=$_POST['source']??'admin';
  $asset=strtoupper(trim($_POST['asset']??''));
  $amt=str_replace(',','.',trim($_POST['amount']??'0'));
  submit_cmd($u['id'],'convert_fund',['source'=>$src,'asset'=>$asset,'amount'=>$amt]);
  $msg="Mouvement du pool de liquidité effectué ($asset : $amt).";
 }
}catch(Throwable $e){$msg='Erreur : '.$e->getMessage();}}
admin_open('Blockchain / Self-Custody',$u,$msg);
$wo=watcher_online();$so=signer_online();$swo=sweeper_online();$autoWd=auto_withdraw_enabled();
$hotByFam=[
 'evm'=>cotonex_env('EVM_HOT_WALLET_ADDRESS',''),
 'tron'=>cotonex_env('TRON_HOT_WALLET_ADDRESS',''),
 'utxo'=>cotonex_env('BTC_HOT_WALLET_ADDRESS',''),
 'sol'=>cotonex_env('SOL_HOT_WALLET_ADDRESS',''),
];
$coldByFam=[
 'evm'=>setting('cold_wallet_address','')?:cotonex_env('EVM_COLD_WALLET_ADDRESS',''),
 'tron'=>setting('cold_wallet_tron',''),
 'utxo'=>setting('cold_wallet_btc',''),
 'sol'=>setting('cold_wallet_sol',''),
];
$hotAddr=$hotByFam['evm'];$coldAddr=$coldByFam['evm'];
$xpubSet=cotonex_env('EVM_DEPOSIT_XPUB','')!==''?'EVM':'';
if(cotonex_env('TRON_DEPOSIT_XPUB','')!=='')$xpubSet.=($xpubSet?' · ':'').'TRON';
if(cotonex_env('BTC_DEPOSIT_XPUB','')!=='')$xpubSet.=($xpubSet?' · ':'').'BTC';
if(is_file(__DIR__.'/wallet-service/keystore/sol-addresses.json'))$xpubSet.=($xpubSet?' · ':'').'SOL';
$xpubLabel=$xpubSet?'Configurée ('.$xpubSet.')':'Absente — lancer npm run setup-wallets';
$states=q('SELECT n.code,n.name,n.family,n.confirmations,n.explorer_testnet,n.explorer_mainnet,COALESCE(c.last_block,0) last_block,c.updated_at FROM networks n LEFT JOIN chain_state c ON c.network=n.code WHERE n.active=1 ORDER BY n.code')->fetchAll();
$netRowMap=[];foreach($states as $sr){$netRowMap[$sr['code']]=$sr;}
$ans=q('SELECT * FROM asset_networks ORDER BY network,asset')->fetchAll();
$deps=q('SELECT d.*,u.username,n.family,n.explorer_testnet,n.explorer_mainnet FROM blockchain_deposits d JOIN users u ON u.id=d.user_id JOIN networks n ON n.code=d.network ORDER BY d.id DESC LIMIT 40')->fetchAll();
$addrCount=(int)q('SELECT COUNT(*) c FROM deposit_addresses')->fetch()['c'];
$coldAlert=setting('cold_wallet_alert','');

// Passif clients par actif et solde comptable treasury (pour Solvabilite & Revenus reels)
$liabMap=[];
foreach(q('SELECT b.asset,SUM(b.available+b.locked) tot FROM balances b JOIN users u ON u.id=b.user_id AND u.role<>"bot" GROUP BY b.asset')->fetchAll() as $lr){
 $liabMap[$lr['asset']]=$lr['tot'];
}
$trMap=[];
foreach(q('SELECT b.asset,SUM(b.available+b.locked) tot FROM balances b JOIN users u ON u.id=b.user_id AND u.username="treasury" GROUP BY b.asset')->fetchAll() as $trr){
 $trMap[$trr['asset']]=$trr['tot'];
}
$cvCfg=convert_settings();
$liqId=liquidity_acct();
$poolBals=q('SELECT asset,available FROM balances WHERE user_id=? AND available>0 ORDER BY asset',[$liqId])->fetchAll();
$allAssets=q('SELECT symbol FROM assets ORDER BY symbol="USDT" DESC,symbol')->fetchAll();
$cvRecent=q('SELECT c.*,u.username FROM conversions c JOIN users u ON u.id=c.user_id ORDER BY c.id DESC LIMIT 15')->fetchAll();

// Lecture en direct des vrais soldes blockchain via Watcher (/api/balances)
$liveBal=null;$liveErr='';
if(!TEST_MODE&&$wo){
 try{$liveBal=wallet_api_call('/api/balances',['force'=>$forceBal],15);}
 catch(Throwable $e){$liveErr=$e->getMessage();}
}
?>
<?php if($coldAlert):?><p class="panel" style="border:1px solid var(--ac)"><b>Alerte trésorerie :</b> <?=h($coldAlert)?></p><?php endif?>
<div class="stats">
 <div class="panel"><small>Mode réseau</small><b class="<?=is_mainnet()?'up':''?>"><?=strtoupper(NETWORK_MODE)?></b></div>
 <div class="panel"><small>Watcher (XPUB)</small><b class="<?=$wo?'up':'dn'?>"><?=$wo?'EN LIGNE':'HORS LIGNE'?></b></div>
 <div class="panel"><small>Signer (Hot Wallet)</small><b class="<?=$so?'up':'dn'?>"><?=$so?'EN LIGNE':'HORS LIGNE'?></b></div>
 <div class="panel"><small>Adresses attribuées</small><b><?=$addrCount?></b></div>
</div>
<div class="wal">
 <div class="panel">
  <h3>Wallets Self-Custody</h3>
  <div class="row"><span class="muted">Dérivation dépôts</span><b class="<?=$xpubSet?'up':'dn'?>"><?=h($xpubLabel)?></b></div>
  <div class="row"><span class="muted">Hot EVM</span><code style="font-size:11px"><?=h($hotByFam['evm']?:'Non configurée')?></code></div>
  <div class="row"><span class="muted">Hot TRON</span><code style="font-size:11px"><?=h($hotByFam['tron']?:'Non configurée')?></code></div>
  <div class="row"><span class="muted">Hot Bitcoin</span><code style="font-size:11px"><?=h($hotByFam['utxo']?:'Non configurée')?></code></div>
  <div class="row"><span class="muted">Hot Solana</span><code style="font-size:11px"><?=h($hotByFam['sol']?:'Non configurée')?></code></div>
  <div class="row"><span class="muted">Sweeper</span><b class="<?=$swo?'up':'dn'?>"><?=$swo?'ACTIF':'INACTIF'?></b></div>
  <div class="row"><span class="muted">Retraits auto (mode hybride)</span><b class="<?=$autoWd?'up':'dn'?>"><?=$autoWd?'ACTIVÉS':'MANUEL UNIQUEMENT'?></b></div>
  <form method="post" style="margin-top:8px">
   <input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="toggle_auto_wd"><input type="hidden" name="val" value="<?=$autoWd?'0':'1'?>">
   <button class="btn <?=$autoWd?'ghost ':''?>sm" type="submit"><?=$autoWd?'Passer en validation 100 % manuelle':'Activer les retraits automatiques'?></button>
  </form>
  <form method="post" style="margin-top:10px">
   <input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="save_cold">
   <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
    <label style="margin:0">Cold EVM <input name="cold_evm" value="<?=h($coldByFam['evm'])?>" placeholder="0x..." style="padding:5px;font-size:11px"></label>
    <label style="margin:0">Cold TRON <input name="cold_tron" value="<?=h($coldByFam['tron'])?>" placeholder="T..." style="padding:5px;font-size:11px"></label>
    <label style="margin:0">Cold BTC <input name="cold_btc" value="<?=h($coldByFam['utxo'])?>" placeholder="<?=is_mainnet()?'bc1...':'tb1...'?>" style="padding:5px;font-size:11px"></label>
    <label style="margin:0">Cold SOL <input name="cold_sol" value="<?=h($coldByFam['sol'])?>" placeholder="Base58..." style="padding:5px;font-size:11px"></label>
   </div>
   <button class="btn sm" type="submit" style="margin-top:8px">Enregistrer Cold Wallets</button>
  </form>
 </div>
 <div class="panel scroll">
  <h3>État de synchronisation des blocs</h3>
  <table class="mk"><thead><tr><th>Réseau</th><th class="r">Dernier bloc</th><th class="r">Conf.</th><th>Maj</th></tr></thead><tbody>
  <?php foreach($states as $s):?><tr><td><b><?=h($s['code'])?></b> <span class="muted"><?=h($s['name'])?></span></td><td class="r"><?=number_format((int)$s['last_block'],0,',',' ')?></td><td class="r"><?=$s['confirmations']?></td><td class="muted"><?=h($s['updated_at']?:'–')?></td></tr><?php endforeach?>
  </tbody></table>
 </div>
</div>

<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
 <h2>Trésorerie réelle sur la blockchain (en direct)</h2>
 <form method="post" style="margin:0"><input type="hidden" name="csrf" value="<?=csrf()?>"><button class="btn ghost sm" name="do" value="refresh_bal">Actualiser les soldes on-chain</button></form>
</div>
<div class="panel scroll">
<?php if($liveErr):?><p class="err">Impossible de lire les soldes on-chain : <?=h($liveErr)?></p>
<?php elseif(!$liveBal||empty($liveBal['rows'])):?><p class="muted">Démarrez <b>start_wallet.bat</b> pour afficher les vrais soldes blockchain en direct.</p>
<?php else:?>
 <table class="mk">
  <thead><tr><th>Réseau</th><th>Actif</th><th class="r">Hot Wallet (réel)</th><th class="r">Adresses dépôts (à sweeper)</th><th class="r">Cold Wallet</th><th class="r">Total on-chain</th><th class="r">Passif clients (BDD)</th><th>Explorateur</th></tr></thead>
  <tbody>
  <?php foreach($liveBal['rows'] as $r):
   $totChain=bcadd(bcadd($r['hot'],$r['deposit_addrs'],8),$r['cold'],8);
   $liab=$liabMap[$r['asset']]??'0';
   $nr=$netRowMap[$r['network']]??[];
   $fam=$nr['family']??'evm';
   $rowHot=$hotByFam[$fam]??'';
   $rowCold=$coldByFam[$fam]??'';
   $expUrl=$rowHot&&$nr?chain_addr_url($nr,$rowHot):'';
  ?>
   <tr>
    <td><b><?=h($r['network'])?></b></td>
    <td><b><?=h($r['asset'])?></b></td>
    <td class="r <?=bccomp($r['hot'],'0',8)>0?'up':''?>"><?=n($r['hot'])?></td>
    <td class="r"><?=n($r['deposit_addrs'])?></td>
    <td class="r muted"><?=$rowCold?n($r['cold']):'–'?></td>
    <td class="r"><b><?=n($totChain)?></b></td>
    <td class="r muted"><?=n($liab)?></td>
    <td><?php if($expUrl):?><a href="<?=h($expUrl)?>" target="_blank" rel="noopener">Hot Wallet ↗</a><?php endif?><?php if(!empty($r['error'])):?> <span class="dn" title="<?=h($r['error'])?>">RPC ⚠</span><?php endif?></td>
   </tr>
  <?php endforeach?>
  </tbody>
 </table>
 <p class="muted" style="margin:8px 0 0;font-size:11px">Soldes lus directement depuis chaque blockchain (cache 20 s).</p>
<?php endif?>
</div>

<?php if($liveBal&&!empty($liveBal['rows'])):
 $byAsset=[];
 foreach($liveBal['rows'] as $r){
  $a=$r['asset'];
  if(!isset($byAsset[$a]))$byAsset[$a]=['hot'=>'0','dep'=>'0','cold'=>'0','tot'=>'0'];
  $byAsset[$a]['hot']=bcadd($byAsset[$a]['hot'],$r['hot'],8);
  $byAsset[$a]['dep']=bcadd($byAsset[$a]['dep'],$r['deposit_addrs'],8);
  $byAsset[$a]['cold']=bcadd($byAsset[$a]['cold'],$r['cold'],8);
  $byAsset[$a]['tot']=bcadd($byAsset[$a]['tot'],bcadd(bcadd($r['hot'],$r['deposit_addrs'],8),$r['cold'],8),8);
 }
 ksort($byAsset);
?>
<h2>Solvabilité & Revenus réels par actif (Preuve de réserves)</h2>
<p class="muted">Formule : <b>Excédent / Revenu réel = Total on-chain (Hot + Dépôts + Cold) − Passif clients (BDD)</b>. Tant que l'excédent est positif ou nul, 100 % des fonds clients sont couverts sur la blockchain.</p>
<div class="panel scroll">
 <table class="mk">
  <thead><tr><th>Actif</th><th class="r">Total on-chain</th><th class="r">Passif clients (BDD)</th><th class="r">Excédent / Revenu réel</th><th class="r">Trésorerie frais (BDD)</th><th class="r">Couverture</th><th>État</th></tr></thead>
  <tbody>
  <?php foreach($byAsset as $sym=>$x):
   $liab=bcadd((string)($liabMap[$sym]??'0'),'0',8);
   $tr=bcadd((string)($trMap[$sym]??'0'),'0',8);
   $diff=bcsub($x['tot'],$liab,8);
   $cmp=bccomp($diff,'0',8);
   $hasLiab=bccomp($liab,'0',8)>0;
   $ratio=$hasLiab?((float)$x['tot']/(float)$liab*100):null;
  ?>
   <tr>
    <td><b><?=h($sym)?></b></td>
    <td class="r"><?=n($x['tot'])?></td>
    <td class="r muted"><?=n($liab)?></td>
    <td class="r <?=$cmp>0?'up':($cmp<0?'dn':'muted')?>"><b><?=($cmp>0?'+':'').n($diff)?></b></td>
    <td class="r muted"><?=n($tr)?></td>
    <td class="r"><?=$ratio===null?'–':number_format($ratio,2,',',' ').' %'?></td>
    <td><?php if(!$hasLiab&&bccomp($x['tot'],'0',8)==0):?><span class="muted">Inactif</span><?php elseif($cmp>=0):?><span class="bd g">Solvable</span><?php else:?><span class="bd r">Déficit</span><?php endif?></td>
   </tr>
  <?php endforeach?>
  </tbody>
 </table>
</div>
<?php endif?>

<h2>Actifs, frais réseau dynamiques et plafonds Hot Wallet</h2>
<p class="muted">Avec <b>Gas auto</b> coché, le Watcher actualise toutes les 60 s les frais de dépôt (gas sweep) et de retrait (gas envoi) selon le vrai coût on-chain. Sur les retraits, la plateforme ajoute automatiquement sa commission de <b><?=FEE_WITHDRAW*100?> %</b>.</p>
<div class="panel scroll"><table class="mk"><thead><tr><th>Réseau</th><th>Actif</th><th>Min dépôt</th><th>Frais dépôt (gas)</th><th>Min retrait</th><th>Frais retrait (gas)</th><th>Gas auto</th><th>Plafond / tx</th><th>Plafond / jour</th><th>Dép. / Ret.</th><th></th></tr></thead><tbody>
<?php foreach($ans as $a):?>
<tr><form method="post">
 <input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="save_an"><input type="hidden" name="asset" value="<?=h($a['asset'])?>"><input type="hidden" name="network" value="<?=h($a['network'])?>">
 <td><b><?=h($a['network'])?></b></td>
 <td><b><?=h($a['asset'])?></b></td>
 <td><input name="min_deposit" value="<?=n($a['min_deposit'])?>" style="width:78px;padding:5px;margin:0"></td>
 <td><input name="deposit_fee" value="<?=n($a['deposit_fee']??0)?>" style="width:92px;padding:5px;margin:0" title="Maj: <?=h($a['gas_updated_at']??'–')?>"></td>
 <td><input name="min_withdraw" value="<?=n($a['min_withdraw'])?>" style="width:78px;padding:5px;margin:0"></td>
 <td><input name="withdraw_fee" value="<?=n($a['withdraw_fee'])?>" style="width:92px;padding:5px;margin:0" title="Maj: <?=h($a['gas_updated_at']??'–')?>"></td>
 <td style="text-align:center"><input type="checkbox" name="auto_gas" value="1" <?=(int)($a['auto_gas']??1)?'checked':''?> style="width:auto"></td>
 <td><input name="max_withdraw_auto" value="<?=n($a['max_withdraw_auto'])?>" style="width:82px;padding:5px;margin:0"></td>
 <td><input name="daily_withdraw_cap" value="<?=n($a['daily_withdraw_cap'])?>" style="width:86px;padding:5px;margin:0"></td>
 <td><label style="display:inline;margin-right:6px"><input type="checkbox" name="deposit_enabled" value="1" <?=$a['deposit_enabled']?'checked':''?> style="width:auto"> D</label><label style="display:inline"><input type="checkbox" name="withdraw_enabled" value="1" <?=$a['withdraw_enabled']?'checked':''?> style="width:auto"> R</label></td>
 <td><button class="btn sm">OK</button></td>
</form></tr>
<?php endforeach?></tbody></table></div>

<h2>Convertir — Solution évolutive & Pourcentage de marge</h2>
<p class="muted">Activez le <b>Mode Zéro Capital (Externe)</b> au démarrage sans fonds en caisse, puis basculez vous-même vers le <b>Mode Pool Interne (Instantané)</b> dès que vous aurez déposé ou accumulé des liquidités.</p>
<div class="wal">
 <form method="post" class="panel">
  <input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="save_convert">
  <h3>Réglages des conversions (<span class="<?=$cvCfg['mode']==='pool'?'up':'muted'?>"><?=$cvCfg['mode']==='pool'?'POOL INTERNE ACTIF':'ZÉRO CAPITAL (EXTERNE)'?></span>)</h3>
  <label>Mode d'exécution
   <select name="convert_mode">
    <option value="external" <?=$cvCfg['mode']==='external'?'selected':''?>>Zéro Capital — Swap Externe (DEX / Cross-Chain, sans réserves internes)</option>
    <option value="pool" <?=$cvCfg['mode']==='pool'?'selected':''?>>Pool Interne — Instantané sur mes réserves (à activer quand la caisse a des fonds)</option>
   </select>
  </label>
  <label>Pourcentage de marge prélevé sur chaque conversion (%)
   <input name="convert_fee_pct" value="<?=h($cvCfg['fee_pct'])?>" inputmode="decimal" placeholder="0.5">
  </label>
  <label class="ck" style="margin-top:10px"><input type="checkbox" name="convert_enabled" value="1" <?=$cvCfg['enabled']?'checked':''?>> Activer la page Convertir pour les utilisateurs</label>
  <?php if(!is_mainnet()):?>
   <label class="ck" style="margin-top:8px"><input type="checkbox" name="convert_testnet_sim" value="1" <?=$cvCfg['testnet_sim']?'checked':''?>> Autoriser la simulation en mode Testnet (désactivé automatiquement sur Mainnet)</label>
  <?php endif?>
  <button class="btn big" type="submit">Enregistrer les réglages Convertir</button>
 </form>

 <div class="panel">
  <h3>Réserves du Pool de liquidité (<?=count($poolBals)?> actif(s))</h3>
  <table class="mk"><thead><tr><th>Actif</th><th class="r">Disponible dans le pool</th></tr></thead><tbody>
  <?php foreach($poolBals as $pb):?><tr><td><b><?=h($pb['asset'])?></b></td><td class="r up"><?=n($pb['available'])?></td></tr><?php endforeach;if(!$poolBals):?><tr><td colspan="2" class="muted">Pool vide pour le moment.</td></tr><?php endif?>
  </tbody></table>
  <form method="post" style="margin-top:12px">
   <input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="fund_pool">
   <div style="display:grid;grid-template-columns:1.2fr .9fr 1fr;gap:6px">
    <label style="margin:0">Mouvement
     <select name="source" style="padding:6px;font-size:12px">
      <option value="admin">Mon compte Admin → Pool</option>
      <option value="treasury">Trésorerie (frais) → Pool</option>
      <option value="to_admin">Pool → Mon compte Admin</option>
     </select>
    </label>
    <label style="margin:0">Actif
     <select name="asset" style="padding:6px;font-size:12px"><?php foreach($allAssets as $aa):?><option><?=h($aa['symbol'])?></option><?php endforeach?></select>
    </label>
    <label style="margin:0">Montant
     <input name="amount" placeholder="0.00" inputmode="decimal" style="padding:6px;font-size:12px" required>
    </label>
   </div>
   <button class="btn sm" type="submit" style="margin-top:8px">Transférer</button>
  </form>
 </div>
</div>

<?php if($cvRecent):?>
<div class="panel scroll" style="margin-top:12px">
 <h3>Dernières conversions (15 dernières)</h3>
 <table class="mk"><thead><tr><th>Date</th><th>Utilisateur</th><th>Échange</th><th class="r">Envoyé</th><th class="r">Reçu</th><th class="r">Marge (%)</th><th class="r">Revenu (USDT)</th><th>Mode</th></tr></thead><tbody>
 <?php foreach($cvRecent as $cr):?>
  <tr>
   <td class="muted"><?=h(substr($cr['created_at'],0,16))?></td>
   <td><?=h($cr['username'])?></td>
   <td><b><?=h($cr['from_asset'])?> → <?=h($cr['to_asset'])?></b></td>
   <td class="r"><?=n($cr['amount_in'])?> <?=h($cr['from_asset'])?></td>
   <td class="r"><?=n($cr['amount_out'])?> <?=h($cr['to_asset'])?></td>
   <td class="r"><?=n($cr['fee_pct'],2)?> %</td>
   <td class="r up"><?=n($cr['fee_usdt'],2)?></td>
   <td><span class="bd <?=$cr['mode']=='pool'?'g':($cr['mode']=='external'?'g':'y')?>"><?=h($cr['mode'])?></span></td>
  </tr>
 <?php endforeach?></tbody></table>
</div>
<?php endif?>

<h2>Dépôts blockchain récents (40 derniers)</h2>
<div class="panel scroll"><table class="mk"><thead><tr><th>Date</th><th>Utilisateur</th><th>Réseau</th><th>Actif</th><th class="r">Brut / Frais gas</th><th>Conf.</th><th>Crédit</th><th>Sweep</th><th>TxID</th></tr></thead><tbody>
<?php foreach($deps as $d):$exp=chain_tx_url($d,$d['txid']);$swExp=$d['sweep_txid']?chain_tx_url($d,$d['sweep_txid']):'';?>
<tr>
 <td class="muted"><?=h(substr($d['created_at'],0,16))?></td>
 <td><?=h($d['username'])?></td>
 <td><b><?=h($d['network'])?></b></td>
 <td><b><?=h($d['asset'])?></b></td>
 <td class="r"><?=n($d['amount'])?><br><small>gas <?=n($d['network_fee']??0)?></small></td>
 <td><?=$d['confirmations']?></td>
 <td><span class="bd <?=$d['status']=='credited'?'g':($d['status']=='reorged'||$d['status']=='ignored'?'r':'y')?>"><?=h($d['status'])?></span></td>
 <td>
  <span class="bd <?=$d['sweep_status']=='swept'?'g':($d['sweep_status']=='failed'?'r':'y')?>" title="<?=h($d['sweep_error']??'')?>"><?=h($d['sweep_status'])?></span>
  <?php if($swExp):?> <a href="<?=h($swExp)?>" target="_blank" rel="noopener" style="font-size:11px">tx ↗</a><?php endif?>
  <?php if($d['sweep_status']=='failed'):?>
   <form method="post" style="display:inline;margin-left:4px"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="retry_sweep"><input type="hidden" name="dep_id" value="<?=$d['id']?>"><button class="x" type="submit" style="font-size:11px">Relancer</button></form>
  <?php endif?>
 </td>
 <td><a href="<?=h($exp)?>" target="_blank" rel="noopener"><?=h(substr($d['txid'],0,14))?>…</a></td>
</tr>
<?php endforeach;if(!$deps):?><tr><td colspan="9" class="muted">Aucun dépôt on-chain détecté pour le moment.</td></tr><?php endif?></tbody></table></div>
<?php foot();
