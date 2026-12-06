<?php
require 'inc/core.php';header('Content-Type: application/json');
function out($d){echo json_encode($d);exit;}
try{
 $a=$_GET['a']??'';$pid=(int)($_GET['pair']??0);$u=me();$in=[];
 if($_SERVER['REQUEST_METHOD']=='POST'){
  if(!$u)throw new Exception('Connectez-vous pour continuer');
  if(($_SERVER['HTTP_X_CSRF']??'')!==csrf())throw new Exception('Session expirée, rechargez la page');
  $in=json_decode(file_get_contents('php://input'),true)?:[];
 }
 switch($a){
  case 'tickers':out(q('SELECT p.id,p.base,p.quote,p.price_dec pd,p.last_price last,
   COALESCE((SELECT price FROM trades WHERE pair_id=p.id AND created_at>=NOW()-INTERVAL 1 DAY ORDER BY id LIMIT 1),p.last_price) open,
   (SELECT COALESCE(SUM(qty*price),0) FROM trades WHERE pair_id=p.id AND created_at>=NOW()-INTERVAL 1 DAY) vol FROM pairs p WHERE p.active=1')->fetchAll());
  case 'book':
   $st=(float)($_GET['g']??0);if(!is_finite($st)||$st<0)$st=0;
   $sel=function($s,$o,$fn)use($pid,$st){
    if($st>0){
     $step=number_format($st,8,'.','');
     return q("SELECT $fn(price/$step)*$step price,SUM(qty-filled) q FROM orders WHERE pair_id=? AND side='$s' AND status='open' GROUP BY 1 ORDER BY 1 $o LIMIT 16",[$pid])->fetchAll();
    }
    return q("SELECT price,SUM(qty-filled) q FROM orders WHERE pair_id=? AND side='$s' AND status='open' GROUP BY price ORDER BY price $o LIMIT 16",[$pid])->fetchAll();};
   out(['asks'=>$sel('sell','ASC','CEIL'),'bids'=>$sel('buy','DESC','FLOOR'),'bot'=>bot_enabled(),'engine'=>engine_online()]);
  case 'sync':if(!engine_online())mm_sync($pid);out(['ok'=>1]);
  case 'trades':out(q('SELECT price,qty,taker_side s,UNIX_TIMESTAMP(created_at) t FROM trades WHERE pair_id=? ORDER BY id DESC LIMIT 100',[$pid])->fetchAll());
  case 'networks':
   $nets=q('SELECT code,name,family,native_asset,confirmations,explorer_testnet,explorer_mainnet FROM networks WHERE active=1 ORDER BY code')->fetchAll();
   $ans=q('SELECT asset,network,is_native,contract_testnet,contract_mainnet,decimals,min_deposit,deposit_fee,min_withdraw,withdraw_fee,auto_gas,gas_updated_at,max_withdraw_auto,deposit_enabled,withdraw_enabled FROM asset_networks ORDER BY asset,network')->fetchAll();
   out(['mode'=>NETWORK_MODE,'test'=>TEST_MODE,'platform_withdraw_fee'=>FEE_WITHDRAW,'networks'=>$nets,'asset_networks'=>$ans]);
  case 'deposit_address':
   if($_SERVER['REQUEST_METHOD']!=='POST')throw new Exception('Méthode POST requise');
   $net=strtoupper(trim((string)($in['network']??'')));
   $asset=strtoupper(trim((string)($in['asset']??'')));
   $an=q('SELECT an.*,n.name net_name,n.confirmations FROM asset_networks an JOIN networks n ON n.code=an.network WHERE an.asset=? AND an.network=? AND n.active=1 AND an.deposit_enabled=1',[$asset,$net])->fetch();
   if(!$an)throw new Exception("Dépôts $asset sur le réseau $net indisponibles");
   $addr=get_or_create_deposit_address($u['id'],$net);
   out(['address'=>$addr,'network'=>$net,'net_name'=>$an['net_name'],'min_deposit'=>$an['min_deposit'],'deposit_fee'=>$an['deposit_fee']??'0','auto_gas'=>(int)($an['auto_gas']??1),'confirmations'=>(int)$an['confirmations'],'mode'=>NETWORK_MODE]);
  case 'deposits_pending':
   if(!$u)out([]);
   $rows=q('SELECT d.id,d.network,d.asset,d.txid,d.amount,d.confirmations,n.confirmations req_conf,n.family,d.status,d.created_at,n.explorer_testnet,n.explorer_mainnet FROM blockchain_deposits d JOIN networks n ON n.code=d.network WHERE d.user_id=? AND d.status IN ("seen","confirmed") ORDER BY d.id DESC LIMIT 20',[$u['id']])->fetchAll();
   foreach($rows as &$r){$r['explorer']=chain_tx_url($r,$r['txid']);unset($r['explorer_testnet'],$r['explorer_mainnet'],$r['family']);}
   out($rows);
  case 'mine':
   if(!$u)out(['bal'=>[],'open'=>[],'hist'=>[]]);
   $b=[];foreach(q('SELECT asset,available a,locked l FROM balances WHERE user_id=?',[$u['id']])->fetchAll() as $r)$b[$r['asset']]=$r;
   $sel='SELECT o.id,CONCAT(p.base,"/",p.quote) pair,o.side,o.type,o.tif,o.oco_id,o.price,o.stop_price,o.qty,o.filled,o.status,o.created_at FROM orders o JOIN pairs p ON p.id=o.pair_id WHERE o.user_id=?';
   out(['bal'=>$b,'open'=>q($sel.' AND o.status IN ("open","stop") ORDER BY o.id DESC',[$u['id']])->fetchAll(),'hist'=>q($sel.' AND o.status NOT IN ("open","stop") ORDER BY o.id DESC LIMIT 30',[$u['id']])->fetchAll()]);
  case 'mytrades':
   if(!$u)out([]);$i=$u['id'];
   out(q('SELECT t.id,CONCAT(p.base,"/",p.quote) pair,t.price,t.qty,IF(t.buyer_id=?,"buy","sell") side,IF(t.taker_side=IF(t.buyer_id=?,"buy","sell"),"taker","maker") role,IF(t.buyer_id=?,t.fee_base,t.fee_quote) fee,IF(t.buyer_id=?,p.base,p.quote) fee_asset,t.created_at FROM trades t JOIN pairs p ON p.id=t.pair_id WHERE t.buyer_id=? OR t.seller_id=? ORDER BY t.id DESC LIMIT 50',[$i,$i,$i,$i,$i,$i])->fetchAll());
  case 'place':out(submit_cmd($u['id'],'place',['pair'=>(int)($in['pair']??0),'side'=>$in['side']??'','type'=>$in['type']??'','price'=>$in['price']??'0','qty'=>$in['qty']??'','tif'=>$in['tif']??'GTC','stop'=>$in['stop']??null]));
  case 'oco':out(submit_cmd($u['id'],'oco',['pair'=>(int)($in['pair']??0),'side'=>$in['side']??'','qty'=>$in['qty']??'','price'=>$in['price']??'','stop'=>$in['stop']??'','slimit'=>$in['slimit']??'']));
  case 'cancel':out(submit_cmd($u['id'],'cancel',['id'=>(int)($in['id']??0)]));
  case 'deposit':if(!TEST_MODE)throw new Exception('Les dépôts réels sont crédités automatiquement après confirmation sur la blockchain.');out(submit_cmd($u['id'],'deposit_test',['asset'=>$in['asset']??'','amount'=>$in['amount']??'']));
  case 'withdraw':out(submit_cmd($u['id'],'withdraw',['asset'=>$in['asset']??'','network'=>$in['network']??'','amount'=>$in['amount']??'','address'=>$in['address']??'','totp'=>$in['totp']??'']));
  case 'convert_quote':
   $from=strtoupper(trim((string)($_GET['from']??$in['from']??'')));
   $to=strtoupper(trim((string)($_GET['to']??$in['to']??'')));
   $amt=trim((string)($_GET['amount']??$in['amount']??'0'));
   $qte=convert_quote($from,$to,$amt);
   out(['from'=>$qte['from'],'to'=>$qte['to'],'amount_in'=>$qte['amount_in'],'amount_out'=>$qte['amount_out'],'rate'=>$qte['rate']]);
  case 'convert':
   out(submit_cmd($u['id'],'convert',['from'=>$in['from']??'','to'=>$in['to']??'','amount'=>$in['amount']??''],25));
  case 'convert_hist':
   if(!$u)out([]);
   out(q('SELECT id,from_asset,to_asset,amount_in,amount_out,rate,status,created_at FROM conversions WHERE user_id=? ORDER BY id DESC LIMIT 30',[$u['id']])->fetchAll());
 }
 throw new Exception('Action inconnue');
}catch(Throwable $e){if(db()->inTransaction())db()->rollBack();http_response_code(400);out(['error'=>$e->getMessage()]);}
