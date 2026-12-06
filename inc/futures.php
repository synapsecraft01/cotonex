<?php
/* ================= MODULE FUTURES PERPÉTUELS USDT-M =================
   Marge isolée en USDT (futures_wallets : U<id>:FA disponible, U<id>:FL bloqué).
   Compte de compensation : FUT:CLR (somme des PnL réalisés/latents toujours nulle).
   Fonds d'assurance : insurance_fund (reçoit les frais de liquidation 0,5 %).
   Modes :
     - p2p   : appariement pur entre traders (0 $ requis, 0 risque plateforme)
     - vault : contrepartie optionnelle sur réserves futures_vault (plafonnée au solde) */

function futures_acct($username){
 static $cache=[];if(isset($cache[$username]))return $cache[$username];
 $u=q('SELECT id FROM users WHERE username=?',[$username])->fetch();
 if($u)return $cache[$username]=(int)$u['id'];
 q('INSERT INTO users(username,email,pass,role) VALUES(?,?,?,"bot")',[$username,$username.'@bot.local','-']);
 return $cache[$username]=(int)db()->lastInsertId();
}
function futures_insurance_acct(){return futures_acct('insurance_fund');}
function futures_vault_acct(){return futures_acct('futures_vault');}
function futures_bot_acct(){
 $id=futures_acct('futures_bot');
 $w=q('SELECT available,locked FROM futures_wallets WHERE user_id=?',[$id])->fetch();
 if(!$w||bccomp(bcadd($w['available'],$w['locked'],8),'100000',8)<0){
  tx(function()use($id){$v='10000000';fbal($id,$v);cp_line('USDT',bcsub('0',$v,8),'SIM');jr_flush('fut_sim_fund',(string)$id);});
 }
 return $id;
}
function futures_settings(){
 $maxL=(int)setting('futures_max_leverage','10');if($maxL<1)$maxL=1;if($maxL>100)$maxL=100;
 return [
  'enabled'=>setting('futures_enabled','1')==='1',
  'mode'=>setting('futures_mode','p2p')==='vault'?'vault':'p2p',
  'max_leverage'=>$maxL,
  'fee_maker'=>setting('futures_fee_maker','0.0002'),
  'fee_taker'=>setting('futures_fee_taker','0.0005'),
  'fee_liq'=>setting('futures_fee_liq','0.005'),
  'testnet_bot'=>(TEST_MODE||!is_mainnet())&&setting('futures_testnet_bot','1')==='1',
 ];
}
function fbal($uid,$dA,$dL='0'){
 $dA=bcadd((string)$dA,'0',8);$dL=bcadd((string)$dL,'0',8);
 q('INSERT INTO futures_wallets(user_id,available,locked) VALUES(?,?,?) ON DUPLICATE KEY UPDATE available=available+VALUES(available),locked=locked+VALUES(locked)',[$uid,$dA,$dL]);
 if(bccomp($dA,'0',8)!=0)$GLOBALS['JB'][]=['U'.$uid.':FA','USDT',$dA];
 if(bccomp($dL,'0',8)!=0)$GLOBALS['JB'][]=['U'.$uid.':FL','USDT',$dL];
}
function fclr($amt){$GLOBALS['JB'][]=['FUT:CLR','USDT',bcadd((string)$amt,'0',8)];}

function calc_liq_price($side,$entry,$margin,$qty,$mmr,$liqFeeRate,$pd){
 if(bccomp($qty,'0',8)<=0)return '0';
 $r=bcadd((string)$mmr,(string)$liqFeeRate,8);
 $notional=bcmul($entry,$qty,8);
 if($side==='long'){
  $num=bcsub($notional,$margin,8);
  $den=bcmul($qty,bcsub('1',$r,8),8);
  if(bccomp($den,'0',8)<=0||bccomp($num,'0',8)<=0)return '0';
  return bcadd(bcdiv($num,$den,8),'0',$pd);
 }
 $num=bcadd($notional,$margin,8);
 $den=bcmul($qty,bcadd('1',$r,8),8);
 if(bccomp($den,'0',8)<=0)return '0';
 return bcadd(bcdiv($num,$den,8),'0',$pd);
}

function futures_transfer($uid,$dir,$amt){
 $amt=dec($amt,'Montant');
 if(decs($amt)>8||bccomp($amt,'0',8)<=0)throw new Exception('Montant invalide');
 return tx(function()use($uid,$dir,$amt){
  if($dir==='to_futures'){
   $r=q('SELECT available FROM balances WHERE user_id=? AND asset="USDT" FOR UPDATE',[$uid])->fetch();
   if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Solde Spot USDT insuffisant');
   bal($uid,'USDT',bcsub('0',$amt,8));
   fbal($uid,$amt);
   jr_flush('fut_xfer_in',(string)$uid);
   audit($uid,'fut_to_futures',$amt.' USDT');
  }elseif($dir==='to_spot'){
   $r=q('SELECT available FROM futures_wallets WHERE user_id=? FOR UPDATE',[$uid])->fetch();
   if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Solde disponible Futures USDT insuffisant');
   fbal($uid,bcsub('0',$amt,8));
   bal($uid,'USDT',$amt);
   jr_flush('fut_xfer_out',(string)$uid);
   audit($uid,'fut_to_spot',$amt.' USDT');
  }else{
   throw new Exception('Direction de transfert invalide');
  }
  return ['ok'=>1];
 });
}

