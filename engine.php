<?php
/* MOTEUR D'ORDRES COTONEX : processus séparé, unique exécutant de toutes les écritures financières.
   Il traite la file « commands » dans l'ordre d'arrivée (aucune concurrence, aucun blocage entre ordres),
   met à jour les prix Binance, déclenche les stops et pilote le bot si activé. Lancer : start_engine.bat */
if(PHP_SAPI!=='cli')die('À lancer en ligne de commande : php engine.php');
require __DIR__.'/inc/core.php';set_time_limit(0);ini_set('memory_limit','256M');
echo '['.date('H:i:s').'] Moteur Cotonex démarré (Ctrl+C pour arrêter)'."\n";
$watchFiles=[__FILE__,__DIR__.'/inc/core.php',__DIR__.'/inc/config.php',__DIR__.'/inc/totp.php'];
$mtimes=[];foreach($watchFiles as $wf){$mtimes[$wf]=@filemtime($wf)?:0;}
$hb=0;$k=0;$lp=0;$lc=0;$ok=0;$ko=0;
while(true){
 try{
  clearstatcache();
  foreach($watchFiles as $wf){
   if((@filemtime($wf)?:0)!==$mtimes[$wf]){
    echo '['.date('H:i:s').'] Mise à jour détectée ('.basename($wf).'), redémarrage du moteur...'."\n";
    exit(0);
   }
  }
  if(time()-$hb>=2){set_setting('engine_hb',time());$hb=time();}
  $cmds=q('SELECT id FROM commands WHERE status="new" ORDER BY id LIMIT 50')->fetchAll();
  foreach($cmds as $c){
   if(!q('UPDATE commands SET status="run" WHERE id=? AND status="new"',[$c['id']])->rowCount())continue;
   $cmd=q('SELECT * FROM commands WHERE id=?',[$c['id']])->fetch();
   try{$res=exec_cmd($cmd['user_id'],$cmd['type'],json_decode($cmd['payload'],true)?:[]);q('UPDATE commands SET status="done",result=?,done_at=NOW(3) WHERE id=?',[json_encode($res),$cmd['id']]);$ok++;}
   catch(Throwable $e){q('UPDATE commands SET status="error",result=?,done_at=NOW(3) WHERE id=?',[json_encode(['error'=>$e->getMessage()]),$cmd['id']]);$ko++;}
  }
  if(microtime(true)-$lp>=0.7){ // un marché toutes les 0,7 s : les commandes ne sont jamais bloquées longtemps
   $ids=array_column(q('SELECT id FROM pairs WHERE active=1 ORDER BY id')->fetchAll(),'id');
   if($ids){try{mm_sync($ids[$k%count($ids)],true);}catch(Throwable $e){echo '['.date('H:i:s').'] sync : '.$e->getMessage()."\n";}$k++;}
   $lp=microtime(true);}
  if(time()-$lc>=3600){q('DELETE FROM commands WHERE created_at<NOW()-INTERVAL 2 DAY AND status IN ("done","error","expired")');$lc=time();gc_collect_cycles();echo '['.date('H:i:s')."] $ok commandes traitées, $ko refusées\n";}
  if(!$cmds)usleep(30000);
 }catch(Throwable $e){echo '['.date('H:i:s').'] Erreur : '.$e->getMessage()."\n";sleep(1);db(true);}
}
