<?php
require_once __DIR__.'/core.php';require_once __DIR__.'/layout.php';
function admin_user(){$u=need();if($u['role']!=='admin'){http_response_code(403);exit('Accès réservé');}return $u;}
function post_ok(){return $_SERVER['REQUEST_METHOD']=='POST'&&($_POST['csrf']??'')===csrf();}
function admin_open($title,$u,$msg=''){
 head($title,$u);$cur=basename($_SERVER['SCRIPT_NAME']);
 $tabs=['admin.php'=>"Vue d'ensemble",'admin_custody.php'=>'Blockchain / Custody','admin_users.php'=>'Utilisateurs','admin_withdrawals.php'=>'Retraits','admin_orders.php'=>'Ordres et transactions','admin_ledger.php'=>'Grand livre','admin_audit.php'=>"Journal d'audit"];
 echo '<h1>Administration</h1><nav class="subnav">';foreach($tabs as $f=>$t)echo '<a href="'.$f.'" class="'.($cur==$f?'on':'').'">'.h($t).'</a>';echo '</nav>';
 if($msg)echo '<p class="panel">'.h($msg).'</p>';
}
function paginate($from,$pa,$per=25){$total=(int)q('SELECT COUNT(*) c '.$from,$pa)->fetch()['c'];$pages=max(1,(int)ceil($total/$per));$p=min(max(1,(int)($_GET['p']??1)),$pages);return [$p,$pages,$total,($p-1)*$per,$per];}
function pager($p,$pages,$total){
 $lk=function($n,$t){$g=$_GET;$g['p']=$n;return '<a href="?'.h(http_build_query($g)).'">'.$t.'</a>';};
 $o='<div class="pager"><span class="muted">'.number_format($total,0,',',' ').' résultat(s) · page '.$p.' sur '.$pages.'</span><span class="pg">';
 if($p>1)$o.=$lk($p-1,'‹ Précédent');
 $sh=array_unique(array_filter([1,$p-2,$p-1,$p,$p+1,$p+2,$pages],fn($x)=>$x>=1&&$x<=$pages));sort($sh);$last=0;
 foreach($sh as $x){if($last&&$x>$last+1)$o.='<i>…</i>';$o.=$x==$p?'<b class="on">'.$x.'</b>':$lk($x,$x);$last=$x;}
 if($p<$pages)$o.=$lk($p+1,'Suivant ›');
 return $o.'</span></div>';
}
