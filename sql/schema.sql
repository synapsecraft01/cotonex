CREATE DATABASE IF NOT EXISTS cotonex CHARACTER SET utf8mb4;
USE cotonex;
DROP TABLE IF EXISTS futures_history,futures_trades,futures_positions,futures_orders,futures_wallets,futures_contracts,conversions,blockchain_withdrawals,blockchain_deposits,deposit_addresses,asset_networks,networks,chain_state,commands,ledger,ledger_head,journal,settings,fees,audit,login_attempts,transactions,trades,orders,balances,pairs,assets,users;

CREATE TABLE users(
 id INT AUTO_INCREMENT PRIMARY KEY,
 username VARCHAR(30) UNIQUE,
 email VARCHAR(120) UNIQUE,
 pass VARCHAR(255),
 role ENUM('user','admin','bot') DEFAULT 'user',
 totp_secret VARCHAR(64) NULL,
 totp_enabled TINYINT DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)ENGINE=InnoDB;

CREATE TABLE assets(
 symbol VARCHAR(10) PRIMARY KEY,
 name VARCHAR(40)
)ENGINE=InnoDB;

CREATE TABLE pairs(
 id INT AUTO_INCREMENT PRIMARY KEY,
 base VARCHAR(10),
 quote VARCHAR(10),
 price_dec TINYINT DEFAULT 2,
 qty_dec TINYINT DEFAULT 6,
 min_notional DECIMAL(36,8) DEFAULT 5,
 last_price DECIMAL(36,8) DEFAULT 0,
 active TINYINT DEFAULT 1,
 UNIQUE(base,quote)
)ENGINE=InnoDB;

CREATE TABLE balances(
 user_id INT,
 asset VARCHAR(10),
 available DECIMAL(36,8) DEFAULT 0,
 locked DECIMAL(36,8) DEFAULT 0,
 PRIMARY KEY(user_id,asset)
)ENGINE=InnoDB;

CREATE TABLE orders(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT,
 pair_id INT,
 side ENUM('buy','sell'),
 type ENUM('limit','market','stop_limit') DEFAULT 'limit',
 tif ENUM('GTC','IOC','FOK','POST') DEFAULT 'GTC',
 price DECIMAL(36,8),
 stop_price DECIMAL(36,8) NULL,
 qty DECIMAL(36,8),
 filled DECIMAL(36,8) DEFAULT 0,
 status ENUM('open','filled','cancelled','stop') DEFAULT 'open',
 held DECIMAL(36,8) DEFAULT 0,
 oco_id BIGINT NULL,
 oco_leg ENUM('limit','stop') NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY(pair_id,side,status,price),
 KEY(user_id,status),
 KEY(oco_id)
)ENGINE=InnoDB;

CREATE TABLE trades(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 pair_id INT,
 buy_order BIGINT,
 sell_order BIGINT,
 buyer_id INT,
 seller_id INT,
 price DECIMAL(36,8),
 qty DECIMAL(36,8),
 fee_base DECIMAL(36,8) DEFAULT 0,
 fee_quote DECIMAL(36,8) DEFAULT 0,
 taker_side ENUM('buy','sell'),
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY(pair_id,id),
 KEY(buyer_id),
 KEY(seller_id)
)ENGINE=InnoDB;

CREATE TABLE fees(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 trade_id BIGINT,
 user_id INT,
 asset VARCHAR(10),
 amount DECIMAL(36,8),
 usdt_value DECIMAL(36,8),
 role ENUM('maker','taker'),
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY(created_at),
 KEY(user_id)
)ENGINE=InnoDB;

CREATE TABLE transactions(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT,
 asset VARCHAR(10),
 network VARCHAR(20) NULL,
 type ENUM('deposit','withdraw'),
 amount DECIMAL(36,8),
 fee DECIMAL(36,8) DEFAULT 0,
 address VARCHAR(120),
 txid VARCHAR(120) NULL,
 confirmations INT DEFAULT 0,
 status VARCHAR(24) DEFAULT 'completed',
 error_msg VARCHAR(255) NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY(user_id),
 KEY(txid)
)ENGINE=InnoDB;

