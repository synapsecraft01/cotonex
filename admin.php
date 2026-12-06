<?php require 'inc/admin.php';$u=admin_user();$msg='';
if(post_ok()){try{$d=$_POST['do']??'';
 if($d=='seed'){submit_cmd($u['id'],'seed',[],40);$msg='Carnets synchronisés sur les prix réels.';}
 if($d=='bot'){$on=($_POST['val']??'')==='1';submit_cmd($u['id'],'bot',['on'=>$on],40);$msg=$on?'Bot activé : carnets recentrés sur les prix Binance.':'Bot désactivé : ses ordres sont retirés, seuls ceux des utilisateurs restent.';}
 if($d=='band'){$b=dec(str_replace(',','.',$_POST['band']??''),'Écart');set_setting('price_band',$b);audit($u['id'],'price_band',$b);$msg='Garde-fou enregistré.';}
 if($d=='verify'){$r=ledger_verify();$msg=$r[0]?'Grand livre intact : '.$r[1].' écritures vérifiées, chaîne de hachage continue.':'ALERTE : '.$r[1];}
 if($d=='opening'){ledger_opening();$msg='Grand livre initialisé à partir des soldes existants.';}
}catch(Throwable $e){$msg='Erreur : '.$e->getMessage();}}
admin_open("Vue d'ensemble",$u,$msg);
$botOn=bot_enabled();$band=setting('price_band','10');
$st=q('SELECT (SELECT COUNT(*) FROM users WHERE role="user") u,(SELECT COUNT(*) FROM orders) o,(SELECT COUNT(*) FROM trades) t,(SELECT COALESCE(SUM(qty*price),0) FROM trades) v')->fetch();
try{$eo=engine_online();$wo=watcher_online();$so=signer_online();$swo=sweeper_online();
 $qd=(int)q('SELECT COUNT(*) c FROM commands WHERE status IN ("new","run")')->fetch()['c'];
 $lat=q('SELECT AVG(TIMESTAMPDIFF(MICROSECOND,created_at,done_at))/1000 a FROM (SELECT created_at,done_at FROM commands WHERE status="done" ORDER BY id DESC LIMIT 100) x')->fetch()['a'];
 $cn=(int)q('SELECT COUNT(*) c FROM commands WHERE created_at>=CURDATE()')->fetch()['c'];$jn=(int)q('SELECT COUNT(*) c FROM journal')->fetch()['c'];
 $hd=q('SELECT last_hash FROM ledger_head WHERE id=1')->fetch()['last_hash'];$rc=ledger_reconcile();$df=$rc[0];$unb=$rc[1];$nb=(int)q('SELECT COUNT(*) c FROM balances')->fetch()['c'];
}catch(Throwable $e){$upg=1;}
$CU='JOIN users u ON u.id=f.user_id AND u.role<>"bot"';
$rv=q("SELECT f.asset,SUM(f.amount) amt,SUM(f.usdt_value) usdt,COUNT(*) n FROM fees f $CU GROUP BY f.asset ORDER BY usdt DESC")->fetchAll();$tf=array_sum(array_column($rv,'usdt'));
$td=q("SELECT COALESCE(SUM(f.usdt_value),0) v FROM fees f $CU WHERE f.created_at>=CURDATE()")->fetch()['v'];
$lp=['USDT'=>1];foreach(q('SELECT base,last_price FROM pairs')->fetchAll() as $r)$lp[$r['base']]=$r['last_price'];
$wf=0;foreach(q('SELECT t.asset,SUM(COALESCE(bw.platform_fee,t.fee)) s FROM transactions t LEFT JOIN blockchain_withdrawals bw ON bw.tx_row_id=t.id WHERE t.type="withdraw" AND t.status="completed" GROUP BY t.asset')->fetchAll() as $r)$wf+=$r['s']*($lp[$r['asset']]??0);
$cf=(float)(q('SELECT COALESCE(SUM(fee_usdt),0) s FROM conversions WHERE mode<>"testnet_sim"')->fetch()['s']??0);
$days=q("SELECT DATE(f.created_at) d,SUM(f.usdt_value) v FROM fees f $CU WHERE f.created_at>=NOW()-INTERVAL 14 DAY GROUP BY d ORDER BY d")->fetchAll();$mxd=max(array_merge([0.0001],array_map(fn($r)=>(float)$r['v'],$days)));
$li=q('SELECT b.asset,SUM(b.available) av,SUM(b.locked) lk FROM balances b JOIN users u ON u.id=b.user_id AND u.role<>"bot" GROUP BY b.asset HAVING SUM(b.available+b.locked)>0 ORDER BY b.asset')->fetchAll();?>
<div class="stats"><div class="panel"><small>Utilisateurs</small><b><?=$st['u']?></b></div><div class="panel"><small>Ordres</small><b><?=number_format($st['o'],0,',',' ')?></b></div><div class="panel"><small>Transactions</small><b><?=number_format($st['t'],0,',',' ')?></b></div><div class="panel"><small>Volume (USDT)</small><b><?=n($st['v'],0)?></b></div></div>
<h2>Services temps réel (<?=TEST_MODE?'SIMULATION':'SELF-CUSTODY '.strtoupper(NETWORK_MODE)?>)</h2>
<?php if(!empty($upg)):?><p class="panel err">Tables absentes : exécutez <b>upgrade.php</b>.</p><?php else:?>
<div class="stats">
 <div class="panel"><small>Moteur d'ordres (engine.php)</small><b class="<?=$eo?'up':'dn'?>"><?=$eo?'EN LIGNE':'HORS LIGNE'?></b></div>
 <div class="panel"><small>Watcher dépôts (XPUB)</small><b class="<?=$wo?'up':'dn'?>"><?=$wo?'EN LIGNE':'HORS LIGNE'?></b></div>
 <div class="panel"><small>Signer retraits (Hot Wallet)</small><b class="<?=$so?'up':'dn'?>"><?=$so?'EN LIGNE':'HORS LIGNE'?></b></div>
 <div class="panel"><small>Sweeper consolidation</small><b class="<?=$swo?'up':'dn'?>"><?=$swo?'EN LIGNE':'HORS LIGNE'?></b></div>