function futures_vault_fund($by,$source,$amt){
 $amt=dec($amt,'Montant');
 if(decs($amt)>8||bccomp($amt,'0',8)<=0)throw new Exception('Montant invalide');
 return tx(function()use($by,$source,$amt){
  $v=futures_vault_acct();$tr=treasury();
  if($source==='treasury'){
   $r=q('SELECT available FROM balances WHERE user_id=? AND asset="USDT" FOR UPDATE',[$tr])->fetch();
   if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Solde trésorerie USDT insuffisant');
   bal($tr,'USDT',bcsub('0',$amt,8));fbal($v,$amt);
  }elseif($source==='to_admin'){
   $r=q('SELECT available FROM futures_wallets WHERE user_id=? FOR UPDATE',[$v])->fetch();
   if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Solde du coffre Futures insuffisant');
   fbal($v,bcsub('0',$amt,8));bal($by,'USDT',$amt);
  }else{
   $r=q('SELECT available FROM balances WHERE user_id=? AND asset="USDT" FOR UPDATE',[$by])->fetch();
   if(!$r||bccomp($r['available'],$amt,8)<0)throw new Exception('Votre solde Spot USDT est insuffisant');
   bal($by,'USDT',bcsub('0',$amt,8));fbal($v,$amt);
  }
  jr_flush('fut_vault_xfer',$source);
  audit($by,'fut_vault_xfer',"$source $amt USDT");
 });
}

function futures_place($uid,$cid,$side,$type,$price,$qty,$lev,$tp=null,$sl=null,$reduceOnly=false){
 return tx(function()use($uid,$cid,$side,$type,$price,$qty,$lev,$tp,$sl,$reduceOnly){
  $fcfg=futures_settings();
  if(!$fcfg['enabled'])throw new Exception('Le trading Futures est temporairement désactivé.');
  $ct=q('SELECT * FROM futures_contracts WHERE id=? AND active=1',[$cid])->fetch();
  if(!$ct)throw new Exception('Contrat perpétuel inconnu');
  if(!in_array($side,['buy','sell'],true)||!in_array($type,['limit','market'],true))throw new Exception('Ordre Futures invalide');

  $isSys=in_array((q('SELECT role FROM users WHERE id=?',[$uid])->fetch()['role']??''),['bot'],true);
  $pd=(int)$ct['price_dec'];$qd=(int)$ct['qty_dec'];
  $maxL=min($fcfg['max_leverage'],(int)$ct['max_leverage']);
  $lev=(int)$lev;
  if($lev<1||$lev>$maxL)throw new Exception("Levier invalide (autorisé : 1x à {$maxL}x)");

  $qty=dec($qty,'Quantité');
  if(decs($qty)>$qd)throw new Exception('Quantité : '.$qd.' décimale(s) maximum');
  if(bccomp($qty,$ct['min_qty'],8)<0)throw new Exception('Quantité minimale : '.n($ct['min_qty']).' '.$ct['base']);

  $opp=$side==='buy'?'sell':'buy';
  $best=q('SELECT '.($side==='buy'?'MIN':'MAX').'(price) p FROM futures_orders WHERE contract_id=? AND side=? AND status="open" AND user_id<>?',[$cid,$opp,$uid])->fetch()['p'];

  // En mode Vault, si aucune liquidite suffisante n'est dans le carnet, fournir une offre du coffre au Mark Price
  if(!$isSys&&$fcfg['mode']==='vault'&&bccomp((string)$ct['mark_price'],'0',8)>0){
   futures_vault_provide($cid,$ct,$opp,$qty,$lev,$fcfg);
   $best=q('SELECT '.($side==='buy'?'MIN':'MAX').'(price) p FROM futures_orders WHERE contract_id=? AND side=? AND status="open" AND user_id<>?',[$cid,$opp,$uid])->fetch()['p'];
  }

  if($type==='market'){
   if(!$best)throw new Exception('Pas de liquidité dans le carnet Futures pour le moment');
   $price=$side==='buy'?bcmul($best,'1.05',$pd):'0.00000001';
   $ref=$best;
  }else{
   $price=dec($price,'Prix');
   if(decs($price)>$pd)throw new Exception('Prix : '.$pd.' décimale(s) maximum');
   if(bccomp($price,'0',8)<=0)throw new Exception('Prix invalide');
   $ref=$price;
   if(!$isSys&&bccomp((string)$ct['mark_price'],'0',8)>0&&bccomp(setting('price_band','10'),'0',2)>0){
    $bd=bcdiv(setting('price_band','10'),'100',6);
    $lo=bcmul($ct['mark_price'],bcsub('1',$bd,6),8);
    $hi=bcmul($ct['mark_price'],bcadd('1',$bd,6),8);
    if(bccomp($price,$lo,8)<0||bccomp($price,$hi,8)>0){
     throw new Exception('Prix hors limites (écart max '.setting('price_band','10').'% du Mark Price '.n($ct['mark_price']).')');
    }
   }
  }

  $tpVal=null;$slVal=null;
  if($tp!==null&&$tp!==''){$tpVal=dec($tp,'Take Profit');if(decs($tpVal)>$pd||bccomp($tpVal,'0',8)<=0)throw new Exception('Take Profit invalide');}
  if($sl!==null&&$sl!==''){$slVal=dec($sl,'Stop Loss');if(decs($slVal)>$pd||bccomp($slVal,'0',8)<=0)throw new Exception('Stop Loss invalide');}

  // Position ouverte existante
  $pos=q('SELECT * FROM futures_positions WHERE user_id=? AND contract_id=? AND status="open" FOR UPDATE',[$uid,$cid])->fetch();
  $oppPosQty='0';
  if($pos&&((($side==='buy'&&$pos['side']==='short')||($side==='sell'&&$pos['side']==='long')))){
   $oppPosQty=$pos['qty'];
  }

  if($reduceOnly){
   if(bccomp($oppPosQty,'0',8)<=0)throw new Exception('Aucune position opposée à réduire');
   $openRo=q('SELECT COALESCE(SUM(qty-filled),0) s FROM futures_orders WHERE user_id=? AND contract_id=? AND side=? AND status="open" AND reduce_only=1',[$uid,$cid,$side])->fetch()['s'];
   if(bccomp(bcadd((string)$openRo,$qty,8),$oppPosQty,8)>0){
    throw new Exception('Quantité supérieure à votre position ouverte ('.n($oppPosQty).')');
   }
   $resMargin='0';$resFee='0';
  }else{
   $openQty=bccomp($qty,$oppPosQty,8)>0?bcsub($qty,$oppPosQty,8):'0';
   $openNotional=bcmul($ref,$openQty,8);
   $fullNotional=bcmul($ref,$qty,8);
   $resMargin=bccomp($openNotional,'0',8)>0?bcdiv($openNotional,(string)$lev,8):'0';
   $resFee=bcmul($fullNotional,(string)$fcfg['fee_taker'],8);
   $need=bcadd($resMargin,$resFee,8);
   if(bccomp($need,'0',8)>0){
    $w=q('SELECT available FROM futures_wallets WHERE user_id=? FOR UPDATE',[$uid])->fetch();
    if(!$w||bccomp($w['available'],$need,8)<0){
     throw new Exception('Marge Futures USDT insuffisante (requis : '.n($need,2).' USDT)');
    }
    fbal($uid,bcsub('0',$need,8),$need);
   }
  }

  q('INSERT INTO futures_orders(user_id,contract_id,side,reduce_only,type,price,qty,leverage,reserved_margin,reserved_fee,tp_price,sl_price,status) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,"open")',
   [$uid,$cid,$side,$reduceOnly?1:0,$type,$price,$qty,$lev,$resMargin,$resFee,$tpVal,$slVal]);
  $oid=(int)db()->lastInsertId();
  jr_flush('fut_order_lock',(string)$oid);

  futures_match($oid);
  return $oid;
 });
}