CREATE TABLE audit(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT,
 action VARCHAR(40),
 detail VARCHAR(255),
 ip VARCHAR(45),
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)ENGINE=InnoDB;

CREATE TABLE login_attempts(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 ip VARCHAR(45),
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY(ip,created_at)
)ENGINE=InnoDB;

/* ================= SELF-CUSTODY MULTI-RESEAUX ================= */
CREATE TABLE networks(
 code VARCHAR(20) PRIMARY KEY,
 name VARCHAR(60) NOT NULL,
 family ENUM('evm','tron','utxo','sol') DEFAULT 'evm',
 native_asset VARCHAR(10) NOT NULL,
 chain_id_testnet BIGINT NOT NULL,
 chain_id_mainnet BIGINT NOT NULL,
 explorer_testnet VARCHAR(160) NOT NULL,
 explorer_mainnet VARCHAR(160) NOT NULL,
 confirmations INT DEFAULT 12,
 active TINYINT DEFAULT 1
)ENGINE=InnoDB;

CREATE TABLE asset_networks(
 asset VARCHAR(10) NOT NULL,
 network VARCHAR(20) NOT NULL,
 is_native TINYINT DEFAULT 0,
 contract_testnet VARCHAR(80) NULL,
 contract_mainnet VARCHAR(80) NULL,
 decimals TINYINT DEFAULT 18,
 min_deposit DECIMAL(36,8) DEFAULT 0.001,
 deposit_fee DECIMAL(36,8) DEFAULT 0,
 min_withdraw DECIMAL(36,8) DEFAULT 0.01,
 withdraw_fee DECIMAL(36,8) DEFAULT 0.001,
 auto_gas TINYINT DEFAULT 1,
 gas_updated_at DATETIME NULL,
 max_withdraw_auto DECIMAL(36,8) DEFAULT 1000,
 daily_withdraw_cap DECIMAL(36,8) DEFAULT 10000,
 sweep_min DECIMAL(36,8) DEFAULT 0.01,
 deposit_enabled TINYINT DEFAULT 1,
 withdraw_enabled TINYINT DEFAULT 1,
 PRIMARY KEY(asset,network)
)ENGINE=InnoDB;

CREATE TABLE deposit_addresses(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 network VARCHAR(20) NOT NULL,
 derivation_index INT NOT NULL,
 address VARCHAR(120) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_user_net(user_id,network),
 UNIQUE KEY uq_net_addr(network,address)
)ENGINE=InnoDB;

CREATE TABLE blockchain_deposits(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 network VARCHAR(20) NOT NULL,
 asset VARCHAR(10) NOT NULL,
 address VARCHAR(120) NOT NULL,
 txid VARCHAR(120) NOT NULL,
 log_index INT NOT NULL DEFAULT 0,
 amount DECIMAL(36,8) NOT NULL,
 network_fee DECIMAL(36,8) DEFAULT 0,
 block_number BIGINT NOT NULL,
 confirmations INT NOT NULL DEFAULT 0,
 status ENUM('seen','confirmed','credited','reorged','ignored') DEFAULT 'seen',
 sweep_status ENUM('pending','gas_sent','swept','skipped','failed') DEFAULT 'pending',
 sweep_txid VARCHAR(120) NULL,
 sweep_error VARCHAR(255) NULL,
 credited_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_net_tx(network,txid,log_index),
 KEY idx_status(network,status),
 KEY idx_sweep(network,status,sweep_status),
 KEY idx_user(user_id)
)ENGINE=InnoDB;

CREATE TABLE blockchain_withdrawals(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 tx_row_id BIGINT NOT NULL UNIQUE,
 user_id INT NOT NULL,
 network VARCHAR(20) NOT NULL,
 asset VARCHAR(10) NOT NULL,
 to_address VARCHAR(120) NOT NULL,
 amount_gross DECIMAL(36,8) NOT NULL,
 network_fee DECIMAL(36,8) DEFAULT 0,
 platform_fee DECIMAL(36,8) DEFAULT 0,
 fee DECIMAL(36,8) NOT NULL,
 amount_net DECIMAL(36,8) NOT NULL,
 status ENUM('approved','broadcasting','sent','confirmed','failed') DEFAULT 'approved',
 txid VARCHAR(120) NULL,
 nonce BIGINT NULL,
 gas_paid DECIMAL(36,8) NULL,
 error_msg VARCHAR(255) NULL,
 approved_by INT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_status(network,status),
 KEY idx_user(user_id)
)ENGINE=InnoDB;

