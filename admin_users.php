<?php require 'inc/admin.php';$u=admin_user();$msg='';
if(post_ok()&&($_POST['do']??'')=='credit'){try{submit_cmd($u['id'],'admin_credit',['uid'=>(int)$_POST['uid'],'asset'=>$_POST['asset'],'amount'=>str_replace(',','.',$_POST['amount'])]);$msg='Compte crédité.';}catch(Throwable $e){$msg='Erreur : '.$e->getMessage();}}
$s=trim($_GET['s']??'');$r=$_GET['r']??'user';$w=['1'];$pa=[];
if($s!==''){$w[]='(u.username LIKE ? OR u.email LIKE ?)';$pa[]="%$s%";$pa[]="%$s%";}
if(in_array($r,['user','admin','bot']))$w[]='u.role="'.$r.'"';
$from='FROM users u WHERE '.implode(' AND ',$w);[$p,$pages,$total,$off,$per]=paginate($from,$pa,25);
$rows=q("SELECT u.id,u.username,u.email,u.role,u.created_at,COALESCE((SELECT available+locked FROM balances WHERE user_id=u.id AND asset='USDT'),0) usdt $from ORDER BY u.id DESC LIMIT $per OFFSET $off",$pa)->fetchAll();
$as=q('SELECT symbol FROM assets')->fetchAll();admin_open('Utilisateurs',$u,$msg);?>
<div class="wal"><form method="get" class="panel fbar"><label>Recherche<input name="s" value="<?=h($s)?>" placeholder="nom ou email"></label><label>Rôle<select name="r"><?php foreach(['user'=>'Clients','admin'=>'Admins','bot'=>'Bots / système','all'=>'Tous'] as $k=>$v):?><option value="<?=$k?>" <?=$r==$k?'selected':''?>><?=$v?></option><?php endforeach?></select></label><button class="btn">Filtrer</button></form>
<form method="post" class="panel fbar"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="credit"><label>ID<input name="uid" required style="min-width:70px;width:80px"></label><label>Actif<select name="asset"><?php foreach($as as $a):?><option><?=$a['symbol']?></option><?php endforeach?></select></label><label>Montant<input name="amount" required></label><button class="btn">Créditer</button></form></div>
<div class="panel scroll"><table class="mk"><thead><tr><th>ID</th><th>Nom</th><th>Email</th><th>Rôle</th><th class="r">USDT</th><th>Inscrit le</th></tr></thead><tbody><?php foreach($rows as $x):?><tr><td><?=$x['id']?></td><td><?=h($x['username'])?></td><td class="muted"><?=h($x['email'])?></td><td><?=$x['role']?></td><td class="r"><?=n($x['usdt'],2)?></td><td class="muted"><?=h($x['created_at'])?></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="6" class="muted">Aucun résultat.</td></tr><?php endif?></tbody></table><?=pager($p,$pages,$total)?></div>
<?php foot();