function futures_vault_provide($cid,$ct,$bookSide,$qty,$lev,$fcfg){
 $vId=futures_vault_acct();
 // Verifier la marge disponible dans le coffre avant de poster une offre reelle
 $w=q('SELECT available FROM futures_wallets WHERE user_id=? FOR UPDATE',[$vId])->fetch();
 if(!$w||bccomp($w['available'],'1',8)<0)return;
 $px=bcadd((string)$ct['mark_price'],'0',(int)$ct['price_dec']);
 $notional=bcmul($px,$qty,8);
 // Le coffre bloque 100% de la couverture pour pouvoir honorer jusqu'a 100% de gain
 $needMargin=bcdiv($notional,(string)$lev,8);
 $needFee=bcmul($notional,(string)$fcfg['fee_maker'],8);
 $totalNeed=bcadd($needMargin,$needFee,8);
 if(bccomp($w['available'],$totalNeed,8)<0)return;

 // Retirer d'anciennes offres vault inutilisees sur ce contrat/cote
 futures_clear_sys_orders($vId,$cid,$bookSide);
 fbal($vId,bcsub('0',$totalNeed,8),$totalNeed);
 q('INSERT INTO futures_orders(user_id,contract_id,side,reduce_only,type,price,qty,leverage,reserved_margin,reserved_fee,status) VALUES(?,?,?,0,"limit",?,?,?,?,?,"open")',
  [$vId,$cid,$bookSide,$px,$qty,$lev,$needMargin,$needFee]);
 jr_flush('fut_vault_quote',(string)$cid);
}

function futures_clear_sys_orders($sysUid,$cid=null,$side=null){
 $sql='SELECT * FROM futures_orders WHERE user_id=? AND status="open"';$pa=[$sysUid];
 if($cid!==null){$sql.=' AND contract_id=?';$pa[]=$cid;}
 if($side!==null){$sql.=' AND side=?';$pa[]=$side;}
 $rows=q($sql.' FOR UPDATE',$pa)->fetchAll();
 if(!$rows)return;
 $rel='0';
 foreach($rows as $o){
  $rem=bcsub($o['qty'],$o['filled'],8);
  $ratio=bccomp($o['qty'],'0',8)>0?bcdiv($rem,$o['qty'],8):'0';
  $rM=bcmul($o['reserved_margin'],$ratio,8);
  $rF=bcmul($o['reserved_fee'],$ratio,8);
  $rel=bcadd($rel,bcadd($rM,$rF,8),8);
  q('UPDATE futures_orders SET status="cancelled",reserved_margin=0,reserved_fee=0 WHERE id=?',[$o['id']]);
 }
 if(bccomp($rel,'0',8)>0)fbal($sysUid,$rel,bcsub('0',$rel,8));
}