CREATE TABLE chain_state(
 network VARCHAR(20) PRIMARY KEY,
 last_block BIGINT NOT NULL DEFAULT 0,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)ENGINE=InnoDB;

CREATE TABLE conversions(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 from_asset VARCHAR(10) NOT NULL,
 to_asset VARCHAR(10) NOT NULL,
 amount_in DECIMAL(36,8) NOT NULL,
 amount_out DECIMAL(36,8) NOT NULL,
 rate DECIMAL(36,8) NOT NULL,
 fee_pct DECIMAL(10,4) NOT NULL DEFAULT 0,
 fee_usdt DECIMAL(36,8) NOT NULL DEFAULT 0,
 mode VARCHAR(20) NOT NULL DEFAULT 'pool',
 external_ref VARCHAR(120) NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'completed',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY idx_user(user_id,id)
)ENGINE=InnoDB;

INSERT INTO assets VALUES
('BTC','Bitcoin'),('ETH','Ethereum'),('BNB','BNB'),('SOL','Solana'),('XRP','XRP'),
('ADA','Cardano'),('DOGE','Dogecoin'),('AVAX','Avalanche'),('LINK','Chainlink'),
('DOT','Polkadot'),('LTC','Litecoin'),('TRX','TRON'),('USDT','Tether');

INSERT INTO pairs(base,quote,price_dec,qty_dec,last_price) VALUES
('BTC','USDT',2,6,97000),('ETH','USDT',2,5,3500),('BNB','USDT',2,4,650),('SOL','USDT',2,3,190),
('XRP','USDT',4,1,2.3),('ADA','USDT',4,1,0.9),('DOGE','USDT',5,0,0.35),('AVAX','USDT',2,2,40),
('LINK','USDT',3,2,22),('DOT','USDT',3,2,7),('LTC','USDT',2,3,110),('TRX','USDT',5,0,0.25);

INSERT INTO networks VALUES
('BSC','BNB Smart Chain (BEP-20)','evm','BNB',97,56,'https://testnet.bscscan.com/tx/','https://bscscan.com/tx/',12,1),
('ETH','Ethereum (ERC-20)','evm','ETH',11155111,1,'https://sepolia.etherscan.io/tx/','https://etherscan.io/tx/',12,1),
('AVAX','Avalanche (C-Chain)','evm','AVAX',43113,43114,'https://testnet.snowtrace.io/tx/','https://snowtrace.io/tx/',12,1),
('TRX','TRON (TRC-20)','tron','TRX',2494104990,728126428,'https://shasta.tronscan.org/#/transaction/','https://tronscan.org/#/transaction/',19,1),
('BTC','Bitcoin (SegWit)','utxo','BTC',0,0,'https://mempool.space/testnet/tx/','https://mempool.space/tx/',2,1),
('SOL','Solana','sol','SOL',0,0,'https://explorer.solana.com/tx/','https://explorer.solana.com/tx/',32,1);

INSERT INTO asset_networks(asset,network,is_native,contract_testnet,contract_mainnet,decimals,min_deposit,min_withdraw,withdraw_fee,max_withdraw_auto,daily_withdraw_cap,sweep_min,deposit_enabled,withdraw_enabled) VALUES
('BNB','BSC',1,NULL,NULL,18,0.002,0.01,0.0005,20,100,0.005,1,1),
('USDT','BSC',0,'0x337610d27c682E347C9cD60BD4b3b107C9d34dDd','0x55d398326f99059fF775485246999027B3197955',18,1,5,0.5,2000,20000,5,1,1),
('ETH','ETH',1,NULL,NULL,18,0.001,0.005,0.001,5,25,0.005,1,1),
('USDT','ETH',0,'0xaa8e23fb1079ea71e0a56f48a2aa51851d8433d0','0xdAC17F958D2ee523a2206206994597C13D831ec7',6,5,10,3,2000,20000,20,1,1),
('LINK','ETH',0,NULL,'0x514910771AF9Ca656af840dff83E8264EcF986CA',18,0.1,0.5,0.1,200,2000,1,1,1),
('AVAX','AVAX',1,NULL,NULL,18,0.05,0.1,0.01,100,500,0.1,1,1),
('USDT','AVAX',0,'0x5425890298aed601595a70AB815c96711a31Bc65','0x9702230A8Ea53601f5cD2dc00fDBc13d4dF4A8c7',6,1,5,0.5,2000,20000,5,1,1),
('TRX','TRX',1,NULL,NULL,6,5,10,1,10000,100000,5,1,1),
('USDT','TRX',0,'TG3XXyExBkPp9nzdajDZsozEu4BkaSJozs','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',6,1,5,1.5,2000,20000,5,1,1),
('BTC','BTC',1,NULL,NULL,8,0.0001,0.0005,0.00005,0.2,1,0.0002,1,1),
('SOL','SOL',1,NULL,NULL,9,0.01,0.02,0.00001,50,500,0.02,1,1);

