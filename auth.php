<?php require 'inc/core.php';require 'inc/layout.php';$err='';$mode=$_GET['m']??'login';$need2fa=false;
if($_SERVER['REQUEST_METHOD']=='POST'){try{
 if(($_POST['csrf']??'')!==csrf())throw new Exception('Session expirée, rechargez la page');
 if($_POST['mode']=='register'){
  $un=trim($_POST['username']);$em=trim($_POST['email']);$pw=$_POST['password'];
  if(!preg_match('/^[A-Za-z0-9_]{3,20}$/',$un))throw new Exception("Nom d'utilisateur : 3 à 20 lettres, chiffres ou _");
  if(!filter_var($em,FILTER_VALIDATE_EMAIL))throw new Exception('Adresse email invalide');
  if(strlen($pw)<8)throw new Exception('Mot de passe : 8 caractères minimum');
  if(q('SELECT 1 FROM users WHERE username=? OR email=?',[$un,$em])->fetch())throw new Exception('Nom ou email déjà utilisé');
  $first=!q('SELECT 1 FROM users WHERE role="admin"')->fetch();
  q('INSERT INTO users(username,email,pass,role) VALUES(?,?,?,?)',[$un,$em,password_hash($pw,PASSWORD_DEFAULT),$first?'admin':'user']);
  $id=db()->lastInsertId();
  if(TEST_MODE&&bccomp(DEMO_BONUS,'0',8)>0)submit_cmd($id,'bonus',[]);
  session_regenerate_id(true);
  $_SESSION['uid']=$id;audit($id,'register');
  header('Location: trade.php');exit;
 }elseif($_POST['mode']=='totp'){
  $pid=(int)($_SESSION['pending_uid']??0);
  if(!$pid||time()-($_SESSION['pending_ts']??0)>300){unset($_SESSION['pending_uid'],$_SESSION['pending_ts']);throw new Exception('Session 2FA expirée, reconnectez-vous.');}
  $r=q('SELECT id,totp_secret,totp_enabled FROM users WHERE id=?',[$pid])->fetch();
  if(!$r||!totp_verify($r['totp_secret'],$_POST['totp']??'')){$need2fa=true;throw new Exception('Code 2FA invalide');}
  unset($_SESSION['pending_uid'],$_SESSION['pending_ts']);
  session_regenerate_id(true);
  $_SESSION['uid']=$r['id'];audit($r['id'],'login_2fa');
  header('Location: trade.php');exit;
 }else{
  $ipa=$_SERVER['REMOTE_ADDR']??'';
  if(q('SELECT COUNT(*) c FROM login_attempts WHERE ip=? AND created_at>NOW()-INTERVAL 15 MINUTE',[$ipa])->fetch()['c']>=8)throw new Exception('Trop de tentatives. Réessayez dans 15 minutes.');
  $r=q('SELECT * FROM users WHERE (email=? OR username=?) AND role<>"bot"',[$_POST['login'],$_POST['login']])->fetch();
  if(!$r||!password_verify($_POST['password'],$r['pass'])){q('INSERT INTO login_attempts(ip) VALUES(?)',[$ipa]);throw new Exception('Identifiants incorrects');}
  if((int)($r['totp_enabled']??0)===1){
   $_SESSION['pending_uid']=$r['id'];$_SESSION['pending_ts']=time();$need2fa=true;
  }else{
   session_regenerate_id(true);
   $_SESSION['uid']=$r['id'];audit($r['id'],'login');
   header('Location: trade.php');exit;
  }
 }
}catch(Throwable $e){$err=$e->getMessage();$mode=$_POST['mode']??'login';}}
if(!$need2fa&&!empty($_SESSION['pending_uid'])&&time()-($_SESSION['pending_ts']??0)<=300&&$mode==='totp')$need2fa=true;
head($need2fa?'Vérification 2FA':($mode=='register'?'Créer un compte':'Connexion'),me());$reg=$mode=='register';?>
<section class="auth panel">
<?php if($need2fa):?>
 <h1>Vérification 2FA</h1>
 <p class="muted">Entrez le code à 6 chiffres généré par votre application d'authentification.</p>
 <?php if($err):?><p class="err"><?=h($err)?></p><?php endif?>
 <form method="post"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="mode" value="totp">
 <label>Code 2FA (6 chiffres)<input name="totp" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" autofocus required></label>
 <button class="btn big">Valider</button></form>
 <p class="muted"><a href="auth.php">Retour à la connexion</a></p>
<?php else:?>
 <h1><?=$reg?'Créer un compte':'Se connecter'?></h1>
 <?php if($reg&&TEST_MODE&&bccomp(DEMO_BONUS,'0',8)>0):?><p class="muted">Votre compte reçoit <?=DEMO_BONUS?> USDT de test pour essayer la plateforme.</p><?php elseif($reg):?><p class="muted">Mode Self-Custody (<?=h(strtoupper(NETWORK_MODE))?>) : activez la 2FA après inscription pour sécuriser vos retraits.</p><?php endif?>
 <?php if($err):?><p class="err"><?=h($err)?></p><?php endif?>
 <form method="post"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="mode" value="<?=$reg?'register':'login'?>">
 <?php if($reg):?><label>Nom d'utilisateur<input name="username" required></label><label>Email<input type="email" name="email" required></label>
 <?php else:?><label>Email ou nom d'utilisateur<input name="login" required></label><?php endif?>
 <label>Mot de passe<input type="password" name="password" required></label>
 <button class="btn big"><?=$reg?'Créer mon compte':'Se connecter'?></button></form>
 <p class="muted"><?=$reg?'Déjà inscrit ? <a href="auth.php">Connexion</a>':'Pas de compte ? <a href="auth.php?m=register">Créer un compte</a>'?></p>
<?php endif?>
</section>
<?php foot();