function futures_match($oid){
 $o=q('SELECT * FROM futures_orders WHERE id=? FOR UPDATE',[$oid])->fetch();
 if(!$o||$o['status']!=='open')return;
 $ct=q('SELECT * FROM futures_contracts WHERE id=?',[$o['contract_id']])->fetch();
 $fcfg=futures_settings();
 $cid=(int)$o['contract_id'];$buy=$o['side']==='buy';$opp=$buy?'sell':'buy';
 $rem=bcsub($o['qty'],$o['filled'],8);$filled=$o['filled'];
 $tr=treasury();

 while(bccomp($rem,'0',8)>0){
  $m=q('SELECT * FROM futures_orders WHERE contract_id=? AND side=? AND status="open" AND user_id<>? AND price'.($buy?'<=':'>=').CAST.' ORDER BY price '.($buy?'ASC':'DESC').',id ASC LIMIT 1 FOR UPDATE',
   [$cid,$opp,$o['user_id'],$o['price']])->fetch();
  if(!$m)break;

  $av=bcsub($m['qty'],$m['filled'],8);
  $f=bccomp($rem,$av,8)<0?$rem:$av;
  $tp=$m['price'];
  $notional=bcmul($tp,$f,8);

  if($buy){
   $bOrd=$o;$sOrd=$m;
   $feeB=bcmul($notional,(string)$fcfg['fee_taker'],8);
   $feeS=bcmul($notional,(string)$fcfg['fee_maker'],8);
  }else{
   $bOrd=$m;$sOrd=$o;
   $feeB=bcmul($notional,(string)$fcfg['fee_maker'],8);
   $feeS=bcmul($notional,(string)$fcfg['fee_taker'],8);
  }

  $nf=bcadd($m['filled'],$f,8);
  q('UPDATE futures_orders SET filled=?,status=? WHERE id=?',[$nf,bccomp($nf,$m['qty'],8)>=0?'filled':'open',$m['id']]);

  q('INSERT INTO futures_trades(contract_id,buy_order,sell_order,buyer_id,seller_id,price,qty,fee_buyer,fee_seller,taker_side) VALUES(?,?,?,?,?,?,?,?,?,?)',
   [$cid,$bOrd['id'],$sOrd['id'],$bOrd['user_id'],$sOrd['user_id'],$tp,$f,$feeB,$feeS,$o['side']]);
  $tid=(int)db()->lastInsertId();

  futures_apply_fill((int)$bOrd['user_id'],'long',$f,$tp,$bOrd,$feeB,$ct,$fcfg,$tr);
  futures_apply_fill((int)$sOrd['user_id'],'short',$f,$tp,$sOrd,$feeS,$ct,$fcfg,$tr);

  // Enregistrer les frais clients (hors bots) dans la table fees pour les stats Admin
  $bBot=(q('SELECT role FROM users WHERE id=?',[$bOrd['user_id']])->fetch()['role']??'')==='bot';
  $sBot=(q('SELECT role FROM users WHERE id=?',[$sOrd['user_id']])->fetch()['role']??'')==='bot';
  if(!$bBot&&bccomp($feeB,'0',8)>0)q('INSERT INTO fees(trade_id,user_id,asset,amount,usdt_value,role) VALUES(?,?,?,?,?,?)',[$tid,$bOrd['user_id'],'USDT',$feeB,$feeB,$buy?'taker':'maker']);
  if(!$sBot&&bccomp($feeS,'0',8)>0)q('INSERT INTO fees(trade_id,user_id,asset,amount,usdt_value,role) VALUES(?,?,?,?,?,?)',[$tid,$sOrd['user_id'],'USDT',$feeS,$feeS,$buy?'maker':'taker']);

  jr_flush('fut_trade',(string)$tid);
  $rem=bcsub($rem,$f,8);$filled=bcadd($filled,$f,8);
 }

 // Recharger l'ordre courant pour verifier ses reserves restantes
 $cur=q('SELECT * FROM futures_orders WHERE id=? FOR UPDATE',[$oid])->fetch();
 if(bccomp($rem,'0',8)<=0){
  q('UPDATE futures_orders SET filled=?,status="filled",reserved_margin=0,reserved_fee=0 WHERE id=?',[$cur['qty'],$oid]);
 }elseif($cur['type']==='market'){
  // Annuler le reliquat non execute d'un ordre Market et liberer ses reserves
  $rel=bcadd((string)$cur['reserved_margin'],(string)$cur['reserved_fee'],8);
  if(bccomp($rel,'0',8)>0){
   fbal((int)$cur['user_id'],$rel,bcsub('0',$rel,8));
   jr_flush('fut_order_rel',(string)$oid);
  }
  q('UPDATE futures_orders SET filled=?,status="cancelled",reserved_margin=0,reserved_fee=0 WHERE id=?',[$filled,$oid]);
 }else{
  q('UPDATE futures_orders SET filled=? WHERE id=?',[$filled,$oid]);
 }
}