CREATE TABLE settings(k VARCHAR(40) PRIMARY KEY,v VARCHAR(255))ENGINE=InnoDB;
INSERT INTO settings VALUES('bot_enabled','0'),('price_band','10'),('convert_enabled','1'),('convert_mode','external'),('convert_fee_pct','0.5'),('convert_testnet_sim','1'),('futures_enabled','1'),('futures_mode','p2p'),('futures_max_leverage','10'),('futures_fee_maker','0.0002'),('futures_fee_taker','0.0005'),('futures_fee_liq','0.005'),('futures_testnet_bot','1');

CREATE TABLE futures_contracts(
 id INT AUTO_INCREMENT PRIMARY KEY,
 symbol VARCHAR(20) UNIQUE NOT NULL,
 base VARCHAR(10) NOT NULL,
 quote VARCHAR(10) NOT NULL DEFAULT 'USDT',
 price_dec TINYINT DEFAULT 2,
 qty_dec TINYINT DEFAULT 3,
 min_qty DECIMAL(36,8) DEFAULT 0.001,
 max_leverage INT DEFAULT 10,
 maint_margin_rate DECIMAL(10,6) DEFAULT 0.005000,
 mark_price DECIMAL(36,8) DEFAULT 0,
 funding_rate DECIMAL(10,6) DEFAULT 0.000100,
 next_funding_at DATETIME NULL,
 active TINYINT DEFAULT 1
)ENGINE=InnoDB;

CREATE TABLE futures_wallets(
 user_id INT PRIMARY KEY,
 available DECIMAL(36,8) DEFAULT 0,
 locked DECIMAL(36,8) DEFAULT 0,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)ENGINE=InnoDB;

CREATE TABLE futures_orders(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 contract_id INT NOT NULL,
 side ENUM('buy','sell') NOT NULL,
 reduce_only TINYINT DEFAULT 0,
 type ENUM('limit','market') DEFAULT 'limit',
 price DECIMAL(36,8) NOT NULL,
 qty DECIMAL(36,8) NOT NULL,
 filled DECIMAL(36,8) DEFAULT 0,
 leverage INT DEFAULT 10,
 reserved_margin DECIMAL(36,8) DEFAULT 0,
 reserved_fee DECIMAL(36,8) DEFAULT 0,
 tp_price DECIMAL(36,8) NULL,
 sl_price DECIMAL(36,8) NULL,
 status ENUM('open','filled','cancelled') DEFAULT 'open',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY idx_book(contract_id,side,status,price),
 KEY idx_user(user_id,status)
)ENGINE=InnoDB;

CREATE TABLE futures_positions(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 contract_id INT NOT NULL,
 side ENUM('long','short') NOT NULL,
 qty DECIMAL(36,8) NOT NULL,
 entry_price DECIMAL(36,8) NOT NULL,
 leverage INT NOT NULL,
 margin DECIMAL(36,8) NOT NULL,
 liq_price DECIMAL(36,8) NOT NULL,
 tp_price DECIMAL(36,8) NULL,
 sl_price DECIMAL(36,8) NULL,
 realized_pnl DECIMAL(36,8) DEFAULT 0,
 status ENUM('open','closed','liquidated') DEFAULT 'open',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 closed_at DATETIME NULL,
 KEY idx_open(contract_id,status),
 KEY idx_user(user_id,status)
)ENGINE=InnoDB;

