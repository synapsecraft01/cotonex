<?php
// Migration idempotente vers Self-Custody + 2FA (ne supprime aucun compte existant).
// Executer en CLI : C:\xampp\php\php.exe upgrade.php
// Ou avec session admin / ALLOW_INSTALL=true dans .env.
require 'inc/core.php';
if(PHP_SAPI!=='cli'&&!ALLOW_INSTALL){
 $u=me();
 if(!$u||$u['role']!=='admin'){http_response_code(403);exit('Migration réservée à la CLI ou à un administrateur.');}
}
header('Content-Type: text/plain; charset=utf-8');
$st=[
 "ALTER TABLE orders ADD COLUMN held DECIMAL(36,8) DEFAULT 0",
 "ALTER TABLE orders ADD COLUMN oco_id BIGINT NULL",
 "ALTER TABLE orders ADD COLUMN oco_leg ENUM('limit','stop') NULL",
 "ALTER TABLE orders ADD KEY oco_id(oco_id)",
 "ALTER TABLE users ADD COLUMN totp_secret VARCHAR(64) NULL",
 "ALTER TABLE users ADD COLUMN totp_enabled TINYINT DEFAULT 0",
 "ALTER TABLE transactions ADD COLUMN network VARCHAR(20) NULL",
 "ALTER TABLE transactions ADD COLUMN txid VARCHAR(120) NULL",
 "ALTER TABLE transactions ADD COLUMN confirmations INT DEFAULT 0",
 "ALTER TABLE transactions ADD COLUMN error_msg VARCHAR(255) NULL",
 "ALTER TABLE transactions MODIFY COLUMN status VARCHAR(24) DEFAULT 'completed'",
 "ALTER TABLE transactions ADD KEY idx_txid(txid)",
 "ALTER TABLE commands MODIFY COLUMN type VARCHAR(24)",
 "ALTER TABLE asset_networks ADD COLUMN deposit_fee DECIMAL(36,8) DEFAULT 0 AFTER min_deposit",
 "ALTER TABLE asset_networks ADD COLUMN auto_gas TINYINT DEFAULT 1 AFTER withdraw_fee",
 "ALTER TABLE asset_networks ADD COLUMN gas_updated_at DATETIME NULL AFTER auto_gas",
 "ALTER TABLE blockchain_deposits ADD COLUMN network_fee DECIMAL(36,8) DEFAULT 0 AFTER amount",
 "ALTER TABLE blockchain_withdrawals ADD COLUMN network_fee DECIMAL(36,8) DEFAULT 0 AFTER amount_gross",
 "ALTER TABLE blockchain_withdrawals ADD COLUMN platform_fee DECIMAL(36,8) DEFAULT 0 AFTER network_fee",
 "CREATE TABLE IF NOT EXISTS settings(k VARCHAR(40) PRIMARY KEY,v VARCHAR(255))ENGINE=InnoDB",
 "CREATE TABLE IF NOT EXISTS journal(id BIGINT PRIMARY KEY,type VARCHAR(30),ref VARCHAR(40),prev_hash CHAR(64),hash CHAR(64),created_at DATETIME,KEY(type))ENGINE=InnoDB",
 "CREATE TABLE IF NOT EXISTS ledger(id BIGINT AUTO_INCREMENT PRIMARY KEY,journal_id BIGINT,account VARCHAR(30),asset VARCHAR(10),amount DECIMAL(36,8),KEY(journal_id),KEY(account,asset))ENGINE=InnoDB",
 "CREATE TABLE IF NOT EXISTS ledger_head(id TINYINT PRIMARY KEY,last_id BIGINT,last_hash CHAR(64))ENGINE=InnoDB",
 "INSERT IGNORE INTO ledger_head VALUES(1,0,REPEAT('0',64))",
 "CREATE TABLE IF NOT EXISTS commands(id BIGINT AUTO_INCREMENT PRIMARY KEY,user_id INT,type VARCHAR(24),payload TEXT,status ENUM('new','run','done','error','expired') DEFAULT 'new',result TEXT NULL,created_at DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3),done_at DATETIME(3) NULL,KEY(status,id))ENGINE=InnoDB"
];
foreach(['journal','ledger'] as $t)foreach(['update','delete'] as $a)$st[]="DROP TRIGGER IF EXISTS {$t}_no_$a";
foreach(['journal','ledger'] as $t)foreach(['update','delete'] as $a)$st[]="CREATE TRIGGER {$t}_no_$a BEFORE ".strtoupper($a)." ON $t FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Grand livre inalterable'";
// 1. Tables & donnees Self-Custody + Futures depuis sql/migration_*.sql
foreach(['migration_custody.sql','migration_futures.sql'] as $mf){
 $sql=file_get_contents(__DIR__.'/sql/'.$mf);
 foreach(array_filter(array_map('trim',explode(';',$sql))) as $stmt){
  if($stmt===''||strpos($stmt,'--')===0)continue;
  try{db()->exec($stmt);echo "OK  ".substr(preg_replace('/\s+/',' ',$stmt),0,75)."\n";}
  catch(Throwable $e){echo "ERR ".$e->getMessage()."\n";}
 }
}
// 2. Colonnes & triggers incrementaux (idempotent)
foreach($st as $s){
 try{db()->exec($s);echo "OK  ".substr($s,0,75)."\n";}
 catch(Throwable $e){
  $m=$e->getMessage();
  echo ((strpos($m,'Duplicate')!==false||strpos($m,'already exists')!==false)?"--  déjà présent : ":"ERR ($m) : ").substr($s,0,65)."\n";
 }
}
try{
 if(q('SELECT COUNT(*) c FROM journal')->fetch()['c']==0&&q('SELECT COUNT(*) c FROM balances')->fetch()['c']>0){
  ledger_opening();echo "OK  grand livre initialisé à partir des soldes existants\n";
 }else echo "OK  grand livre prêt\n";
}catch(Throwable $e){echo "ERR ouverture : ".$e->getMessage()."\n";}
echo "\nMigration Self-Custody terminée.\n";