function futures_consume_order_reserve($ord,$sliceQty){
 $totalQty=(string)$ord['qty'];
 $ratio=bccomp($totalQty,'0',8)>0?bcdiv($sliceQty,$totalQty,8):'0';
 $takeM=bcmul((string)$ord['reserved_margin'],$ratio,8);
 $takeF=bcmul((string)$ord['reserved_fee'],$ratio,8);
 if(bccomp($takeM,(string)$ord['reserved_margin'],8)>0)$takeM=(string)$ord['reserved_margin'];
 if(bccomp($takeF,(string)$ord['reserved_fee'],8)>0)$takeF=(string)$ord['reserved_fee'];
 q('UPDATE futures_orders SET reserved_margin=GREATEST(0,reserved_margin-?),reserved_fee=GREATEST(0,reserved_fee-?) WHERE id=?',[$takeM,$takeF,$ord['id']]);
 return [$takeM,$takeF];
}

function futures_apply_fill($uid,$fillSide,$f,$tp,$ord,$fee,$ct,$fcfg,$tr){
 $cid=(int)$ct['id'];
 $pd=(int)$ct['price_dec'];
 $mmr=$ct['maint_margin_rate'];
 $liqRate=$fcfg['fee_liq'];
 [$resM,$resF]=futures_consume_order_reserve($ord,$f);
 $availReserve=bcadd($resM,$resF,8);

 $pos=q('SELECT * FROM futures_positions WHERE user_id=? AND contract_id=? AND status="open" FOR UPDATE',[$uid,$cid])->fetch();

 // Cas 1 : aucune position ouverte -> ouverture
 if(!$pos){
  $needMargin=bcdiv(bcmul($tp,$f,8),(string)$ord['leverage'],8);
  $used=bcadd($needMargin,$fee,8);
  if(bccomp($availReserve,$used,8)>=0){
   $refund=bcsub($availReserve,$used,8);
   if(bccomp($refund,'0',8)>0)fbal($uid,$refund,bcsub('0',$refund,8));
  }else{
   $extra=bcsub($used,$availReserve,8);
   fbal($uid,bcsub('0',$extra,8),$extra);
  }
  if(bccomp($fee,'0',8)>0){
   fbal($uid,'0',bcsub('0',$fee,8));
   bal($tr,'USDT',$fee);
  }
  $liq=calc_liq_price($fillSide,$tp,$needMargin,$f,$mmr,$liqRate,$pd);
  q('INSERT INTO futures_positions(user_id,contract_id,side,qty,entry_price,leverage,margin,liq_price,tp_price,sl_price,status) VALUES(?,?,?,?,?,?,?,?,?,?,"open")',
   [$uid,$cid,$fillSide,$f,$tp,$ord['leverage'],$needMargin,$liq,$ord['tp_price'],$ord['sl_price']]);
  return;
 }

 // Cas 2 : meme sens -> augmentation de la position + moyenne du prix d'entree
 if($pos['side']===$fillSide){
  $needMargin=bcdiv(bcmul($tp,$f,8),(string)$ord['leverage'],8);
  $used=bcadd($needMargin,$fee,8);
  if(bccomp($availReserve,$used,8)>=0){
   $refund=bcsub($availReserve,$used,8);
   if(bccomp($refund,'0',8)>0)fbal($uid,$refund,bcsub('0',$refund,8));
  }else{
   $extra=bcsub($used,$availReserve,8);
   fbal($uid,bcsub('0',$extra,8),$extra);
  }
  if(bccomp($fee,'0',8)>0){
   fbal($uid,'0',bcsub('0',$fee,8));
   bal($tr,'USDT',$fee);
  }
  $newQty=bcadd($pos['qty'],$f,8);
  $newEntry=bcdiv(bcadd(bcmul($pos['entry_price'],$pos['qty'],8),bcmul($tp,$f,8),8),$newQty,$pd);
  $newMargin=bcadd($pos['margin'],$needMargin,8);
  $liq=calc_liq_price($fillSide,$newEntry,$newMargin,$newQty,$mmr,$liqRate,$pd);
  $tpP=$ord['tp_price']??$pos['tp_price'];$slP=$ord['sl_price']??$pos['sl_price'];
  q('UPDATE futures_positions SET qty=?,entry_price=?,margin=?,liq_price=?,tp_price=?,sl_price=? WHERE id=?',
   [$newQty,$newEntry,$newMargin,$liq,$tpP,$slP,$pos['id']]);
  return;
 }

 // Cas 3 : sens oppose -> reduction ou fermeture + eventuel retournement
 $closeQty=bccomp($f,$pos['qty'],8)<0?$f:$pos['qty'];
 $ratio=bcdiv($closeQty,$pos['qty'],8);
 $relMargin=bccomp($closeQty,$pos['qty'],8)>=0?$pos['margin']:bcmul($pos['margin'],$ratio,8);
 $pnl=$pos['side']==='long'?bcmul(bcsub($tp,$pos['entry_price'],8),$closeQty,8):bcmul(bcsub($pos['entry_price'],$tp,8),$closeQty,8);
 $closeFee=bcmul(bcmul($tp,$closeQty,8),(string)($ord['type']==='market'?$fcfg['fee_taker']:$fcfg['fee_maker']),8);
 if(bccomp($fee,'0',8)>0)$closeFee=$fee; // utiliser les frais exacts du match sur la tranche fermee

 // En cas de cloture partielle/totale, les reserves proportionnelles inutilisees sur la tranche fermee sont liberees
 if(bccomp($availReserve,'0',8)>0){
  $closeRatio=bcdiv($closeQty,$f,8);
  $relResClose=bcmul($availReserve,$closeRatio,8);
  if(bccomp($relResClose,'0',8)>0)fbal($uid,$relResClose,bcsub('0',$relResClose,8));
  $availReserve=bcsub($availReserve,$relResClose,8);
 }

 $equityAfter=bcsub(bcadd($relMargin,$pnl,8),$closeFee,8);
 fbal($uid,'0',bcsub('0',$relMargin,8));
 fclr(bcsub('0',$pnl,8));
 if(bccomp($closeFee,'0',8)>0)bal($tr,'USDT',$closeFee);

 if(bccomp($equityAfter,'0',8)>=0){
  if(bccomp($equityAfter,'0',8)>0)fbal($uid,$equityAfter);
 }else{
  // Deficit couvert par le Fonds d'assurance (ou ajuste si insuffisant)
  $deficit=bcsub('0',$equityAfter,8);
  $ins=futures_insurance_acct();
  $insBal=q('SELECT available FROM balances WHERE user_id=? AND asset="USDT" FOR UPDATE',[$ins])->fetch()['available']??'0';
  if(bccomp($insBal,$deficit,8)>=0){
   bal($ins,'USDT',bcsub('0',$deficit,8));
  }else{
   // Couverture maximale par le fonds disponible
   if(bccomp($insBal,'0',8)>0)bal($ins,'USDT',bcsub('0',$insBal,8));
   $remDef=bcsub($deficit,$insBal,8);
   fclr(bcsub('0',$remDef,8));
  }
 }

 q('INSERT INTO futures_history(user_id,contract_id,side,qty,entry_price,exit_price,leverage,pnl,fee,reason) VALUES(?,?,?,?,?,?,?,?,?,"close")',
  [$uid,$cid,$pos['side'],$closeQty,$pos['entry_price'],$tp,$pos['leverage'],$pnl,$closeFee]);

 if(bccomp($closeQty,$pos['qty'],8)>=0){
  q('UPDATE futures_positions SET qty=0,margin=0,realized_pnl=realized_pnl+?,status="closed",closed_at=NOW() WHERE id=?',[$pnl,$pos['id']]);
 }else{
  $remQ=bcsub($pos['qty'],$closeQty,8);
  $remM=bcsub($pos['margin'],$relMargin,8);
  $liq=calc_liq_price($pos['side'],$pos['entry_price'],$remM,$remQ,$mmr,$liqRate,$pd);
  q('UPDATE futures_positions SET qty=?,margin=?,liq_price=?,realized_pnl=realized_pnl+? WHERE id=?',[$remQ,$remM,$liq,$pnl,$pos['id']]);
 }

 // Retournement si f > closeQty
 $flipQty=bcsub($f,$closeQty,8);
 if(bccomp($flipQty,'0',8)>0){
  $needMargin=bcdiv(bcmul($tp,$flipQty,8),(string)$ord['leverage'],8);
  if(bccomp($availReserve,$needMargin,8)>=0){
   $refund=bcsub($availReserve,$needMargin,8);
   if(bccomp($refund,'0',8)>0)fbal($uid,$refund,bcsub('0',$refund,8));
  }else{
   $extra=bcsub($needMargin,$availReserve,8);
   fbal($uid,bcsub('0',$extra,8),$extra);
  }
  $liq=calc_liq_price($fillSide,$tp,$needMargin,$flipQty,$mmr,$liqRate,$pd);
  q('INSERT INTO futures_positions(user_id,contract_id,side,qty,entry_price,leverage,margin,liq_price,tp_price,sl_price,status) VALUES(?,?,?,?,?,?,?,?,?,?,"open")',
   [$uid,$cid,$fillSide,$flipQty,$tp,$ord['leverage'],$needMargin,$liq,$ord['tp_price'],$ord['sl_price']]);
 }
}

