<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/totp.php';
if(!function_exists('bcadd'))die('Extension PHP « bcmath » requise : XAMPP > Config > PHP (php.ini), activez extension=bcmath, puis redémarrez Apache.');
if(PHP_SAPI!=='cli'){
 $https=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||(($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https');
 session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax','secure'=>$https]);
 session_start();
 header('X-Frame-Options: SAMEORIGIN');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: same-origin');
}
function db($reset=false){static $p;if($reset)$p=null;if(!$p)$p=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);return $p;}
function q($s,$a=[]){$r=db()->prepare($s);$r->execute($a);return $r;}
function audit($uid,$a,$d=''){q('INSERT INTO audit(user_id,action,detail,ip) VALUES(?,?,?,?)',[$uid,$a,substr($d,0,250),$_SERVER['REMOTE_ADDR']??'']);}
function me(){return isset($_SESSION['uid'])?q('SELECT id,username,email,role,totp_enabled FROM users WHERE id=?',[$_SESSION['uid']])->fetch():null;}
function need(){$u=me();if(!$u){header('Location: auth.php');exit;}return $u;}
function csrf(){return $_SESSION['csrf']??=bin2hex(random_bytes(16));}
function h($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function n($x,$d=8){return rtrim(rtrim(number_format((float)$x,$d,'.',''),'0'),'.')?:'0';}
function dec($v,$w='Valeur'){$v=trim((string)$v);if(!preg_match('/^\d{1,18}(\.\d{1,18})?$/',$v))throw new Exception($w.' invalide');return $v;}
function decs($v){$p=strpos($v,'.');return $p===false?0:strlen(rtrim(substr($v,$p+1),'0'));}
const CAST='CAST(? AS DECIMAL(36,8))';
function setting($k,$d=''){$r=q('SELECT v FROM settings WHERE k=?',[$k])->fetch();return $r?$r['v']:$d;}
function set_setting($k,$v){q('INSERT INTO settings(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)',[$k,(string)$v]);}
function bot_enabled(){return TEST_MODE&&setting('bot_enabled','0')==='1';}
function auto_withdraw_enabled(){return !TEST_MODE&&setting('auto_withdraw_enabled','1')==='1';}
function is_mainnet(){return NETWORK_MODE==='mainnet';}
function chain_explorer($net){return is_mainnet()?($net['explorer_mainnet']??''):($net['explorer_testnet']??'');}
function chain_tx_url($net,$txid){
 $base=chain_explorer($net);if(!$base||!$txid)return '';
 $url=$base.$txid;
 if(($net['family']??'')==='sol'&&!is_mainnet())$url.='?cluster=devnet';
 return $url;
}
function chain_addr_url($net,$addr){
 $base=chain_explorer($net);if(!$base||!$addr)return '';
 $fam=$net['family']??'evm';
 if($fam==='tron')return preg_replace('#/transaction/?$#','/address/',$base).$addr;
 if($fam==='sol')return preg_replace('#/tx/?$#','/address/',$base).$addr.(is_mainnet()?'':'?cluster=devnet');
 return preg_replace('#/tx/?$#','/address/',$base).$addr;
}
function watcher_online(){return time()-(int)setting('watcher_hb','0')<30;}
function signer_online(){return time()-(int)setting('signer_hb','0')<30;}
function sweeper_online(){return time()-(int)setting('sweeper_hb','0')<180;}

/* ================= GRAND LIVRE : écritures en partie double, append-only, chaînées par hachage =================
   Comptes : U<id>:A (disponible) · U<id>:L (bloqué) · SIM (fonds simulés) · EXT (blockchain réelle).
   Règle : chaque écriture (journal) doit sommer à zéro pour chaque actif, sinon elle est refusée. */
$GLOBALS['JB']=[];
function bal($uid,$asset,$dA,$dL='0'){
 $dA=bcadd((string)$dA,'0',8);$dL=bcadd((string)$dL,'0',8);
 q('INSERT INTO balances(user_id,asset,available,locked) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE available=available+VALUES(available),locked=locked+VALUES(locked)',[$uid,$asset,$dA,$dL]);
 if(bccomp($dA,'0',8)!=0)$GLOBALS['JB'][]=['U'.$uid.':A',$asset,$dA];
 if(bccomp($dL,'0',8)!=0)$GLOBALS['JB'][]=['U'.$uid.':L',$asset,$dL];
}
function cp_line($asset,$amt,$acct=null){$GLOBALS['JB'][]=[$acct??(TEST_MODE?'SIM':'EXT'),$asset,bcadd((string)$amt,'0',8)];}
function tx($f){ // transaction SQL + contrôle : aucun mouvement ne doit rester hors journal
 $pdo=db();$pdo->beginTransaction();$GLOBALS['JB']=[];
 try{$r=$f();if($GLOBALS['JB'])throw new LogicException('Mouvements de fonds non journalisés');$pdo->commit();return $r;}
 catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$GLOBALS['JB']=[];throw $e;}
}
function jr_flush($type,$ref=''){
 $L=$GLOBALS['JB'];$GLOBALS['JB']=[];if(!$L)return;$sum=[];
 foreach($L as $l)$sum[$l[1]]=bcadd($sum[$l[1]]??'0',$l[2],8);
 foreach($sum as $a=>$s)if(bccomp($s,'0',8)!=0)throw new Exception("Écriture déséquilibrée ($type $ref) : $a $s");
 $h=q('SELECT last_id,last_hash FROM ledger_head WHERE id=1 FOR UPDATE')->fetch();$jid=$h['last_id']+1;$ts=date('Y-m-d H:i:s');
 $parts=array_map(fn($l)=>$l[0].'|'.$l[1].'|'.$l[2],$L);sort($parts);
 $hash=hash('sha256',$h['last_hash'].'|'.$jid.'|'.$type.'|'.$ref.'|'.$ts.'|'.implode(';',$parts));
 q('INSERT INTO journal(id,type,ref,prev_hash,hash,created_at) VALUES(?,?,?,?,?,?)',[$jid,$type,$ref,$h['last_hash'],$hash,$ts]);
 $v=[];foreach($L as $l){array_push($v,$jid,$l[0],$l[1],$l[2]);}
 q('INSERT INTO ledger(journal_id,account,asset,amount) VALUES '.implode(',',array_fill(0,count($L),'(?,?,?,?)')),$v);
 q('UPDATE ledger_head SET last_id=?,last_hash=? WHERE id=1',[$jid,$hash]);
}
function ledger_verify(){ // recalcule toute la chaîne de hachage
 $prev=str_repeat('0',64);$n=0;
 foreach(q('SELECT id,type,ref,prev_hash,hash,created_at FROM journal ORDER BY id')->fetchAll() as $j){
  if($j['prev_hash']!==$prev)return [false,"chaîne rompue avant l'écriture #".$j['id']];
  $parts=[];foreach(q('SELECT account,asset,amount FROM ledger WHERE journal_id=?',[$j['id']])->fetchAll() as $l)$parts[]=$l['account'].'|'.$l['asset'].'|'.$l['amount'];sort($parts);
  if(hash('sha256',$prev.'|'.$j['id'].'|'.$j['type'].'|'.$j['ref'].'|'.$j['created_at'].'|'.implode(';',$parts))!==$j['hash'])return [false,'écriture #'.$j['id'].' altérée'];
  $prev=$j['hash'];$n++;}
 return [true,$n];
}
function ledger_reconcile(){ // soldes (table balances) contre somme du grand livre ; équilibre par actif
 $L=[];foreach(q('SELECT account,asset,SUM(amount) s FROM ledger GROUP BY account,asset')->fetchAll() as $r)$L[$r['account'].'|'.$r['asset']]=$r['s'];
 $diff=[];$seen=[];
 foreach(q('SELECT user_id,asset,available,locked FROM balances')->fetchAll() as $b){
  foreach([['U'.$b['user_id'].':A',$b['available']],['U'.$b['user_id'].':L',$b['locked']]] as $x){$k=$x[0].'|'.$b['asset'];$seen[$k]=1;$s=$L[$k]??'0';if(bccomp($s,$x[1],8)!=0)$diff[]=[$x[0],$b['asset'],$x[1],$s];}}
 foreach($L as $k=>$s){if(!isset($seen[$k])&&$k[0]==='U'&&bccomp($s,'0',8)!=0){$p=explode('|',$k);$diff[]=[$p[0],$p[1],'0',$s];}}
 $tot=[];foreach($L as $k=>$s){$a=explode('|',$k)[1];$tot[$a]=bcadd($tot[$a]??'0',$s,8);}
 return [$diff,array_filter($tot,fn($v)=>bccomp($v,'0',8)!=0)];
}
function ledger_opening(){ // reprise des soldes existants (migration depuis une version sans grand livre)
 return tx(function(){
  if(q('SELECT COUNT(*) c FROM journal')->fetch()['c']>0)throw new Exception('Le grand livre contient déjà des écritures');
  foreach(q('SELECT user_id,asset,available,locked FROM balances')->fetchAll() as $b){$a=bcadd($b['available'],'0',8);$l=bcadd($b['locked'],'0',8);
   if(bccomp($a,'0',8)!=0)$GLOBALS['JB'][]=['U'.$b['user_id'].':A',$b['asset'],$a];if(bccomp($l,'0',8)!=0)$GLOBALS['JB'][]=['U'.$b['user_id'].':L',$b['asset'],$l];
   $GLOBALS['JB'][]=['SIM',$b['asset'],bcsub('0',bcadd($a,$l,8),8)];}
  jr_flush('opening_balance','migration');return true;});
}

/* ================= SELF-CUSTODY : validation, 2FA, dérivation d'adresses via wallet-service ================= */
function validate_chain_address($family,$addr){
 $addr=trim((string)$addr);
 if($family==='evm'){
  if(!preg_match('/^0x[a-fA-F0-9]{40}$/',$addr))throw new Exception('Adresse EVM invalide (format 0x... attendu)');
  if(strtolower($addr)==='0x0000000000000000000000000000000000000000')throw new Exception('Adresse nulle interdite');
  return $addr;
 }
 if($family==='tron'){
  if(!preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/',$addr))throw new Exception('Adresse TRON invalide (format T... 34 caractères attendu)');
  return $addr;
 }
 if($family==='utxo'){
  if(is_mainnet()){
   if(!preg_match('/^(bc1[ac-hj-np-z02-9]{25,62}|[13][1-9A-HJ-NP-Za-km-z]{25,34})$/',$addr))throw new Exception('Adresse Bitcoin Mainnet invalide (bc1..., 1... ou 3...)');
  }else{
   if(!preg_match('/^(tb1[ac-hj-np-z02-9]{25,62}|[mn2][1-9A-HJ-NP-Za-km-z]{25,34})$/',$addr))throw new Exception('Adresse Bitcoin Testnet invalide (tb1..., m..., n... ou 2...)');
  }
  return $addr;
 }
 if($family==='sol'){
  if(!preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/',$addr))throw new Exception('Adresse Solana invalide (Base58 attendu)');
  return $addr;
 }
 if(strlen($addr)<16)throw new Exception('Adresse de destination invalide');
 return $addr;
}
function validate_txid($family,$txid){
 $txid=trim((string)$txid);
 if($family==='evm'&&!preg_match('/^0x[a-fA-F0-9]{64}$/',$txid))throw new Exception('Hash de transaction EVM invalide (0x + 64 hex)');
 if(($family==='tron'||$family==='utxo')&&!preg_match('/^[a-fA-F0-9]{64}$/',$txid))throw new Exception('Hash de transaction invalide (64 caractères hexadécimaux attendus)');
 if($family==='sol'&&!preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,92}$/',$txid))throw new Exception('Signature de transaction Solana invalide');
 if(strlen($txid)<16)throw new Exception('Hash de transaction invalide');
 return $txid;
}
function verify_user_totp($uid,$code,$required=false){
 $u=q('SELECT totp_secret,totp_enabled FROM users WHERE id=?',[$uid])->fetch();
 if(!$u)throw new Exception('Utilisateur introuvable');
 if((int)$u['totp_enabled']===1){
  if(!totp_verify($u['totp_secret'],$code))throw new Exception('Code 2FA invalide ou expiré');
  return true;
 }
 if($required)throw new Exception('Activez la double authentification (2FA) dans Sécurité avant cette opération.');
 return true;
}
function wallet_api_call($path,$payload,$timeout=5,$baseUrl=null){
 $url=($baseUrl?:WALLET_API_URL).$path;
 $body=json_encode($payload);
 $headers=['Content-Type: application/json','X-Wallet-Secret: '.WALLET_API_SECRET];
 if(function_exists('curl_init')){
  $ch=curl_init($url);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>3]);
  $r=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
  if($r===false)throw new Exception('Service wallet-service injoignable (démarrez start_wallet.bat) : '.$err);
  $j=json_decode($r,true);
  if($code>=400||!is_array($j)||!empty($j['error']))throw new Exception($j['error']??('Erreur wallet-service HTTP '.$code));
  return $j;
 }
 $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",$headers),'content'=>$body,'timeout'=>$timeout,'ignore_errors'=>true]]);
 $r=@file_get_contents($url,false,$ctx);
 if($r===false)throw new Exception('Service wallet-service injoignable (démarrez start_wallet.bat).');
 $j=json_decode($r,true);
 if(!is_array($j)||!empty($j['error']))throw new Exception($j['error']??'Erreur wallet-service');
 return $j;
}
function get_or_create_deposit_address($uid,$network){
 $net=q('SELECT * FROM networks WHERE code=? AND active=1',[$network])->fetch();
 if(!$net)throw new Exception('Réseau non supporté');
 $row=q('SELECT address,derivation_index FROM deposit_addresses WHERE user_id=? AND network=?',[$uid,$network])->fetch();
 if($row)return $row['address'];
 if(TEST_MODE){
  return 'TEST-'.strtoupper(substr(hash('sha256',$uid.$network.SECRET),0,32));
 }
 // Sur EVM, on partage la meme derivation par famille (index = user_id) tout en enregistrant par reseau
 $existingFam=q('SELECT da.address,da.derivation_index FROM deposit_addresses da JOIN networks n ON n.code=da.network WHERE da.user_id=? AND n.family=? LIMIT 1',[$uid,$net['family']])->fetch();
 if($existingFam){
  q('INSERT IGNORE INTO deposit_addresses(user_id,network,derivation_index,address) VALUES(?,?,?,?)',[$uid,$network,$existingFam['derivation_index'],$existingFam['address']]);
  return $existingFam['address'];
 }
 $res=wallet_api_call('/api/derive',['user_id'=>(int)$uid,'network'=>$network,'family'=>$net['family']]);
 $addr=validate_chain_address($net['family'],$res['address']??'');
 $idx=(int)($res['index']??$uid);
 q('INSERT IGNORE INTO deposit_addresses(user_id,network,derivation_index,address) VALUES(?,?,?,?)',[$uid,$network,$idx,$addr]);
 $saved=q('SELECT address FROM deposit_addresses WHERE user_id=? AND network=?',[$uid,$network])->fetch();
 return $saved?$saved['address']:$addr;
}

/* ================= MOTEUR : toutes les écritures passent par une file de commandes ================= */
function engine_online(){return time()-(int)setting('engine_hb','0')<15;}
function admin_only($uid){if((q('SELECT role FROM users WHERE id=?',[$uid])->fetch()['role']??'')!=='admin')throw new Exception('Accès refusé');}
function exec_cmd($uid,$type,$p){
 switch($type){
  case 'place':return ['id'=>place($uid,(int)($p['pair']??0),$p['side']??'',$p['type']??'',$p['price']??'0',$p['qty']??'',$p['tif']??'GTC',$p['stop']??null)];
  case 'oco':return ['id'=>place_oco($uid,(int)($p['pair']??0),$p['side']??'',$p['qty']??'',$p['price']??'',$p['stop']??'',$p['slimit']??'')];
  case 'cancel':cancel_order($uid,(int)($p['id']??0));return ['ok'=>1];
  case 'deposit_test':if(!TEST_MODE)throw new Exception('Dépôts fictifs désactivés en mode réel');op_credit($uid,$p['asset']??'',$p['amount']??'','deposit_test');return ['ok'=>1];
  case 'deposit_chain':op_deposit_chain((int)($p['deposit_id']??0));return ['ok'=>1];
  case 'bonus':if(TEST_MODE&&bccomp(DEMO_BONUS,'0',8)>0)op_credit($uid,'USDT',DEMO_BONUS,'bonus');return ['ok'=>1];
  case 'withdraw':return op_withdraw($uid,$p['asset']??'',$p['amount']??'',$p['address']??'',$p['network']??'',$p['totp']??'');
  case 'wd_decide':admin_only($uid);op_wd_decide($uid,(int)($p['id']??0),!empty($p['ok']),$p['manual_txid']??'',$p['totp']??'');return ['ok'=>1];
  case 'wd_chain_confirm':op_wd_chain_confirm((int)($p['bw_id']??0));return ['ok'=>1];
  case 'wd_chain_refund':admin_only($uid);op_wd_chain_refund($uid,(int)($p['bw_id']??0),$p['reason']??'');return ['ok'=>1];
  case 'wd_chain_retry':admin_only($uid);op_wd_chain_retry($uid,(int)($p['bw_id']??0));return ['ok'=>1];
  case 'admin_credit':admin_only($uid);if(!TEST_MODE)throw new Exception('Crédit manuel fictif interdit en mode réel (TEST_MODE=false)');op_credit((int)($p['uid']??0),$p['asset']??'',$p['amount']??'','admin_credit',$uid);return ['ok'=>1];
  case 'bot':admin_only($uid);if(!TEST_MODE&&!empty($p['on']))throw new Exception('Le bot fictif ne peut pas être activé en mode réel (TEST_MODE=false).');$on=!empty($p['on']);set_setting('bot_enabled',$on?'1':'0');if($on)seed();else bot_clear();audit($uid,'bot_'.($on?'on':'off'));return ['ok'=>1];
  case 'seed':admin_only($uid);if(!bot_enabled())throw new Exception("Le bot est désactivé : activez-le d'abord.");seed();return ['ok'=>1];
  case 'convert':return op_convert($uid,$p['from']??'',$p['to']??'',$p['amount']??'');
  case 'convert_fund':admin_only($uid);op_convert_fund($uid,$p['source']??'admin',$p['asset']??'',$p['amount']??'');return ['ok'=>1];
 }
 throw new Exception('Commande inconnue');
}
function submit_cmd($uid,$type,$p,$wait=6){ // moteur en ligne : file d'attente ; sinon exécution directe (mode de repli)
 if(!engine_online())return exec_cmd($uid,$type,$p);
 q('INSERT INTO commands(user_id,type,payload) VALUES(?,?,?)',[$uid,$type,json_encode($p)]);$id=db()->lastInsertId();
 $poll=function($sec)use($id){$t=microtime(true)+$sec;while(microtime(true)<$t){$r=q('SELECT status,result FROM commands WHERE id=?',[$id])->fetch();
  if($r['status']=='done')return json_decode($r['result'],true);if($r['status']=='error')throw new Exception((json_decode($r['result'],true)['error']??'Erreur'));usleep(25000);}return null;};
 $r=$poll($wait);if($r!==null)return $r;
 if(q('UPDATE commands SET status="expired" WHERE id=? AND status="new"',[$id])->rowCount())throw new Exception('Le moteur est surchargé, réessayez.');
 $r=$poll(10);if($r!==null)return $r;throw new Exception('Réponse du moteur tardive : vérifiez vos ordres avant de réessayer.');
}

/* ---------- Opérations de fonds (Simulées & Blockchain Self-Custody) ---------- */
function op_credit($uid,$asset,$amt,$type,$by=null){
 $amt=dec($amt,'Montant');if(decs($amt)>8||bccomp($amt,'0',8)<=0)throw new Exception('Montant invalide');
 return tx(function()use($uid,$asset,$amt,$type,$by){
  if(!q('SELECT 1 FROM assets WHERE symbol=?',[$asset])->fetch())throw new Exception('Actif inconnu');
  if(!q('SELECT 1 FROM users WHERE id=?',[$uid])->fetch())throw new Exception('Utilisateur introuvable');
  $ref='';if($type!='bonus'){q('INSERT INTO transactions(user_id,asset,type,amount,address) VALUES(?,?,"deposit",?,?)',[$uid,$asset,$amt,$type=='admin_credit'?'ADMIN':'TEST-DEPOT']);$ref=(string)db()->lastInsertId();}
  bal($uid,$asset,$amt);cp_line($asset,bcsub('0',$amt,8),'SIM');jr_flush($type,$ref);audit($by??$uid,$type,"$asset $amt -> user $uid");
 });
}
function op_deposit_chain($depId){
 return tx(function()use($depId){
  $d=q('SELECT * FROM blockchain_deposits WHERE id=? FOR UPDATE',[$depId])->fetch();
  if(!$d||$d['status']!=='confirmed')return false; // idempotent
  $an=q('SELECT * FROM asset_networks WHERE asset=? AND network=? AND deposit_enabled=1',[$d['asset'],$d['network']])->fetch();
  $gross=bcadd((string)$d['amount'],'0',8);
  if(!$an||bccomp($gross,$an['min_deposit'],8)<0){
   q('UPDATE blockchain_deposits SET status="ignored" WHERE id=?',[$depId]);
   return false;
  }
  $depFee=bccomp((string)($d['network_fee']??'0'),'0',8)>0?bcadd((string)$d['network_fee'],'0',8):bcadd((string)($an['deposit_fee']??'0'),'0',8);
  $net=bcsub($gross,$depFee,8);
  if(bccomp($net,'0',8)<=0){
   q('UPDATE blockchain_deposits SET status="ignored" WHERE id=?',[$depId]);
   return false;
  }
  q('INSERT INTO transactions(user_id,asset,network,type,amount,fee,address,txid,confirmations,status) VALUES(?,?,?,"deposit",?,?,?,?,?,"completed")',
   [$d['user_id'],$d['asset'],$d['network'],$gross,$depFee,$d['address'],$d['txid'],$d['confirmations']]);
  bal($d['user_id'],$d['asset'],$net);
  if(bccomp($depFee,'0',8)>0)bal(treasury(),$d['asset'],$depFee);
  cp_line($d['asset'],bcsub('0',$gross,8),'EXT');
  jr_flush('deposit_chain',$d['network'].':'.$depId);
  q('UPDATE blockchain_deposits SET status="credited",network_fee=?,credited_at=NOW() WHERE id=?',[$depFee,$depId]);
  audit($d['user_id'],'deposit_chain',"{$d['network']} {$d['asset']} brut=$gross frais=$depFee net=$net tx={$d['txid']}");
  return true;
 });
}
function op_withdraw($uid,$asset,$amt,$ad,$network='',$totp=''){
 $amt=dec($amt,'Montant');$ad=trim((string)$ad);$network=strtoupper(trim((string)$network));
 if(decs($amt)>8||bccomp($amt,'0',8)<=0)throw new Exception('Montant invalide');
 $an=null;$netFee='0';$platFee='0';
 if(!TEST_MODE){
  verify_user_totp($uid,$totp,REQUIRE_2FA_WITHDRAW);
  if($network==='')throw new Exception('Sélectionnez un réseau blockchain');
  $net=q('SELECT * FROM networks WHERE code=? AND active=1',[$network])->fetch();
  if(!$net)throw new Exception('Réseau non supporté');
  $an=q('SELECT * FROM asset_networks WHERE asset=? AND network=? AND withdraw_enabled=1',[$asset,$network])->fetch();
  if(!$an)throw new Exception("Retraits $asset sur $network indisponibles");
  $ad=validate_chain_address($net['family'],$ad);
  if(bccomp($amt,$an['min_withdraw'],8)<0)throw new Exception('Montant minimum : '.n($an['min_withdraw']).' '.$asset);
  $netFee=bcadd((string)$an['withdraw_fee'],'0',8);
  $platFee=bcmul($amt,FEE_WITHDRAW,8);
  $fee=bcadd($netFee,$platFee,8);
  if(bccomp($amt,$fee,8)<=0)throw new Exception('Montant insuffisant pour couvrir les frais (réseau '.n($netFee).' + plateforme '.n($platFee).' '.$asset.')');
 }else{
  if(strlen($ad)<10)throw new Exception('Adresse de destination invalide');
  $fee=bcmul($amt,FEE_WITHDRAW,8);
  if(bccomp($amt,$fee,8)<=0)throw new Exception('Montant trop faible');
 }
 return tx(function()use($uid,$asset,$amt,$ad,$fee,$netFee,$platFee,$network,$an){
  if(!q('SELECT 1 FROM assets WHERE symbol=?',[$asset])->fetch())throw new Exception('Actif inconnu');
  $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$uid,$asset])->fetch();
  if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Solde insuffisant');
  $netAmt=bcsub($amt,$fee,8);
  $isAuto=false;
  if(!TEST_MODE&&$an&&auto_withdraw_enabled()){
   if(bccomp($netAmt,(string)$an['max_withdraw_auto'],8)<=0){
    $daySum=q('SELECT COALESCE(SUM(amount_net),0) s FROM blockchain_withdrawals WHERE asset=? AND network=? AND status IN ("approved","broadcasting","sent","confirmed") AND created_at>=NOW()-INTERVAL 1 DAY',[$asset,$network])->fetch()['s'];
    if(bccomp(bcadd((string)$daySum,$netAmt,8),(string)$an['daily_withdraw_cap'],8)<=0){
     $isAuto=true;
    }
   }
  }
  $st=$isAuto?'approved':'pending';
  q('INSERT INTO transactions(user_id,asset,network,type,amount,fee,address,status) VALUES(?,?,?,"withdraw",?,?,?,?)',[$uid,$asset,$network?:null,$amt,$fee,$ad,$st]);
  $id=(string)db()->lastInsertId();
  bal($uid,$asset,bcsub('0',$amt,8),$amt);jr_flush('withdraw_lock',$id);
  if($isAuto){
   q('INSERT INTO blockchain_withdrawals(tx_row_id,user_id,network,asset,to_address,amount_gross,network_fee,platform_fee,fee,amount_net,status,approved_by) VALUES(?,?,?,?,?,?,?,?,?,?,"approved",NULL)',
    [$id,$uid,$network,$asset,$ad,$amt,$netFee,$platFee,$fee,$netAmt]);
   audit($uid,'withdraw_auto',"$network $asset net=$netAmt (gas=$netFee plat=$platFee) -> $ad");
  }else{
   audit($uid,'withdraw_request',($network?"$network ":'')."$asset $amt (frais=$fee) -> $ad");
  }
  return ['ok'=>1,'auto'=>$isAuto];
 });
}
function op_wd_decide($by,$id,$ok,$manualTxid='',$totp=''){
 if(!TEST_MODE)verify_user_totp($by,$totp,REQUIRE_2FA_WITHDRAW);
 return tx(function()use($by,$id,$ok,$manualTxid){
  $t=q('SELECT * FROM transactions WHERE id=? AND type="withdraw" AND status="pending" FOR UPDATE',[$id])->fetch();
  if(!$t)throw new Exception('Retrait introuvable ou déjà traité');
  if(!$ok){
   bal($t['user_id'],$t['asset'],$t['amount'],bcsub('0',$t['amount'],8));
   jr_flush('withdraw_reject',(string)$id);
   q('UPDATE transactions SET status="rejected" WHERE id=?',[$id]);
   audit($by,'withdraw_rejected','#'.$id);
   return;
  }
  $manualTxid=trim((string)$manualTxid);
  if(TEST_MODE||empty($t['network'])){
   bal($t['user_id'],$t['asset'],'0',bcsub('0',$t['amount'],8));
   bal(treasury(),$t['asset'],$t['fee']);
   cp_line($t['asset'],bcsub($t['amount'],$t['fee'],8),'SIM');
   jr_flush('withdraw_done',(string)$id);
   q('UPDATE transactions SET status="completed" WHERE id=?',[$id]);
   audit($by,'withdraw_approved','#'.$id);
   return;
  }
  $net=q('SELECT * FROM networks WHERE code=?',[$t['network']])->fetch();
  if(!$net)throw new Exception('Réseau introuvable');
  $netAmt=bcsub($t['amount'],$t['fee'],8);
  if($manualTxid!==''){
   // Reglement manuel depuis un Cold Wallet par l'administrateur
   $manualTxid=validate_txid($net['family'],$manualTxid);
   bal($t['user_id'],$t['asset'],'0',bcsub('0',$t['amount'],8));
   bal(treasury(),$t['asset'],$t['fee']);
   cp_line($t['asset'],$netAmt,'EXT');
   jr_flush('withdraw_manual',$t['network'].':'.$id);
   q('UPDATE transactions SET status="completed",txid=? WHERE id=?',[$manualTxid,$id]);
   audit($by,'withdraw_manual',"#{$id} tx={$manualTxid}");
   return;
  }
  // File d'envoi automatique par le Hot Wallet (signer.js) : les fonds restent bloques jusqu'a confirmation on-chain
  $platFee=bcmul($t['amount'],FEE_WITHDRAW,8);
  $netFee=bcsub($t['fee'],$platFee,8);
  if(bccomp($netFee,'0',8)<0){$netFee='0';$platFee=$t['fee'];}
  q('UPDATE transactions SET status="approved" WHERE id=?',[$id]);
  q('INSERT INTO blockchain_withdrawals(tx_row_id,user_id,network,asset,to_address,amount_gross,network_fee,platform_fee,fee,amount_net,status,approved_by) VALUES(?,?,?,?,?,?,?,?,?,?,"approved",?)',
   [$id,$t['user_id'],$t['network'],$t['asset'],$t['address'],$t['amount'],$netFee,$platFee,$t['fee'],$netAmt,$by]);
  audit($by,'withdraw_approved_chain',"#{$id} {$t['network']} {$t['asset']} net={$netAmt} gas={$netFee} plat={$platFee}");
 });
}
function op_wd_chain_confirm($bwId){
 return tx(function()use($bwId){
  $bw=q('SELECT * FROM blockchain_withdrawals WHERE id=? FOR UPDATE',[$bwId])->fetch();
  if(!$bw||$bw['status']==='confirmed')return false;
  $t=q('SELECT * FROM transactions WHERE id=? FOR UPDATE',[$bw['tx_row_id']])->fetch();
  if(!$t||!in_array($t['status'],['approved','broadcasting','sent'],true))return false;
  bal($bw['user_id'],$bw['asset'],'0',bcsub('0',$bw['amount_gross'],8));
  bal(treasury(),$bw['asset'],$bw['fee']);
  cp_line($bw['asset'],$bw['amount_net'],'EXT');
  jr_flush('withdraw_chain',$bw['network'].':'.$bw['id']);
  q('UPDATE blockchain_withdrawals SET status="confirmed" WHERE id=?',[$bwId]);
  q('UPDATE transactions SET status="completed",txid=? WHERE id=?',[$bw['txid'],$bw['tx_row_id']]);
  audit($bw['user_id'],'withdraw_confirmed',"#{$bw['tx_row_id']} {$bw['network']} tx={$bw['txid']}");
  return true;
 });
}
function op_wd_chain_refund($by,$bwId,$reason=''){
 return tx(function()use($by,$bwId,$reason){
  $bw=q('SELECT * FROM blockchain_withdrawals WHERE id=? AND status="failed" FOR UPDATE',[$bwId])->fetch();
  if(!$bw)throw new Exception('Retrait en échec introuvable');
  $t=q('SELECT * FROM transactions WHERE id=? FOR UPDATE',[$bw['tx_row_id']])->fetch();
  if(!$t||in_array($t['status'],['completed','rejected'],true))throw new Exception('Transaction déjà finalisée');
  bal($bw['user_id'],$bw['asset'],$bw['amount_gross'],bcsub('0',$bw['amount_gross'],8));
  jr_flush('withdraw_refund',(string)$bw['tx_row_id']);
  $msg=$reason?:($bw['error_msg']?:'Échec blockchain — fonds restitués');
  q('UPDATE transactions SET status="rejected",error_msg=? WHERE id=?',[substr($msg,0,250),$bw['tx_row_id']]);
  audit($by,'withdraw_refund',"#{$bw['tx_row_id']} $msg");
 });
}
function op_wd_chain_retry($by,$bwId){
 return tx(function()use($by,$bwId){
  $bw=q('SELECT * FROM blockchain_withdrawals WHERE id=? AND status="failed" FOR UPDATE',[$bwId])->fetch();
  if(!$bw)throw new Exception('Retrait en échec introuvable');
  if(!empty($bw['txid']))throw new Exception('Un txid existe déjà ('.$bw['txid'].') : vérifiez sur l’explorateur avant toute action.');
  q('UPDATE blockchain_withdrawals SET status="approved",error_msg=NULL WHERE id=?',[$bwId]);
  q('UPDATE transactions SET status="approved",error_msg=NULL WHERE id=?',[$bw['tx_row_id']]);
  audit($by,'withdraw_retry','#'.$bw['tx_row_id']);
 });
}

