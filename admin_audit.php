<?php require 'inc/admin.php';$u=admin_user();
$ac=$_GET['a']??'';$sn=trim($_GET['u']??'');$w=['1'];$pa=[];$acts=array_column(q('SELECT DISTINCT action FROM audit ORDER BY action')->fetchAll(),'action');
if($ac!==''&&in_array($ac,$acts)){$w[]='a.action=?';$pa[]=$ac;}if($sn!==''){$w[]='u.username LIKE ?';$pa[]="%$sn%";}
$from='FROM audit a LEFT JOIN users u ON u.id=a.user_id WHERE '.implode(' AND ',$w);[$p,$pages,$total,$off,$per]=paginate($from,$pa,50);
$rows=q("SELECT a.*,u.username $from ORDER BY a.id DESC LIMIT $per OFFSET $off",$pa)->fetchAll();admin_open("Journal d'audit",$u);?>
<form method="get" class="panel fbar"><label>Action<select name="a"><option value="">Toutes</option><?php foreach($acts as $x):?><option <?=$ac==$x?'selected':''?>><?=h($x)?></option><?php endforeach?></select></label><label>Utilisateur<input name="u" value="<?=h($sn)?>"></label><button class="btn">Filtrer</button></form>
<div class="panel scroll"><table class="mk"><thead><tr><th>Date</th><th>Utilisateur</th><th>Action</th><th>Détail</th><th>IP</th></tr></thead><tbody><?php foreach($rows as $x):?><tr><td class="muted"><?=h($x['created_at'])?></td><td><?=h($x['username'])?></td><td><?=h($x['action'])?></td><td class="muted"><?=h($x['detail'])?></td><td class="muted"><?=h($x['ip'])?></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="5" class="muted">Aucune entrée.</td></tr><?php endif?></tbody></table><?=pager($p,$pages,$total)?></div>
<?php foot();