function futures_cancel($uid,$oid){
 return tx(function()use($uid,$oid){
  $o=q('SELECT * FROM futures_orders WHERE id=? AND user_id=? AND status="open" FOR UPDATE',[$oid,$uid])->fetch();
  if(!$o)throw new Exception('Ordre Futures introuvable ou déjà clos');
  $rel=bcadd((string)$o['reserved_margin'],(string)$o['reserved_fee'],8);
  if(bccomp($rel,'0',8)>0)fbal($uid,$rel,bcsub('0',$rel,8));
  q('UPDATE futures_orders SET status="cancelled",reserved_margin=0,reserved_fee=0 WHERE id=?',[$oid]);
  jr_flush('fut_cancel',(string)$oid);
  return ['ok'=>1];
 });
}

function futures_close_position($uid,$posId){
 $p=q('SELECT * FROM futures_positions WHERE id=? AND user_id=? AND status="open"',[$posId,$uid])->fetch();
 if(!$p)throw new Exception('Position introuvable ou déjà fermée');
 $closeSide=$p['side']==='long'?'sell':'buy';
 return futures_place($uid,(int)$p['contract_id'],$closeSide,'market','0',$p['qty'],(int)$p['leverage'],null,null,true);
}

function futures_set_tpsl($uid,$posId,$tp,$sl){
 $p=q('SELECT p.*,c.price_dec FROM futures_positions p JOIN futures_contracts c ON c.id=p.contract_id WHERE p.id=? AND p.user_id=? AND p.status="open"',[$posId,$uid])->fetch();
 if(!$p)throw new Exception('Position introuvable');
 $pd=(int)$p['price_dec'];
 $tpV=($tp!==null&&$tp!=='')?dec($tp,'Take Profit'):null;
 $slV=($sl!==null&&$sl!=='')?dec($sl,'Stop Loss'):null;
 if($tpV!==null&&(decs($tpV)>$pd||bccomp($tpV,'0',8)<=0))throw new Exception('Take Profit invalide');
 if($slV!==null&&(decs($slV)>$pd||bccomp($slV,'0',8)<=0))throw new Exception('Stop Loss invalide');
 q('UPDATE futures_positions SET tp_price=?,sl_price=? WHERE id=?',[$tpV,$slV,$posId]);
 return ['ok'=>1];
}