/* ================= Ordres : validation, blocage des fonds, appariement ================= */
function place($uid,$pid,$side,$type,$price,$qty,$tif='GTC',$stop=null){
 return tx(function()use($uid,$pid,$side,$type,$price,$qty,$tif,$stop){
  $pr=q('SELECT * FROM pairs WHERE id=? AND active=1',[$pid])->fetch();if(!$pr)throw new Exception('Marché inconnu');
  if(!in_array($side,['buy','sell'])||!in_array($type,['limit','market','stop_limit'])||!in_array($tif,['GTC','IOC','FOK','POST']))throw new Exception('Ordre invalide');
  $bot=q('SELECT role FROM users WHERE id=?',[$uid])->fetch()['role']=='bot';
  $pd=(int)$pr['price_dec'];$qd=(int)$pr['qty_dec'];$opp=$side=='buy'?'sell':'buy';
  $qty=dec($qty,'Quantité');if(decs($qty)>$qd)throw new Exception('Quantité : '.$qd.' décimale(s) maximum (pas de quantité)');
  if(bccomp($qty,'0',8)<=0)throw new Exception('Quantité invalide');
  $best=q('SELECT '.($side=='buy'?'MIN':'MAX').'(price) p FROM orders WHERE pair_id=? AND side=? AND status="open" AND user_id<>?',[$pid,$opp,$uid])->fetch()['p'];
  if($type=='market'){
   if(!$best)throw new Exception('Pas de liquidité sur ce marché');
   $price=$side=='buy'?bcmul($best,'1.05',$pd):'0';$tif='IOC';$ref=$best;
  }else{
   $price=dec($price,'Prix');if(decs($price)>$pd)throw new Exception('Prix : '.$pd.' décimale(s) maximum (pas de prix)');
   if(bccomp($price,'0',8)<=0)throw new Exception('Prix invalide');$ref=$price;
   if(!$bot&&time()-(int)setting('ref_ts_'.$pid,'0')<600&&bccomp(setting('price_band','10'),'0',2)>0&&bccomp($pr['last_price'],'0',8)>0){
    $bd=bcdiv(setting('price_band','10'),'100',6);$lo=bcmul($pr['last_price'],bcsub('1',$bd,6),8);$hi=bcmul($pr['last_price'],bcadd('1',$bd,6),8);
    if(bccomp($price,$lo,8)<0||bccomp($price,$hi,8)>0)throw new Exception('Prix hors limites : écart maximum de '.setting('price_band','10').' % par rapport au prix de référence ('.n($pr['last_price']).')');}
  }
  if($type=='stop_limit'){
   $stop=dec($stop,'Prix stop');if(decs($stop)>$pd)throw new Exception('Prix stop : '.$pd.' décimale(s) maximum');$tif='GTC';
   if($side=='buy'&&bccomp($stop,$pr['last_price'],8)<=0)throw new Exception("Stop d'achat : le prix stop doit être supérieur au dernier prix");
   if($side=='sell'&&bccomp($stop,$pr['last_price'],8)>=0)throw new Exception('Stop de vente : le prix stop doit être inférieur au dernier prix');
  }
  if(!$bot&&bccomp(bcmul($ref,$qty,8),$pr['min_notional'],8)<0)throw new Exception('Montant minimum : '.n($pr['min_notional']).' '.$pr['quote']);
  if($type=='limit'&&$tif=='POST'&&$best&&($side=='buy'?bccomp($best,$price,8)<=0:bccomp($best,$price,8)>=0))throw new Exception('Post-only : cet ordre serait exécuté immédiatement');
  if($tif=='FOK'){
   $s=q('SELECT COALESCE(SUM(qty-filled),0) s FROM orders WHERE pair_id=? AND side=? AND status="open" AND user_id<>? AND price'.($side=='buy'?'<=':'>=').CAST,[$pid,$opp,$uid,$price])->fetch()['s'];
   if(bccomp($s,$qty,8)<0)throw new Exception("FOK : liquidité insuffisante pour exécuter tout l'ordre");
  }
  $la=$side=='buy'?$pr['quote']:$pr['base'];$amt=$side=='buy'?bcmul($price,$qty,8):$qty;
  $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$uid,$la])->fetch();
  if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Solde '.$la.' insuffisant');
  q('INSERT INTO orders(user_id,pair_id,side,type,tif,price,stop_price,qty,status) VALUES(?,?,?,?,?,?,?,?,?)',[$uid,$pid,$side,$type,$tif,$price,$type=='stop_limit'?$stop:null,$qty,$type=='stop_limit'?'stop':'open']);
  $oid=db()->lastInsertId();bal($uid,$la,bcsub('0',$amt,8),$amt);jr_flush('order_lock',(string)$oid);
  if($type!='stop_limit')match_order($oid);
  return $oid;
 });
}
function match_order($oid){
 $o=q('SELECT o.*,p.base,p.quote FROM orders o JOIN pairs p ON p.id=o.pair_id WHERE o.id=?',[$oid])->fetch();
 $pid=$o['pair_id'];$buy=$o['side']=='buy';$opp=$buy?'sell':'buy';$rem=bcsub($o['qty'],$o['filled'],8);$filled=$o['filled'];$tr=treasury();
 while(bccomp($rem,'0',8)>0){
  $m=q('SELECT * FROM orders WHERE pair_id=? AND side=? AND status="open" AND user_id<>? AND price'.($buy?'<=':'>=').CAST.' ORDER BY price '.($buy?'ASC':'DESC').',id ASC LIMIT 1 FOR UPDATE',[$pid,$opp,$o['user_id'],$o['price']])->fetch();
  if(!$m)break;
  $av=bcsub($m['qty'],$m['filled'],8);$f=bccomp($rem,$av,8)<0?$rem:$av;$tp=$m['price'];$qv=bcmul($tp,$f,8);
  if($buy){$bu=$o['user_id'];$se=$m['user_id'];$bo=$oid;$so=$m['id'];$bp=$o['price'];$rb=FEE_TAKER;$rs=FEE_MAKER;}
  else{$bu=$m['user_id'];$se=$o['user_id'];$bo=$m['id'];$so=$oid;$bp=$tp;$rb=FEE_MAKER;$rs=FEE_TAKER;}
  $fb=bcmul($f,$rb,8);$fq=bcmul($qv,$rs,8);$lk=bcmul($bp,$f,8);
  $nf=bcadd($m['filled'],$f,8);q('UPDATE orders SET filled=?,status=? WHERE id=?',[$nf,bccomp($nf,$m['qty'],8)>=0?'filled':'open',$m['id']]);
  q('INSERT INTO trades(pair_id,buy_order,sell_order,buyer_id,seller_id,price,qty,fee_base,fee_quote,taker_side) VALUES(?,?,?,?,?,?,?,?,?,?)',[$pid,$bo,$so,$bu,$se,$tp,$f,$fb,$fq,$o['side']]);$tid=db()->lastInsertId();
  if(bccomp($fb,'0',8)>0)q('INSERT INTO fees(trade_id,user_id,asset,amount,usdt_value,role) VALUES(?,?,?,?,?,?)',[$tid,$bu,$o['base'],$fb,bcmul($fb,$tp,8),$buy?'taker':'maker']);
  if(bccomp($fq,'0',8)>0)q('INSERT INTO fees(trade_id,user_id,asset,amount,usdt_value,role) VALUES(?,?,?,?,?,?)',[$tid,$se,$o['quote'],$fq,$fq,$buy?'maker':'taker']);
  bal($bu,$o['quote'],bcsub($lk,$qv,8),bcsub('0',$lk,8));
  bal($bu,$o['base'],bcsub($f,$fb,8));
  bal($se,$o['base'],'0',bcsub('0',$f,8));
  bal($se,$o['quote'],bcsub($qv,$fq,8));
  bal($tr,$o['base'],$fb);bal($tr,$o['quote'],$fq);
  if(!empty($m['oco_id'])&&$m['oco_leg']==='limit')oco_dissolve($m);
  jr_flush('trade',(string)$tid);
  $rem=bcsub($rem,$f,8);$filled=bcadd($filled,$f,8);
 }
 if(bccomp($rem,'0',8)<=0)q('UPDATE orders SET filled=?,status="filled" WHERE id=?',[$o['qty'],$oid]);
 elseif($o['type']=='market'||$o['tif']=='IOC'){$v=$buy?bcmul($o['price'],$rem,8):$rem;bal($o['user_id'],$buy?$o['quote']:$o['base'],$v,bcsub('0',$v,8));jr_flush('order_release',(string)$oid);q('UPDATE orders SET filled=?,status="cancelled" WHERE id=?',[$filled,$oid]);}
 else q('UPDATE orders SET filled=? WHERE id=?',[$filled,$oid]);
}
function cancel_order($uid,$oid){
 return tx(function()use($uid,$oid){
  $o=q('SELECT o.*,p.base,p.quote FROM orders o JOIN pairs p ON p.id=o.pair_id WHERE o.id=? AND o.user_id=? FOR UPDATE',[$oid,$uid])->fetch();
  if(!$o||!in_array($o['status'],['open','stop']))throw new Exception('Ordre introuvable ou déjà clos');
  $L=[$o];if($o['oco_id']){$s=q('SELECT o.*,p.base,p.quote FROM orders o JOIN pairs p ON p.id=o.pair_id WHERE o.oco_id=? AND o.id<>? AND o.status IN ("open","stop") FOR UPDATE',[$o['oco_id'],$oid])->fetch();if($s)$L[]=$s;}
  foreach($L as $x){$v=release_amt($x);bal($uid,$x['side']=='buy'?$x['quote']:$x['base'],$v,bcsub('0',$v,8));q('UPDATE orders SET status="cancelled",held=0 WHERE id=?',[$x['id']]);}
  jr_flush('order_cancel',(string)$oid);
 });
}
function trigger_stops($pid,$last){
 $rows=q('SELECT id,oco_leg FROM orders WHERE pair_id=? AND status="stop" AND ((side="buy" AND stop_price<='.CAST.') OR (side="sell" AND stop_price>='.CAST.'))',[$pid,$last,$last])->fetchAll();
 foreach($rows as $r){try{tx(function()use($r){if($r['oco_leg']==='stop')oco_trigger($r['id']);elseif(q('UPDATE orders SET status="open" WHERE id=? AND status="stop"',[$r['id']])->rowCount())match_order($r['id']);});}catch(Throwable $e){}}
}
function cross_by_real($pid,$ref,$mm){
 $rows=q('SELECT o.id,o.side,o.price,o.qty,o.filled FROM orders o JOIN users u ON u.id=o.user_id WHERE o.pair_id=? AND o.status="open" AND o.type="limit" AND u.role<>"bot" AND ((o.side="buy" AND o.price>='.CAST.') OR (o.side="sell" AND o.price<='.CAST.'))',[$pid,$ref,$ref])->fetchAll();
 foreach($rows as $o){try{place($mm,$pid,$o['side']=='buy'?'sell':'buy','limit',$o['price'],bcsub($o['qty'],$o['filled'],8));}catch(Throwable $e){}}
}
/* ================= Ordres OCO : une jambe limite (objectif) + une jambe stop-limite, l'une annule l'autre ================= */
function release_amt($x){$rem=bcsub($x['qty'],$x['filled'],8);$main=(($x['oco_leg']??'')==='stop'&&$x['status']==='stop')?'0':($x['side']=='buy'?bcmul($x['price'],$rem,8):$rem);return bcadd($main,$x['held']??'0',8);}
function oco_dissolve($lim){
 $s=q('SELECT o.*,p.quote FROM orders o JOIN pairs p ON p.id=o.pair_id WHERE o.oco_id=? AND o.oco_leg="stop" AND o.status="stop" FOR UPDATE',[$lim['oco_id']])->fetch();if(!$s)return;
 if(bccomp($s['held'],'0',8)>0)bal($s['user_id'],$s['quote'],$s['held'],bcsub('0',$s['held'],8));
 q('UPDATE orders SET status="cancelled",held=0 WHERE id=?',[$s['id']]);
}
function oco_trigger($sid){
 $s=q('SELECT o.*,p.quote FROM orders o JOIN pairs p ON p.id=o.pair_id WHERE o.id=? AND o.status="stop" FOR UPDATE',[$sid])->fetch();if(!$s)return;
 $l=q('SELECT id FROM orders WHERE id=? AND status="open" FOR UPDATE',[$s['oco_id']])->fetch();
 if(!$l){if(bccomp($s['held'],'0',8)>0)bal($s['user_id'],$s['quote'],$s['held'],bcsub('0',$s['held'],8));q('UPDATE orders SET status="cancelled",held=0 WHERE id=?',[$sid]);if($GLOBALS['JB'])jr_flush('oco_release',(string)$sid);return;}
 q('UPDATE orders SET status="cancelled" WHERE id=?',[$l['id']]);
 q('UPDATE orders SET status="open",held=0 WHERE id=?',[$sid]);
 match_order($sid);
}
function place_oco($uid,$pid,$side,$qty,$pL,$stop,$sP){
 return tx(function()use($uid,$pid,$side,$qty,$pL,$stop,$sP){
  $pr=q('SELECT * FROM pairs WHERE id=? AND active=1',[$pid])->fetch();if(!$pr)throw new Exception('Marché inconnu');if(!in_array($side,['buy','sell']))throw new Exception('Ordre invalide');
  $pd=(int)$pr['price_dec'];$qd=(int)$pr['qty_dec'];$qty=dec($qty,'Quantité');if(decs($qty)>$qd)throw new Exception('Quantité : '.$qd.' décimale(s) maximum');if(bccomp($qty,'0',8)<=0)throw new Exception('Quantité invalide');
  $P=[];foreach(['pL'=>[$pL,'Prix limite'],'stop'=>[$stop,'Prix stop'],'sP'=>[$sP,'Prix stop-limite']] as $k=>$x){$v=dec($x[0],$x[1]);if(decs($v)>$pd||bccomp($v,'0',8)<=0)throw new Exception($x[1].' invalide (max '.$pd.' décimale(s))');$P[$k]=$v;}
  $last=$pr['last_price'];$buy=$side=='buy';
  if(time()-(int)setting('ref_ts_'.$pid,'0')<600&&bccomp(setting('price_band','10'),'0',2)>0&&bccomp($last,'0',8)>0){
   $bd=bcdiv(setting('price_band','10'),'100',6);$lo=bcmul($last,bcsub('1',$bd,6),8);$hi=bcmul($last,bcadd('1',$bd,6),8);
   foreach(['pL','sP'] as $pk)if(bccomp($P[$pk],$lo,8)<0||bccomp($P[$pk],$hi,8)>0)throw new Exception('Prix OCO hors limites : écart maximum de '.setting('price_band','10').' % par rapport au prix de référence');
  }
  if(!$buy){
   if(bccomp($P['pL'],$last,8)<=0)throw new Exception('OCO vente : le prix limite doit être supérieur au dernier prix ('.n($last).')');
   if(bccomp($P['stop'],$last,8)>=0)throw new Exception('OCO vente : le prix stop doit être inférieur au dernier prix ('.n($last).')');
   if(bccomp($P['sP'],$P['stop'],8)>0)throw new Exception('OCO vente : le prix stop-limite ne peut pas dépasser le prix stop');
  }else{
   if(bccomp($P['pL'],$last,8)>=0)throw new Exception("OCO achat : le prix limite doit être inférieur au dernier prix (".n($last).')');
   if(bccomp($P['stop'],$last,8)<=0)throw new Exception("OCO achat : le prix stop doit être supérieur au dernier prix (".n($last).')');
   if(bccomp($P['sP'],$P['stop'],8)<0)throw new Exception("OCO achat : le prix stop-limite doit être au moins égal au prix stop");
  }
  if(bccomp(bcmul($P['pL'],$qty,8),$pr['min_notional'],8)<0)throw new Exception('Montant minimum : '.n($pr['min_notional']).' '.$pr['quote']);
  $best=q('SELECT '.($buy?'MIN':'MAX').'(price) p FROM orders WHERE pair_id=? AND side=? AND status="open" AND user_id<>?',[$pid,$buy?'sell':'buy',$uid])->fetch()['p'];
  if($best&&($buy?bccomp($best,$P['pL'],8)<=0:bccomp($best,$P['pL'],8)>=0))throw new Exception("La jambe limite serait exécutée immédiatement : choisissez un prix plus éloigné du marché");
  $la=$buy?$pr['quote']:$pr['base'];$lock=$buy?bcmul($P['sP'],$qty,8):$qty;$held=$buy?bcsub($lock,bcmul($P['pL'],$qty,8),8):'0';
  $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$uid,$la])->fetch();if(!$r||bccomp($r['available'],$lock,8)<0)throw new Exception('Solde '.$la.' insuffisant (il faut '.n($lock).')');
  q('INSERT INTO orders(user_id,pair_id,side,type,tif,price,qty,status,oco_leg) VALUES(?,?,?,"limit","POST",?,?,"open","limit")',[$uid,$pid,$side,$P['pL'],$qty]);$lid=db()->lastInsertId();
  q('UPDATE orders SET oco_id=? WHERE id=?',[$lid,$lid]);
  q('INSERT INTO orders(user_id,pair_id,side,type,tif,price,stop_price,qty,status,oco_id,oco_leg,held) VALUES(?,?,?,"stop_limit","GTC",?,?,?,"stop",?,"stop",?)',[$uid,$pid,$side,$P['sP'],$P['stop'],$qty,$lid,$held]);
  bal($uid,$la,bcsub('0',$lock,8),$lock);jr_flush('oco_lock',(string)$lid);
  return $lid;
 });
}
/* ================= Trésorerie, Pool de liquidité, Conversion instantanée ================= */
function treasury(){static $id;if($id)return $id;$u=q('SELECT id FROM users WHERE username="treasury"')->fetch();if($u)return $id=$u['id'];
 q('INSERT INTO users(username,email,pass,role) VALUES("treasury","treasury@bot.local","-","bot")');return $id=db()->lastInsertId();}
