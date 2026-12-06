<?php require 'inc/admin.php';$u=admin_user();$msg='';
if(post_ok()){try{
 $do=$_POST['do']??'';
 if($do=='wd'){
  submit_cmd($u['id'],'wd_decide',['id'=>(int)$_POST['id'],'ok'=>($_POST['res']??'')==='ok','manual_txid'=>trim($_POST['manual_txid']??''),'totp'=>trim($_POST['totp']??'')]);
  $msg='Retrait traité.';
 }elseif($do=='retry'){
  submit_cmd($u['id'],'wd_chain_retry',['bw_id'=>(int)$_POST['bw_id']]);
  $msg='Retrait remis en file pour le Signer.';
 }elseif($do=='refund'){
  submit_cmd($u['id'],'wd_chain_refund',['bw_id'=>(int)$_POST['bw_id'],'reason'=>trim($_POST['reason']??'')]);
  $msg='Fonds restitués à l’utilisateur.';
 }
}catch(Throwable $e){$msg='Erreur : '.$e->getMessage();}}
$st=$_GET['st']??'pending';$sn=trim($_GET['s']??'');$w=['t.type="withdraw"'];$pa=[];
if(in_array($st,['pending','approved','broadcasting','sent','completed','rejected','failed']))$w[]='t.status="'.$st.'"';
if($sn!==''){$w[]='u.username LIKE ?';$pa[]="%$sn%";}
$from='FROM transactions t JOIN users u ON u.id=t.user_id LEFT JOIN blockchain_withdrawals bw ON bw.tx_row_id=t.id LEFT JOIN networks n ON n.code=t.network WHERE '.implode(' AND ',$w);
[$p,$pages,$total,$off,$per]=paginate($from,$pa,25);
$rows=q("SELECT t.*,u.username,bw.id bw_id,bw.status bw_status,bw.amount_net,bw.network_fee bw_nfee,bw.platform_fee bw_pfee,bw.txid bw_txid,bw.error_msg bw_err,n.family,n.explorer_testnet,n.explorer_mainnet $from ORDER BY t.id DESC LIMIT $per OFFSET $off",$pa)->fetchAll();
$bd=['completed'=>['Terminé','g'],'pending'=>['En attente','y'],'approved'=>['File Signer','y'],'broadcasting'=>['Envoi...','y'],'sent'=>['Diffusé','y'],'rejected'=>['Rejeté','r'],'failed'=>['Échec','r']];
admin_open('Retraits',$u,$msg);?>
<?php if(!TEST_MODE&&REQUIRE_2FA_WITHDRAW&&empty($u['totp_enabled'])):?>
<p class="panel err">Activez votre 2FA dans <a href="security.php">Sécurité</a> pour approuver des retraits réels.</p>
<?php endif?>
<form method="get" class="panel fbar">
 <label>Statut<select name="st"><?php foreach(['pending'=>'En attente admin','approved'=>'File Signer','sent'=>'Diffusés','completed'=>'Terminés','failed'=>'En échec','rejected'=>'Rejetés','all'=>'Tous'] as $k=>$v):?><option value="<?=$k?>" <?=$st==$k?'selected':''?>><?=$v?></option><?php endforeach?></select></label>
 <label>Utilisateur<input name="s" value="<?=h($sn)?>"></label>
 <button class="btn">Filtrer</button>
</form>
<div class="panel scroll"><table class="mk"><thead><tr><th>#</th><th>Date</th><th>Utilisateur</th><th>Actif / Réseau</th><th class="r">Brut / Net</th><th class="r">Frais</th><th>Adresse / TxID</th><th>Statut</th><th>Action</th></tr></thead><tbody>
<?php foreach($rows as $t):
 $b=$bd[$t['status']]??[$t['status'],'y'];
 $txid=$t['bw_txid']?:$t['txid'];
 $exp=$txid&&$t['network']?chain_tx_url($t,$txid):'';
 $netAmt=$t['amount_net']?:bcsub((string)$t['amount'],(string)$t['fee'],8);
 $errTxt=$t['bw_err']?:$t['error_msg'];
?>
<tr>
 <td><?=$t['id']?></td>
 <td class="muted"><?=h(substr($t['created_at'],0,16))?></td>
 <td><?=h($t['username'])?></td>
 <td><b><?=$t['asset']?></b> <span class="muted"><?=h($t['network']?:'SIM')?></span></td>
 <td class="r"><?=n($t['amount'])?><br><small>net <?=n($netAmt)?></small></td>
 <td class="r"><?=n($t['fee'])?><?php if($t['bw_id']):?><br><small>gas <?=n($t['bw_nfee']??0)?> + plat <?=n($t['bw_pfee']??0)?></small><?php endif?></td>
 <td class="muted" style="font-size:11px"><?=h($t['address'])?><?php if($exp):?><br><a href="<?=h($exp)?>" target="_blank" rel="noopener">Tx: <?=h(substr($txid,0,18))?>…</a><?php endif?><?php if($errTxt):?><br><span class="dn"><?=h($errTxt)?></span><?php endif?></td>
 <td><span class="bd <?=$b[1]?>"><?=$b[0]?></span></td>
 <td>
  <?php if($t['status']=='pending'):?>
   <form method="post" style="display:flex;flex-direction:column;gap:5px;min-width:190px">
    <input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="do" value="wd"><input type="hidden" name="id" value="<?=$t['id']?>">
    <?php if(!TEST_MODE):?><input name="totp" placeholder="Code 2FA (6 chiffres)" inputmode="numeric" maxlength="6" style="padding:5px;margin:0;font-size:12px">
    <input name="manual_txid" placeholder="TxID Cold Wallet (optionnel)" style="padding:5px;margin:0;font-size:11px"><?php endif?>
    <div style="display:flex;gap:6px"><button class="btn sm" name="res" value="ok">Approuver</button><button class="btn ghost sm" name="res" value="no">Rejeter</button></div>
   </form>
  <?php elseif($t['bw_id']&&$t['bw_status']=='failed'):?>
   <form method="post" style="display:flex;gap:6px">
    <input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="bw_id" value="<?=$t['bw_id']?>">
    <?php if(!$txid):?><button class="btn sm" name="do" value="retry">Réessayer</button><?php endif?>
    <button class="btn ghost sm" name="do" value="refund" onclick="return confirm('Restituer les fonds à l’utilisateur ? Vérifiez que la transaction n’a PAS été confirmée on-chain.')">Rembourser</button>
   </form>
  <?php endif?>
 </td>
</tr>
<?php endforeach;if(!$rows):?><tr><td colspan="9" class="muted">Aucun retrait.</td></tr><?php endif?></tbody></table><?=pager($p,$pages,$total)?></div>
<?php foot();
