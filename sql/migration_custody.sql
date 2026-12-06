-- Migration Self-Custody + 2FA (idempotente, ne supprime aucun compte existant)
USE cotonex;

CREATE TABLE IF NOT EXISTS networks(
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

CREATE TABLE IF NOT EXISTS asset_networks(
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

CREATE TABLE IF NOT EXISTS deposit_addresses(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 network VARCHAR(20) NOT NULL,
 derivation_index INT NOT NULL,
 address VARCHAR(120) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_user_net(user_id,network),
 UNIQUE KEY uq_net_addr(network,address)
)ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS blockchain_deposits(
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

CREATE TABLE IF NOT EXISTS blockchain_withdrawals(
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

CREATE TABLE IF NOT EXISTS chain_state(
 network VARCHAR(20) PRIMARY KEY,
 last_block BIGINT NOT NULL DEFAULT 0,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS conversions(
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

INSERT IGNORE INTO settings VALUES('convert_enabled','1'),('convert_mode','external'),('convert_fee_pct','0.5'),('convert_testnet_sim','1');

INSERT IGNORE INTO networks VALUES
('BSC','BNB Smart Chain (BEP-20)','evm','BNB',97,56,'https://testnet.bscscan.com/tx/','https://bscscan.com/tx/',12,1),
('ETH','Ethereum (ERC-20)','evm','ETH',11155111,1,'https://sepolia.etherscan.io/tx/','https://etherscan.io/tx/',12,1),
('AVAX','Avalanche (C-Chain)','evm','AVAX',43113,43114,'https://testnet.snowtrace.io/tx/','https://snowtrace.io/tx/',12,1),
('TRX','TRON (TRC-20)','tron','TRX',2494104990,728126428,'https://shasta.tronscan.org/#/transaction/','https://tronscan.org/#/transaction/',19,1),
('BTC','Bitcoin (SegWit)','utxo','BTC',0,0,'https://mempool.space/testnet/tx/','https://mempool.space/tx/',2,1),
('SOL','Solana','sol','SOL',0,0,'https://explorer.solana.com/tx/','https://explorer.solana.com/tx/',32,1);

INSERT IGNORE INTO asset_networks(asset,network,is_native,contract_testnet,contract_mainnet,decimals,min_deposit,min_withdraw,withdraw_fee,max_withdraw_auto,daily_withdraw_cap,sweep_min,deposit_enabled,withdraw_enabled) VALUES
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
