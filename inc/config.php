<?php
// Charge les variables depuis .env a la racine du projet (sans dependance externe)
if (!function_exists('cotonex_env')) {
    function cotonex_load_env($path) {
        static $loaded = false;
        if ($loaded) return;
        $loaded = true;
        if (!is_file($path)) return;
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            $pos = strpos($line, '=');
            if ($pos === false) continue;
            $k = trim(substr($line, 0, $pos));
            $v = trim(substr($line, $pos + 1));
            if ($v !== '' && (($v[0] === '"' && substr($v, -1) === '"') || ($v[0] === "'" && substr($v, -1) === "'"))) {
                $v = substr($v, 1, -1);
            }
            if ($k !== '' && getenv($k) === false) {
                putenv("$k=$v");
                $_ENV[$k] = $v;
            }
        }
    }
    function cotonex_env($k, $default = '') {
        $v = getenv($k);
        return $v === false ? $default : $v;
    }
    function cotonex_env_bool($k, $default = false) {
        $v = getenv($k);
        if ($v === false) return $default;
        return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
    }
}
cotonex_load_env(dirname(__DIR__) . '/.env');

define('DB_HOST', cotonex_env('DB_HOST', '127.0.0.1'));
define('DB_PORT', cotonex_env('DB_PORT', '3306'));
define('DB_NAME', cotonex_env('DB_NAME', 'cotonex'));
define('DB_USER', cotonex_env('DB_USER', 'root'));
define('DB_PASS', cotonex_env('DB_PASS', ''));

define('TEST_MODE', cotonex_env_bool('TEST_MODE', false));
define('NETWORK_MODE', strtolower(cotonex_env('NETWORK_MODE', 'testnet')) === 'mainnet' ? 'mainnet' : 'testnet');
define('DEMO_BONUS', TEST_MODE ? cotonex_env('DEMO_BONUS', '10000') : '0');

define('FEE_MAKER', cotonex_env('FEE_MAKER', '0.0008'));
define('FEE_TAKER', cotonex_env('FEE_TAKER', '0.001'));
define('FEE_WITHDRAW', cotonex_env('FEE_WITHDRAW', '0.001'));

define('SECRET', cotonex_env('SECRET', 'changez-moi-en-production'));
define('WALLET_API_URL', rtrim(cotonex_env('WALLET_API_URL', 'http://127.0.0.1:3100'), '/'));
define('SIGNER_API_URL', rtrim(cotonex_env('SIGNER_API_URL', 'http://127.0.0.1:3101'), '/'));
define('WALLET_API_SECRET', cotonex_env('WALLET_API_SECRET', ''));
define('REQUIRE_2FA_WITHDRAW', cotonex_env_bool('REQUIRE_2FA_WITHDRAW', !TEST_MODE));
define('ALLOW_INSTALL', cotonex_env_bool('ALLOW_INSTALL', false));
define('SSL_VERIFY', cotonex_env_bool('SSL_VERIFY', true));
