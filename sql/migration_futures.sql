-- Migration Module Futures Perpetuels USDT-M (idempotente)
USE cotonex;

CREATE TABLE IF NOT EXISTS futures_contracts(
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

CREATE TABLE IF NOT EXISTS futures_wallets(
 user_id INT PRIMARY KEY,
 available DECIMAL(36,8) DEFAULT 0,
 locked DECIMAL(36,8) DEFAULT 0,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS futures_orders(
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

CREATE TABLE IF NOT EXISTS futures_positions(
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

CREATE TABLE IF NOT EXISTS futures_trades(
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

CREATE TABLE IF NOT EXISTS futures_history(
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

INSERT IGNORE INTO futures_contracts(symbol,base,quote,price_dec,qty_dec,min_qty,max_leverage,maint_margin_rate,mark_price,funding_rate,next_funding_at) VALUES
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

INSERT IGNORE INTO settings VALUES
('futures_enabled','1'),
('futures_mode','p2p'),
('futures_max_leverage','10'),
('futures_fee_maker','0.0002'),
('futures_fee_taker','0.0005'),
('futures_fee_liq','0.005'),
('futures_testnet_bot','1');