</div>
<div class="stats"><div class="panel"><small>File d'attente commandes</small><b><?=$qd?></b></div><div class="panel"><small>Latence moyenne</small><b><?=$lat===null?'–':n($lat,1).' ms'?></b></div><div class="panel"><small>Commandes aujourd'hui</small><b><?=$cn?></b></div><div class="panel"><small>Mode Custody</small><b><?=TEST_MODE?'TEST':strtoupper(NETWORK_MODE)?></b></div></div>
<?php if(!$eo||(!$wo&&!TEST_MODE)):?><p class="muted">Lancez <b>start_engine.bat</b> et <b>start_wallet.bat</b> pour le fonctionnement complet en temps réel.</p><?php endif?>
<h2>Carnet d'ordres</h2><div class="wal"><form method="post" class="panel"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="bot"><input type="hidden" name="val" value="<?=$botOn?'0':'1'?>">
<h3>Bot market maker : <span class="<?=$botOn?'up':'dn'?>"><?=$botOn?'ACTIVÉ':'DÉSACTIVÉ'?></span></h3>
<p class="muted"><?=!TEST_MODE?"Verrouillé en mode réel (TEST_MODE=false) : seuls les vrais fonds utilisateurs circulent dans le carnet pour éviter tout risque de contrepartie fictive.":($botOn?"Le bot place des ordres fictifs autour du prix Binance.":"Le carnet ne contient que les ordres des utilisateurs.")?></p>
<button class="btn big" <?=!TEST_MODE?'disabled':''?>><?=$botOn?'Désactiver le bot':'Activer le bot'?></button></form>
<form method="post" class="panel"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="band"><h3>Garde-fou de prix</h3><p class="muted">Refuse les ordres limite et OCO placés à plus de X % du prix Binance (0 = désactivé).</p>
<label>Écart maximum (%)<input name="band" value="<?=h($band)?>" inputmode="decimal"></label><button class="btn big">Enregistrer</button></form></div>
<h2>Grand livre</h2><div class="stats"><div class="panel"><small>Écritures</small><b><?=number_format($jn,0,',',' ')?></b></div><div class="panel"><small>Rapprochement des soldes</small><b class="<?=$df?'dn':'up'?>"><?=$df?count($df).' écart(s)':'OK'?></b></div><div class="panel"><small>Équilibre par actif</small><b class="<?=$unb?'dn':'up'?>"><?=$unb?'ERREUR':'Somme nulle'?></b></div><div class="panel"><small>Empreinte actuelle</small><b title="<?=h($hd)?>" style="font-size:15px"><?=h(substr($hd,0,16))?>…</b></div></div>
<form method="post" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?=csrf()?>"><button class="btn" name="do" value="verify">Vérifier toute la chaîne</button><?php if(!$jn&&$nb):?><button class="btn ghost" name="do" value="opening">Initialiser depuis les soldes</button><?php endif?><a class="btn ghost" href="admin_ledger.php">Voir les écritures</a><a class="btn ghost" href="admin_custody.php">Console Blockchain</a></form>
<?php endif?>
<h2>Revenus de la plateforme</h2><p class="muted">Frais payés par les clients uniquement (bots exclus).</p>
<div class="stats"><div class="panel"><small>Frais de trading (USDT)</small><b><?=n($tf,2)?></b></div><div class="panel"><small>Frais de retrait (USDT)</small><b><?=n($wf,2)?></b></div><div class="panel"><small>Frais conversions (USDT)</small><b><?=n($cf,2)?></b></div><div class="panel"><small>Profit total (USDT)</small><b class="up"><?=n($tf+$wf+$cf,2)?></b></div></div>
<div class="wal"><div class="panel scroll"><h3>Frais de trading par actif</h3><table class="mk"><thead><tr><th>Actif</th><th class="r">Montant perçu</th><th class="r">Valeur (USDT)</th><th class="r">Transactions</th></tr></thead><tbody><?php foreach($rv as $r):?><tr><td><b><?=h($r['asset'])?></b></td><td class="r"><?=n($r['amt'])?></td><td class="r"><?=n($r['usdt'],2)?></td><td class="r"><?=$r['n']?></td></tr><?php endforeach;if(!$rv):?><tr><td colspan="4" class="muted">Aucun frais encore.</td></tr><?php endif?></tbody></table></div>
<div class="panel"><h3>Frais perçus, 14 derniers jours (USDT)</h3><?php foreach($days as $d):?><div class="dr"><span class="muted"><?=h($d['d'])?></span><div><div class="bar2" style="width:<?=max(2,$d['v']/$mxd*100)?>%"></div></div><b><?=n($d['v'],2)?></b></div><?php endforeach;if(!$days):?><p class="muted">Pas encore de données.</p><?php endif?></div></div>
<div class="wal"><div class="panel scroll"><h3>Fonds des clients (passif de la plateforme)</h3><table class="mk"><thead><tr><th>Actif</th><th class="r">Disponible</th><th class="r">En ordres</th></tr></thead><tbody><?php foreach($li as $r):?><tr><td><b><?=h($r['asset'])?></b></td><td class="r"><?=n($r['av'])?></td><td class="r"><?=n($r['lk'])?></td></tr><?php endforeach;if(!$li):?><tr><td colspan="3" class="muted">Aucun fonds client.</td></tr><?php endif?></tbody></table></div>
<form method="post" class="panel"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="seed"><h3>Resynchroniser les carnets</h3><p class="muted">Disponible uniquement en mode test avec bot activé.</p><button class="btn big" <?=!$botOn?'disabled':''?>>Synchroniser maintenant</button></form></div>
<?php foot();
