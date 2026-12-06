# Guide Self-Custody Cotonex (EVM : BSC / ETH / AVAX)

## 1. Architecture de sécurité
- **Serveur web PHP + `engine.php`** : **zéro clé privée**. Délègue la dérivation d'adresses à l'API locale `127.0.0.1:3100` du Watcher (qui ne connaît que l'`XPUB` en lecture seule).
- **`wallet-service/src/watcher.js`** : dérive les adresses de dépôt depuis `EVM_DEPOSIT_XPUB`, scanne les blocs natifs (`BNB`, `ETH`, `AVAX`) et les logs `Transfer` ERC-20/BEP-20 (`USDT`, `LINK`), gère les confirmations et la protection anti-reorg, puis empile la commande `deposit_chain` vers `engine.php` (crédit dans le grand livre `EXT`).
- **`wallet-service/src/signer.js`** : charge uniquement le Hot Wallet chiffré (`keystore/hot-wallet.json`), vérifie les plafonds par retrait et par 24 h (`asset_networks`), diffuse les retraits approuvés par l'admin avec verrouillage anti double-envoi, puis empile `wd_chain_confirm` après confirmation on-chain.
- **`wallet-service/src/sweeper.js`** : consolide les dépôts crédités depuis les adresses utilisateurs vers le Hot Wallet (avec injection automatique du gas natif minimal pour les tokens ERC-20/BEP-20).

## 2. Mise en route (Testnet d'abord)
1. **Installer les dépendances Node.js** (si pas déjà fait) :
   ```bash
   cd wallet-service
   npm install
   ```
2. **Générer vos wallets Self-Custody (24 mots + keystores chiffrés + `.env`)** :
   ```bash
   cd wallet-service
   npm run setup-wallets
   ```
   > **CRITICAL** : Notez immédiatement les 2 phrases de récupération de 24 mots sur papier hors-ligne. Elles ne sont jamais enregistrées en clair.
3. **Mettre à jour la base de données MySQL** :
   - Base existante (conserve comptes/soldes) :
     ```bash
     C:\xampp\php\php.exe upgrade.php
     ```
   - Base neuve :
     ```bash
     C:\xampp\php\php.exe install.php
     ```
4. **Démarrer les 2 moteurs** :
   - Double-cliquez sur `start_engine.bat` (moteur d'ordres + grand livre `EXT`).
   - Double-cliquez sur `start_wallet.bat` (Watcher + Signer + Sweeper).
5. **Activer la 2FA** :
   - Connectez-vous sur Cotonex → onglet **Sécurité** (`security.php`) → activez la 2FA (obligatoire pour les retraits utilisateurs et les validations admin).
6. **Tester sur Testnet** :
   - Récupérez des `tBNB` / `Sepolia ETH` sur un faucet public et envoyez-en vers l'adresse affichée dans **Portefeuille → Déposer**.
   - Vérifiez l'apparition immédiate dans **Dépôts en cours de confirmation**, puis le crédit automatique après 12 blocs dans le grand livre `EXT` (`admin_ledger.php`).
   - Alimentez légèrement votre **Hot Wallet** en gas + fonds de test pour tester un retrait complet (demande utilisateur avec 2FA → approbation admin avec 2FA → diffusion on-chain par `signer.js` → confirmation).

## 3. Passage en Mainnet (argent réel)
1. Configurez des endpoints RPC fiables et dédiés dans `.env` (Alchemy, Infura, QuickNode ou votre propre nœud) pour `BSC_MAINNET_RPC`, `ETH_MAINNET_RPC`, `AVAX_MAINNET_RPC`.
2. Renseignez `EVM_COLD_WALLET_ADDRESS` avec votre adresse Cold Wallet (Ledger / Safe multisig).
3. Passez `NETWORK_MODE=mainnet` dans `.env` et redémarrez `start_wallet.bat`.
4. Dans `admin_custody.php`, vérifiez vos **frais de retrait**, **montants minimums**, **plafonds par transaction** et **plafonds journaliers** avant d'ouvrir au public.
5. Vérifiez que :
   - `TEST_MODE=false` et `ALLOW_INSTALL=false` dans `.env`
   - `SSL_VERIFY=true` et le site est servi en **HTTPS**
   - `wallet-service/keystore/` et `.env` ne sont **jamais** exposés publiquement ni versionnés dans Git
   - En production serveur, lancez `watcher.js`, `signer.js` et `sweeper.js` dans des processus/conteneurs séparés (et conservez la majorité des fonds sur le Cold Wallet hors-ligne).