function futures_liquidate_pos($posId,$markPrice,$fcfg){
 return tx(function()use($posId,$markPrice,$fcfg){
  $pos=q('SELECT p.*,c.symbol FROM futures_positions p JOIN futures_contracts c ON c.id=p.contract_id WHERE p.id=? AND p.status="open" FOR UPDATE',[$posId])->fetch();
  if(!$pos)return;
  $pnl=$pos['side']==='long'?bcmul(bcsub($markPrice,$pos['entry_price'],8),$pos['qty'],8):bcmul(bcsub($pos['entry_price'],$markPrice,8),$pos['qty'],8);
  $notional=bcmul($markPrice,$pos['qty'],8);
  $liqFee=bcmul($notional,(string)$fcfg['fee_liq'],8);
  $residual=bcadd($pos['margin'],$pnl,8);
  $ins=futures_insurance_acct();

  // Annuler d'abord les ordres reduce_only ouverts de cet utilisateur sur ce contrat
  foreach(q('SELECT id FROM futures_orders WHERE user_id=? AND contract_id=? AND status="open" AND reduce_only=1 FOR UPDATE',[$pos['user_id'],$pos['contract_id']])->fetchAll() as $ro){
   q('UPDATE futures_orders SET status="cancelled" WHERE id=?',[$ro['id']]);
  }

  fbal((int)$pos['user_id'],'0',bcsub('0',$pos['margin'],8));
  fclr(bcsub('0',$pnl,8));
  if(bccomp($residual,'0',8)>0){
   bal($ins,'USDT',$residual);
  }elseif(bccomp($residual,'0',8)<0){
   $def=bcsub('0',$residual,8);
   $insBal=q('SELECT available FROM balances WHERE user_id=? AND asset="USDT" FOR UPDATE',[$ins])->fetch()['available']??'0';
   if(bccomp($insBal,$def,8)>=0){
    bal($ins,'USDT',bcsub('0',$def,8));
   }else{
    if(bccomp($insBal,'0',8)>0)bal($ins,'USDT',bcsub('0',$insBal,8));
    fclr(bcsub('0',bcsub($def,$insBal,8),8));
   }
  }

  q('UPDATE futures_positions SET qty=0,margin=0,realized_pnl=realized_pnl+?,status="liquidated",closed_at=NOW() WHERE id=?',[$pnl,$posId]);
  q('INSERT INTO futures_history(user_id,contract_id,side,qty,entry_price,exit_price,leverage,pnl,fee,reason) VALUES(?,?,?,?,?,?,?,?,?,"liquidation")',
   [$pos['user_id'],$pos['contract_id'],$pos['side'],$pos['qty'],$pos['entry_price'],$markPrice,$pos['leverage'],bcsub('0',$pos['margin'],8),$liqFee]);
  jr_flush('fut_liq',(string)$posId);
  audit($pos['user_id'],'fut_liquidation',"{$pos['symbol']} {$pos['side']} qty={$pos['qty']} mark=$markPrice margin_perdue={$pos['margin']}");
 });
}

