<?php
// Installation initiale de la base — BLOQUE par defaut en HTTP (securite).
// Executer en CLI : C:\xampp\php\php.exe install.php
// Ou definir ALLOW_INSTALL=true dans .env temporairement.
require 'inc/config.php';
if(PHP_SAPI!=='cli'&&!ALLOW_INSTALL){
 http_response_code(403);
 exit('Installation bloquée par sécurité. Exécutez en ligne de commande (php install.php) ou définissez ALLOW_INSTALL=true temporairement dans .env.');
}
try{
 $p=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $p->exec(file_get_contents(__DIR__.'/sql/schema.sql'));
 $msg="Base Cotonex installée (mode=".NETWORK_MODE.", TEST_MODE=".(TEST_MODE?'true':'false')."). Le premier compte créé sera administrateur.";
 echo PHP_SAPI==='cli'?$msg."\n":'<p style="font-family:sans-serif">'.htmlspecialchars($msg).' <a href="index.php">Ouvrir Cotonex</a></p>';
}catch(Throwable $e){
 echo 'Erreur : '.(PHP_SAPI==='cli'?$e->getMessage()."\n":htmlspecialchars($e->getMessage()));
}
