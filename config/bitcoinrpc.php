<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Bitcoin RPC Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for Bitcoin RPC connection using denpa/laravel-bitcoinrpc
    |
    */

    'scheme' => env('BITCOIN_RPC_SCHEME', 'http'),
    'host' => env('BITCOIN_RPC_HOST', 'localhost'),
    'port' => env('BITCOIN_RPC_PORT', 8332),
    'user' => env('BITCOIN_RPC_USER'),
    'password' => env('BITCOIN_RPC_PASSWORD'),

    /*
    |--------------------------------------------------------------------------
    | Bitcoin Network Configuration
    |--------------------------------------------------------------------------
    */

    'network' => env('BITCOIN_NETWORK', 'mainnet'), // mainnet, testnet, regtest
    // Top tier: confirmations for the largest transactions, and the fail-safe
    // whenever a transaction's USD value is unknown.
    'confirmations_required' => (int) env('BITCOIN_CONFIRMATIONS_REQUIRED', 6),

    // Value-based confirmation tiers, as "max_usd:confirmations" pairs. A
    // transaction worth less than a tier's max_usd needs that tier's count;
    // anything at or above the last bound needs confirmations_required.
    // Default: under $1,000 -> 1, $1,000-$10,000 -> 3, over $10,000 -> 6.
    'confirmation_tiers' => collect(explode(',', (string) env('BITCOIN_CONFIRMATION_TIERS', '1000:1,10000:3')))
        ->map(fn ($pair) => array_map('trim', explode(':', $pair)))
        ->filter(fn ($p) => count($p) === 2 && is_numeric($p[0]) && ctype_digit($p[1]))
        ->map(fn ($p) => ['max_usd' => (float) $p[0], 'confirmations' => (int) $p[1]])
        ->sortBy('max_usd')
        ->values()
        ->all(),
    'min_deposit_amount' => env('BITCOIN_MIN_DEPOSIT', 0.0001), // Minimum deposit in BTC

    /*
    |--------------------------------------------------------------------------
    | Transaction Fee Configuration
    |--------------------------------------------------------------------------
    |
    | Fee tiers determine the transaction fee rate (sat/vB) based on the
    | transaction amount in BTC. Higher amounts get higher priority fees
    | for faster confirmation times.
    |
    */

    'fee_tiers' => [
        ['min' => 0.0001, 'max' => 0.001, 'rate' => 5],   // ~20-40 min (3-4 blocks)
        ['min' => 0.001, 'max' => 0.01, 'rate' => 10],    // ~10-20 min (1-2 blocks)
        ['min' => 0.01, 'max' => 0.1, 'rate' => 20],      // ~10-15 min (1 block)
        ['min' => 0.1, 'max' => 1.0, 'rate' => 30],       // ~10 min (next block)
        ['min' => 1.0, 'max' => null, 'rate' => 50],      // ~10 min (priority next block)
    ],

    /*
    |--------------------------------------------------------------------------
    | Wallet Configuration
    |--------------------------------------------------------------------------
    */

    'wallet_prefix' => env('BITCOIN_WALLET_PREFIX', 'user_'),
    'auto_generate_addresses' => env('BITCOIN_AUTO_GENERATE_ADDRESSES', true),
    'address_gap_limit' => env('BITCOIN_ADDRESS_GAP_LIMIT', 20),

    /*
    |--------------------------------------------------------------------------
    | Sync Configuration
    |--------------------------------------------------------------------------
    */

    'sync_interval' => env('BITCOIN_SYNC_INTERVAL', 60), // seconds
    'sync_enabled' => env('BITCOIN_SYNC_ENABLED', true),
    'sync_batch_size' => env('BITCOIN_SYNC_BATCH_SIZE', 100),
    'sync_active_window_hours' => env('BITCOIN_SYNC_ACTIVE_WINDOW_HOURS', 24), // only sync wallets active within this window
];