CREATE TABLE futures_trades(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 contract_id INT NOT NULL,
 buy_order BIGINT NOT NULL,
 sell_order BIGINT NOT NULL,
 buyer_id INT NOT NULL,
 seller_id INT NOT NULL,
 price DECIMAL(36,8) NOT NULL,
 qty DECIMAL(36,8) NOT NULL,
 fee_buyer DECIMAL(36,8) DEFAULT 0,
 fee_seller DECIMAL(36,8) DEFAULT 0,
 taker_side ENUM('buy','sell') NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY idx_contract(contract_id,id),
 KEY idx_buyer(buyer_id),
 KEY idx_seller(seller_id)
)ENGINE=InnoDB;

CREATE TABLE futures_history(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 contract_id INT NOT NULL,
 side ENUM('long','short') NOT NULL,
 qty DECIMAL(36,8) NOT NULL,
 entry_price DECIMAL(36,8) NOT NULL,
 exit_price DECIMAL(36,8) NOT NULL,
 leverage INT NOT NULL,
 pnl DECIMAL(36,8) NOT NULL,
 fee DECIMAL(36,8) DEFAULT 0,
 reason ENUM('close','tp','sl','liquidation','funding') DEFAULT 'close',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY idx_user(user_id,id)
)ENGINE=InnoDB;

INSERT INTO futures_contracts(symbol,base,quote,price_dec,qty_dec,min_qty,max_leverage,maint_margin_rate,mark_price,funding_rate,next_funding_at) VALUES
('BTCUSDT','BTC','USDT',2,3,0.001,10,0.005000,97000,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('ETHUSDT','ETH','USDT',2,3,0.001,10,0.005000,3500,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('BNBUSDT','BNB','USDT',2,2,0.01,10,0.005000,650,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('SOLUSDT','SOL','USDT',2,1,0.1,10,0.005000,190,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('XRPUSDT','XRP','USDT',4,0,1,10,0.005000,2.3,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('AVAXUSDT','AVAX','USDT',2,1,0.1,10,0.005000,40,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('LINKUSDT','LINK','USDT',3,1,0.1,10,0.005000,22,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('DOGEUSDT','DOGE','USDT',5,0,10,10,0.005000,0.35,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('TRXUSDT','TRX','USDT',5,0,10,10,0.005000,0.25,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR)),
('ADAUSDT','ADA','USDT',4,0,1,10,0.005000,0.9,0.000100,DATE_ADD(NOW(),INTERVAL 8 HOUR));

CREATE TABLE journal(id BIGINT PRIMARY KEY,type VARCHAR(30),ref VARCHAR(40),prev_hash CHAR(64),hash CHAR(64),created_at DATETIME,KEY(type))ENGINE=InnoDB;
CREATE TABLE ledger(id BIGINT AUTO_INCREMENT PRIMARY KEY,journal_id BIGINT,account VARCHAR(30),asset VARCHAR(10),amount DECIMAL(36,8),KEY(journal_id),KEY(account,asset))ENGINE=InnoDB;
CREATE TABLE ledger_head(id TINYINT PRIMARY KEY,last_id BIGINT,last_hash CHAR(64))ENGINE=InnoDB;
INSERT INTO ledger_head VALUES(1,0,REPEAT('0',64));

CREATE TABLE commands(id BIGINT AUTO_INCREMENT PRIMARY KEY,user_id INT,type VARCHAR(24),payload TEXT,status ENUM('new','run','done','error','expired') DEFAULT 'new',result TEXT NULL,created_at DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3),done_at DATETIME(3) NULL,KEY(status,id))ENGINE=InnoDB;

CREATE TRIGGER journal_no_update BEFORE UPDATE ON journal FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Grand livre inalterable';
CREATE TRIGGER journal_no_delete BEFORE DELETE ON journal FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Grand livre inalterable';
CREATE TRIGGER ledger_no_update BEFORE UPDATE ON ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Grand livre inalterable';
CREATE TRIGGER ledger_no_delete BEFORE DELETE ON ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Grand livre inalterable';
