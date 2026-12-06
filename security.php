<?php
require 'inc/core.php';require 'inc/layout.php';
$u=need();$msg='';$err='';
$row=q('SELECT pass,totp_secret,totp_enabled FROM users WHERE id=?',[$u['id']])->fetch();
$enabled=(int)($row['totp_enabled']??0)===1;

if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(($_POST['csrf']??'')!==csrf())throw new Exception('Session expirée, rechargez la page');
  $act=$_POST['do']??'';
  if($act==='enable'){
   $sec=$_SESSION['totp_setup_secret']??'';
   if(!$sec)throw new Exception('Clé 2FA expirée, rechargez la page');
   if(!password_verify($_POST['password']??'',$row['pass']))throw new Exception('Mot de passe actuel incorrect');
   if(!totp_verify($sec,$_POST['code']??''))throw new Exception('Code à 6 chiffres invalide');
   q('UPDATE users SET totp_secret=?,totp_enabled=1 WHERE id=?',[$sec,$u['id']]);
   unset($_SESSION['totp_setup_secret']);
   audit($u['id'],'totp_enabled');
   $enabled=true;$msg='Double authentification (2FA) activée avec succès.';
  }elseif($act==='disable'){
   if(!$enabled)throw new Exception('La 2FA n’est pas activée');
   if(!password_verify($_POST['password']??'',$row['pass']))throw new Exception('Mot de passe actuel incorrect');
   if(!totp_verify($row['totp_secret'],$_POST['code']??''))throw new Exception('Code 2FA invalide');
   q('UPDATE users SET totp_secret=NULL,totp_enabled=0 WHERE id=?',[$u['id']]);
   audit($u['id'],'totp_disabled');
   $enabled=false;$msg='Double authentification (2FA) désactivée.';
  }
 }catch(Throwable $e){$err=$e->getMessage();}
}

$setupSecret='';$uri='';
if(!$enabled){
 $setupSecret=$_SESSION['totp_setup_secret']??=totp_generate_secret();
 $uri=totp_uri($setupSecret,$u['email'],'Cotonex');
}
head('Sécurité & 2FA',$u);?>
<h1>Sécurité du compte</h1>
<?php if($msg):?><p class="panel up"><?=h($msg)?></p><?php endif?>
<?php if($err):?><p class="panel err"><?=h($err)?></p><?php endif?>

<div class="wal">
 <div class="panel">
  <h3>Double authentification (2FA / TOTP)</h3>
  <p class="muted">Statut : <b class="<?=$enabled?'up':'dn'?>"><?=$enabled?'ACTIVÉE':'DÉSACTIVÉE'?></b></p>
  <p class="muted">Protège la connexion, les retraits de cryptomonnaies et les actions d'administration via Google Authenticator, Authy ou 1Password.</p>
  <?php if(!$enabled):?>
   <ol class="muted" style="padding-left:18px;line-height:1.7">
    <li>Scannez le QR code ci-contre (généré localement dans votre navigateur) ou saisissez la clé secrète manuellement.</li>
    <li>Notez votre clé secrète sur papier en lieu sûr.</li>
    <li>Entrez votre mot de passe et le code à 6 chiffres pour confirmer l'activation.</li>
   </ol>
   <label>Clé secrète (Base32)
    <div class="in"><input readonly id="sk" value="<?=h($setupSecret)?>"><button class="x" type="button" id="cp">Copier</button></div>
   </label>
   <form method="post" style="margin-top:12px">
    <input type="hidden" name="csrf" value="<?=csrf()?>">
    <input type="hidden" name="do" value="enable">
    <label>Mot de passe actuel<input type="password" name="password" required></label>
    <label>Code à 6 chiffres<input name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="123456" required></label>
    <button class="btn big">Activer la 2FA</button>
   </form>
  <?php else:?>
   <p class="muted">Votre compte est protégé par 2FA. Pour la désactiver, confirmez votre mot de passe et un code valide.</p>
   <form method="post">
    <input type="hidden" name="csrf" value="<?=csrf()?>">
    <input type="hidden" name="do" value="disable">
    <label>Mot de passe actuel<input type="password" name="password" required></label>
    <label>Code 2FA actuel<input name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="123456" required></label>
    <button class="btn ghost big">Désactiver la 2FA</button>
   </form>
  <?php endif?>
 </div>

 <div class="panel" style="display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center">
  <?php if(!$enabled):?>
   <h3>QR Code (local)</h3>
   <div id="qr" style="background:#fff;padding:12px;border-radius:8px;margin:10px 0"></div>
   <p class="muted" style="font-size:11px;word-break:break-all;max-width:320px"><?=h($uri)?></p>
  <?php else:?>
   <h3>Protection active</h3>
   <p class="up" style="font-size:18px;font-weight:700">2FA activée</p>
   <p class="muted">Chaque connexion et chaque demande de retrait exige désormais un code temporaire de 30 secondes.</p>
  <?php endif?>
 </div>
</div>

<?php if(!$enabled):?>
<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js"></script>
<script>
const uri=<?=json_encode($uri)?>;
if(window.qrcode){const q=qrcode(0,'M');q.addData(uri);q.make();document.getElementById('qr').innerHTML=q.createSvgTag({cellSize:4,margin:2});}
document.getElementById('cp').onclick=()=>{navigator.clipboard&&navigator.clipboard.writeText(document.getElementById('sk').value);const t=document.getElementById('toast');t.textContent='Clé copiée';t.className='show ok';setTimeout(()=>t.className='',2500)};
</script>
<?php endif?>
<?php foot();