function futures_sync($cid,$force=false){
 $f=sys_get_temp_dir()."/cotonex_fut_sync_$cid";
 if(!$force&&file_exists($f)&&time()-filemtime($f)<4)return;
 touch($f);

 $ct=q('SELECT * FROM futures_contracts WHERE id=? AND active=1',[$cid])->fetch();
 if(!$ct)return;
 $pd=(int)$ct['price_dec'];$qd=(int)$ct['qty_dec'];
 $real=real_prices();
 $mark=isset($real[$ct['symbol']])?bcadd($real[$ct['symbol']],'0',$pd):$ct['mark_price'];
 if(bccomp($mark,'0',8)<=0)return;
 q('UPDATE futures_contracts SET mark_price=? WHERE id=?',[$mark,$cid]);

 $fcfg=futures_settings();

 // 1. Liquidations automatiques au Mark Price
 $liqs=q('SELECT id FROM futures_positions WHERE contract_id=? AND status="open" AND ((side="long" AND liq_price>='.CAST.') OR (side="short" AND liq_price<='.CAST.'))',[$cid,$mark,$mark])->fetchAll();
 foreach($liqs as $lq){
  try{futures_liquidate_pos((int)$lq['id'],$mark,$fcfg);}catch(Throwable $e){}
 }

 // 2. Declenchement TP / SL
 $tpsls=q('SELECT id,user_id,side,qty,leverage,tp_price,sl_price FROM futures_positions WHERE contract_id=? AND status="open" AND (tp_price IS NOT NULL OR sl_price IS NOT NULL)',[$cid])->fetchAll();
 foreach($tpsls as $p){
  $hitTp=$p['tp_price']!==null&&($p['side']==='long'?bccomp($mark,$p['tp_price'],8)>=0:bccomp($mark,$p['tp_price'],8)<=0);
  $hitSl=$p['sl_price']!==null&&($p['side']==='long'?bccomp($mark,$p['sl_price'],8)<=0:bccomp($mark,$p['sl_price'],8)>=0);
  if($hitTp||$hitSl){
   try{futures_place((int)$p['user_id'],$cid,$p['side']==='long'?'sell':'buy','market','0',$p['qty'],(int)$p['leverage'],null,null,true);}catch(Throwable $e){}
  }
 }

 // 3. Funding Rate toutes les 8 heures
 if($ct['next_funding_at']&&strtotime($ct['next_funding_at'])<=time()){
  try{
   tx(function()use($ct,$mark){
    $fr=$ct['funding_rate'];
    $openPos=q('SELECT * FROM futures_positions WHERE contract_id=? AND status="open" FOR UPDATE',[$ct['id']])->fetchAll();
    foreach($openPos as $p){
     $notional=bcmul($mark,$p['qty'],8);
     $pay=bcmul($notional,$fr,8);
     if(bccomp($pay,'0',8)<=0)continue;
     if($p['side']==='long'){
      // Longs paient
      $w=q('SELECT available FROM futures_wallets WHERE user_id=? FOR UPDATE',[$p['user_id']])->fetch();
      if($w&&bccomp($w['available'],$pay,8)>=0){
       fbal($p['user_id'],bcsub('0',$pay,8));fclr($pay);
      }elseif(bccomp($p['margin'],$pay,8)>0){
       fbal($p['user_id'],'0',bcsub('0',$pay,8));fclr($pay);
       q('UPDATE futures_positions SET margin=margin-? WHERE id=?',[$pay,$p['id']]);
      }else continue;
      q('INSERT INTO futures_history(user_id,contract_id,side,qty,entry_price,exit_price,leverage,pnl,fee,reason) VALUES(?,?,?,?,?,?,?,?,0,"funding")',
       [$p['user_id'],$ct['id'],$p['side'],$p['qty'],$p['entry_price'],$mark,$p['leverage'],bcsub('0',$pay,8)]);
     }else{
      // Shorts recoivent
      fbal($p['user_id'],$pay);fclr(bcsub('0',$pay,8));
      q('INSERT INTO futures_history(user_id,contract_id,side,qty,entry_price,exit_price,leverage,pnl,fee,reason) VALUES(?,?,?,?,?,?,?,?,0,"funding")',
       [$p['user_id'],$ct['id'],$p['side'],$p['qty'],$p['entry_price'],$mark,$p['leverage'],$pay]);
     }
    }
    q('UPDATE futures_contracts SET next_funding_at=DATE_ADD(NOW(),INTERVAL 8 HOUR) WHERE id=?',[$ct['id']]);
    jr_flush('fut_funding',(string)$ct['id']);
   });
  }catch(Throwable $e){}
 }

 // 4. Bot de test Testnet uniquement (verrouille sur Mainnet)
 if(!$fcfg['testnet_bot']){
  $fb=q('SELECT id FROM users WHERE username="futures_bot"')->fetch();
  if($fb){
   tx(function()use($fb,$cid){futures_clear_sys_orders((int)$fb['id'],$cid);jr_flush('fut_bot_clear',(string)$cid);});
  }
  return;
 }

 $botId=futures_bot_acct();
 tx(function()use($botId,$cid,$ct,$mark,$pd,$qd){
  futures_clear_sys_orders($botId,$cid);
  $minq=$qd==0?'1':'0.'.str_repeat('0',$qd-1).'1';
  $rows=[];$totLock='0';
  for($i=1;$i<=10;$i++){
   $d=0.00025*pow($i,1.25);
   foreach(['buy','sell'] as $s){
    $px=bcmul($mark,number_format($s==='buy'?1-$d:1+$d,8,'.',''),$pd);
    if(bccomp($px,'0',$pd)<=0)continue;
    $qq=bcdiv(number_format(mt_rand(1500,8000),2,'.',''),$px,$qd);
    if(bccomp($qq,$minq,8)<0)$qq=$minq;
    $notional=bcmul($px,$qq,8);
    $rm=bcdiv($notional,'10',8);$rf=bcmul($notional,'0.0005',8);
    $totLock=bcadd($totLock,bcadd($rm,$rf,8),8);
    $rows[]=[$botId,$cid,$s,0,'limit',$px,$qq,10,$rm,$rf];
   }
  }
  if($rows){
   fbal($botId,bcsub('0',$totLock,8),$totLock);
   jr_flush('fut_bot_lock',(string)$cid);
   q('INSERT INTO futures_orders(user_id,contract_id,side,reduce_only,type,price,qty,leverage,reserved_margin,reserved_fee) VALUES '.implode(',',array_fill(0,count($rows),'(?,?,?,?,?,?,?,?,?,?)')),array_merge(...$rows));
  }
 });
}