function liquidity_acct(){static $id;if($id)return $id;$u=q('SELECT id FROM users WHERE username="liquidity"')->fetch();if($u)return $id=$u['id'];
 q('INSERT INTO users(username,email,pass,role) VALUES("liquidity","liquidity@bot.local","-","bot")');return $id=db()->lastInsertId();}
function convert_settings(){
 return [
  'enabled'=>setting('convert_enabled','1')==='1',
  'mode'=>setting('convert_mode','external')==='pool'?'pool':'external',
  'fee_pct'=>setting('convert_fee_pct','0.5'),
  'testnet_sim'=>setting('convert_testnet_sim','1')==='1',
 ];
}
function asset_usdt_prices(){
 $out=['USDT'=>'1'];
 foreach(q('SELECT base,last_price FROM pairs WHERE quote="USDT" AND active=1')->fetchAll() as $p){
  if(bccomp((string)$p['last_price'],'0',8)>0)$out[$p['base']]=(string)$p['last_price'];
 }
 $live=real_prices();
 foreach($live as $sym=>$px){
  if(substr($sym,-4)==='USDT'&&bccomp((string)$px,'0',8)>0)$out[substr($sym,0,-4)]=(string)$px;
 }
 return $out;
}
function convert_quote($from,$to,$amt){
 $from=strtoupper(trim((string)$from));$to=strtoupper(trim((string)$to));
 $amt=dec($amt,'Montant');
 if(decs($amt)>8||bccomp($amt,'0',8)<=0)throw new Exception('Montant invalide');
 if($from===$to)throw new Exception('Choisissez deux actifs différents');
 if(!q('SELECT 1 FROM assets WHERE symbol=?',[$from])->fetch()||!q('SELECT 1 FROM assets WHERE symbol=?',[$to])->fetch()){
  throw new Exception('Actif inconnu');
 }
 $cfg=convert_settings();
 if(!$cfg['enabled'])throw new Exception('Les conversions sont temporairement suspendues.');
 $prices=asset_usdt_prices();
 $pFrom=$prices[$from]??'0';$pTo=$prices[$to]??'0';
 if(bccomp($pFrom,'0',8)<=0||bccomp($pTo,'0',8)<=0)throw new Exception('Prix de référence temporairement indisponible');

 $feePct=bcadd((string)$cfg['fee_pct'],'0',4);
 if(bccomp($feePct,'0',4)<0)$feePct='0';
 $feeRate=bcdiv($feePct,'100',8);
 $feeFrom=bcmul($amt,$feeRate,8);
 $netFrom=bcsub($amt,$feeFrom,8);
 if(bccomp($netFrom,'0',8)<=0)throw new Exception('Montant trop faible');

 $usdtNet=bcmul($netFrom,$pFrom,8);
 $grossTo=bcdiv($usdtNet,$pTo,8);

 // En mode externe (Zero Capital), deduire le cout estime du gas reseau du swap
 $netCostTo='0';
 if($cfg['mode']==='external'){
  $wf=q('SELECT MIN(withdraw_fee) f FROM asset_networks WHERE asset=? AND withdraw_enabled=1',[$to])->fetch();
  if($wf&&$wf['f']!==null&&bccomp((string)$wf['f'],'0',8)>0){
   $netCostTo=bcadd((string)$wf['f'],'0',8);
  }else{
   // Estimation legere 0.35 USDT si actif hors asset_networks
   $netCostTo=bcdiv('0.35',$pTo,8);
  }
 }
 $amountOut=bcsub($grossTo,$netCostTo,8);
 if(bccomp($amountOut,'0',8)<=0){
  throw new Exception('Montant trop faible pour couvrir le minimum de conversion');
 }
 $effRate=bcdiv($amountOut,$amt,8);
 $feeUsdt=bcmul($feeFrom,$pFrom,8);

 return [
  'from'=>$from,
  'to'=>$to,
  'amount_in'=>bcadd($amt,'0',8),
  'amount_out'=>$amountOut,
  'rate'=>$effRate,
  'fee_pct'=>$feePct,
  'fee_from'=>$feeFrom,
  'net_from'=>$netFrom,
  'fee_usdt'=>$feeUsdt,
  'mode'=>$cfg['mode'],
 ];
}
function op_convert($uid,$from,$to,$amt){
 $qte=convert_quote($from,$to,$amt);
 $cfg=convert_settings();
 $mode=$qte['mode'];

 // En mode externe Mainnet : appel reel a signer.js (/api/swap -> DEX / ChangeNOW)
 if($mode==='external'&&!TEST_MODE&&is_mainnet()){
  $res=wallet_api_call('/api/swap',[
   'from'=>$qte['from'],
   'to'=>$qte['to'],
   'amount_in'=>$qte['net_from'],
   'min_out'=>$qte['amount_out'],
  ],25,SIGNER_API_URL);
  $actualOut=dec((string)($res['amount_out']??$qte['amount_out']),'Montant reçu');
  $extRef=(string)($res['txid']??$res['external_id']??'');
  return tx(function()use($uid,$qte,$actualOut,$extRef){
   $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$uid,$qte['from']])->fetch();
   if(!$r||bccomp($r['available'],$qte['amount_in'],8)<0)throw new Exception('Solde '.$qte['from'].' insuffisant');
   bal($uid,$qte['from'],bcsub('0',$qte['amount_in'],8));
   bal(treasury(),$qte['from'],$qte['fee_from']);
   cp_line($qte['from'],$qte['net_from'],'EXT');
   bal($uid,$qte['to'],$actualOut);
   cp_line($qte['to'],bcsub('0',$actualOut,8),'EXT');
   q('INSERT INTO conversions(user_id,from_asset,to_asset,amount_in,amount_out,rate,fee_pct,fee_usdt,mode,external_ref,status) VALUES(?,?,?,?,?,?,?,?,?,?,"completed")',
    [$uid,$qte['from'],$qte['to'],$qte['amount_in'],$actualOut,bcdiv($actualOut,$qte['amount_in'],8),$qte['fee_pct'],$qte['fee_usdt'],'external',$extRef]);
   $cid=(string)db()->lastInsertId();
   jr_flush('convert_ext',$cid);
   audit($uid,'convert_ext',"{$qte['amount_in']} {$qte['from']} -> $actualOut {$qte['to']} ref=$extRef");
   return ['ok'=>1,'id'=>$cid,'amount_out'=>$actualOut,'from'=>$qte['from'],'to'=>$qte['to']];
  });
 }

 // Testnet ou TEST_MODE en mode externe : simulation propre contre SIM (strictement interdite sur Mainnet)
 if($mode==='external'&&(TEST_MODE||!is_mainnet())){
  if(!TEST_MODE&&!$cfg['testnet_sim']){
   throw new Exception('Le swap externe automatique nécessite Mainnet (ou activez le mode Pool dans Admin).');
  }
  return tx(function()use($uid,$qte){
   $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$uid,$qte['from']])->fetch();
   if(!$r||bccomp($r['available'],$qte['amount_in'],8)<0)throw new Exception('Solde '.$qte['from'].' insuffisant');
   bal($uid,$qte['from'],bcsub('0',$qte['amount_in'],8));
   bal(treasury(),$qte['from'],$qte['fee_from']);
   cp_line($qte['from'],$qte['net_from'],'SIM');
   bal($uid,$qte['to'],$qte['amount_out']);
   cp_line($qte['to'],bcsub('0',$qte['amount_out'],8),'SIM');
   q('INSERT INTO conversions(user_id,from_asset,to_asset,amount_in,amount_out,rate,fee_pct,fee_usdt,mode,status) VALUES(?,?,?,?,?,?,?,?,"testnet_sim","completed")',
    [$uid,$qte['from'],$qte['to'],$qte['amount_in'],$qte['amount_out'],$qte['rate'],$qte['fee_pct'],$qte['fee_usdt']]);
   $cid=(string)db()->lastInsertId();
   jr_flush('convert_test',$cid);
   audit($uid,'convert_test',"{$qte['amount_in']} {$qte['from']} -> {$qte['amount_out']} {$qte['to']}");
   return ['ok'=>1,'id'=>$cid,'amount_out'=>$qte['amount_out'],'from'=>$qte['from'],'to'=>$qte['to']];
  });
 }

 // Mode POOL INTERNE (100% couvert par les reserves reelles du compte `liquidity`)
 return tx(function()use($uid,$qte){
  $liq=liquidity_acct();
  $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$uid,$qte['from']])->fetch();
  if(!$r||bccomp($r['available'],$qte['amount_in'],8)<0)throw new Exception('Solde '.$qte['from'].' insuffisant');
  $lr=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$liq,$qte['to']])->fetch();
  if(!$lr||bccomp($lr['available'],$qte['amount_out'],8)<0){
   throw new Exception('Liquidité insuffisante dans le pool sur '.$qte['to'].' pour ce montant.');
  }
  bal($uid,$qte['from'],bcsub('0',$qte['amount_in'],8));
  bal($liq,$qte['from'],$qte['net_from']);
  if(bccomp($qte['fee_from'],'0',8)>0)bal(treasury(),$qte['from'],$qte['fee_from']);
  bal($liq,$qte['to'],bcsub('0',$qte['amount_out'],8));
  bal($uid,$qte['to'],$qte['amount_out']);
  q('INSERT INTO conversions(user_id,from_asset,to_asset,amount_in,amount_out,rate,fee_pct,fee_usdt,mode,status) VALUES(?,?,?,?,?,?,?,?,"pool","completed")',
   [$uid,$qte['from'],$qte['to'],$qte['amount_in'],$qte['amount_out'],$qte['rate'],$qte['fee_pct'],$qte['fee_usdt']]);
  $cid=(string)db()->lastInsertId();
  jr_flush('convert_pool',$cid);
  audit($uid,'convert_pool',"{$qte['amount_in']} {$qte['from']} -> {$qte['amount_out']} {$qte['to']}");
  return ['ok'=>1,'id'=>$cid,'amount_out'=>$qte['amount_out'],'from'=>$qte['from'],'to'=>$qte['to']];
 });
}
function op_convert_fund($by,$source,$asset,$amt){
 $asset=strtoupper(trim((string)$asset));
 $amt=dec($amt,'Montant');
 if(decs($amt)>8||bccomp($amt,'0',8)<=0)throw new Exception('Montant invalide');
 return tx(function()use($by,$source,$asset,$amt){
  if(!q('SELECT 1 FROM assets WHERE symbol=?',[$asset])->fetch())throw new Exception('Actif inconnu');
  $liq=liquidity_acct();
  $tr=treasury();
  if($source==='treasury'){
   $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$tr,$asset])->fetch();
   if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Solde trésorerie insuffisant sur '.$asset);
   bal($tr,$asset,bcsub('0',$amt,8));
   bal($liq,$asset,$amt);
  }elseif($source==='to_admin'){
   $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$liq,$asset])->fetch();
   if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Solde du pool insuffisant sur '.$asset);
   bal($liq,$asset,bcsub('0',$amt,8));
   bal($by,$asset,$amt);
  }else{
   $r=q('SELECT available FROM balances WHERE user_id=? AND asset=? FOR UPDATE',[$by,$asset])->fetch();
   if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Votre solde personnel est insuffisant sur '.$asset);
   bal($by,$asset,bcsub('0',$amt,8));
   bal($liq,$asset,$amt);
  }
  jr_flush('pool_transfer',"$source:$asset");
  audit($by,'pool_transfer',"$source $asset $amt");
 });
}
function bot($name){
 $u=q('SELECT id FROM users WHERE username=?',[$name])->fetch();if($u)return $u['id'];
 q('INSERT INTO users(username,email,pass,role) VALUES(?,?,?,"bot")',[$name,$name.'@bot.local','-']);$id=db()->lastInsertId();
 tx(function()use($id){foreach(q('SELECT symbol FROM assets')->fetchAll() as $a){$v=$a['symbol']=='USDT'?'1000000000':'10000000';bal($id,$a['symbol'],$v);cp_line($a['symbol'],bcsub('0',$v,8),'SIM');}jr_flush('sim_funding',(string)$id);});
 return $id;
}
function real_prices(){
 static $c,$t,$bad;if($c&&time()-$t<5)return $c;if($bad&&time()-$bad<30)return [];
 $syms=array_map(fn($p)=>$p['base'].$p['quote'],q('SELECT base,quote FROM pairs WHERE active=1')->fetchAll());
 foreach(['https://api.binance.com','https://data-api.binance.vision'] as $h){
  $u=$h.'/api/v3/ticker/price?symbols='.urlencode(json_encode($syms));
  if(function_exists('curl_init')){$x=curl_init($u);curl_setopt_array($x,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_TIMEOUT=>3,CURLOPT_SSL_VERIFYPEER=>SSL_VERIFY]);$r=curl_exec($x);curl_close($x);}
  else $r=@file_get_contents($u,false,stream_context_create(['http'=>['timeout'=>3],'ssl'=>['verify_peer'=>SSL_VERIFY]]));
  $j=json_decode($r?:'',true);
  if(is_array($j)&&isset($j[0]['symbol'])){$o=[];foreach($j as $x)$o[$x['symbol']]=$x['price'];$t=time();$bad=0;return $c=$o;}
 }
 $bad=time();return [];
}
function bot_clear($pid=null){
 $u=q('SELECT id FROM users WHERE username="mm_bot"')->fetch();if(!$u)return;$mm=$u['id'];
 foreach(q('SELECT * FROM pairs'.($pid?' WHERE id='.(int)$pid:''))->fetchAll() as $pr){
  if(!q('SELECT 1 FROM orders WHERE user_id=? AND pair_id=? AND status="open" LIMIT 1',[$mm,$pr['id']])->fetch())continue;
  tx(function()use($mm,$pr){$rq='0';$rb='0';
   foreach(q('SELECT side,price,qty-filled r FROM orders WHERE user_id=? AND pair_id=? AND status="open"',[$mm,$pr['id']])->fetchAll() as $o){if($o['side']=='buy')$rq=bcadd($rq,bcmul($o['price'],$o['r'],8),8);else $rb=bcadd($rb,$o['r'],8);}
   bal($mm,$pr['quote'],$rq,bcsub('0',$rq,8));bal($mm,$pr['base'],$rb,bcsub('0',$rb,8));jr_flush('bot_release',(string)$pr['id']);
   q('UPDATE orders SET status="cancelled" WHERE user_id=? AND pair_id=? AND status="open"',[$mm,$pr['id']]);});
 }
}
function mm_sync($pid,$force=false){
 $f=sys_get_temp_dir()."/cotonex_sync_$pid";if(!$force&&file_exists($f)&&time()-filemtime($f)<8)return;touch($f);
 $pr=q('SELECT * FROM pairs WHERE id=?',[$pid])->fetch();if(!$pr)return;$pd=(int)$pr['price_dec'];$qd=(int)$pr['qty_dec'];
 $real=real_prices();$sym=$pr['base'].$pr['quote'];
 if(isset($real[$sym])){$ref=bcadd($real[$sym],'0',$pd);set_setting('ref_ts_'.$pid,time());}else $ref=$pr['last_price'];
 if(bccomp($ref,'0',8)<=0)return;
 q('UPDATE pairs SET last_price=? WHERE id=?',[$ref,$pid]);
 bot_clear($pid);trigger_stops($pid,$ref);
 if(!bot_enabled())return;
 $mm=bot('mm_bot');cross_by_real($pid,$ref,$mm);
 $minq=$qd==0?'1':'0.'.str_repeat('0',$qd-1).'1';$rows=[];$lq='0';$lb='0';
 for($i=1;$i<=25;$i++){$d=0.00012*pow($i,1.35);
  foreach(['buy','sell'] as $s){$p=bcmul($ref,number_format($s=='buy'?1-$d:1+$d,8,'.',''),$pd);if(bccomp($p,'0',$pd)<=0)continue;
   $qq=bcdiv(number_format(mt_rand(3000,25000)*(1+$i/6),2,'.',''),$p,$qd);if(bccomp($qq,$minq,8)<0)$qq=$minq;
   $rows[]=[$mm,$pid,$s,'limit',$p,$qq];if($s=='buy')$lq=bcadd($lq,bcmul($p,$qq,8),8);else $lb=bcadd($lb,$qq,8);}}
 if(!$rows)return;
 tx(function()use($mm,$pr,$pid,$rows,$lq,$lb){bal($mm,$pr['quote'],bcsub('0',$lq,8),$lq);bal($mm,$pr['base'],bcsub('0',$lb,8),$lb);jr_flush('bot_lock',(string)$pid);
  q('INSERT INTO orders(user_id,pair_id,side,type,price,qty) VALUES '.implode(',',array_fill(0,count($rows),'(?,?,?,?,?,?)')),array_merge(...$rows));});
}
function seed(){foreach(q('SELECT id FROM pairs WHERE active=1')->fetchAll() as $p)mm_sync($p['id'],true);}
if(PHP_SAPI!=='cli'){try{if(empty($_SESSION['st_ok'])){q('CREATE TABLE IF NOT EXISTS settings(k VARCHAR(40) PRIMARY KEY,v VARCHAR(255))ENGINE=InnoDB');$_SESSION['st_ok']=1;}}catch(Throwable $e){}}
