<?php

namespace App\Repositories;

use App\Models\User;
use App\Models\BtcWallet;
use App\Models\BtcAddress;
use App\Models\BtcTransaction;
use Denpa\Bitcoin\Client as BitcoinClient;
use Illuminate\Support\Facades\Log;

class BitcoinRepository
{
    private BitcoinClient $client;

    // Node-level RPCs (listwallets, loadwallet, createwallet). $client->wallet($name)
    // permanently switches that instance to /wallet/<name>, which fails with -18 once
    // that wallet is unloaded, so node calls get their own instance.
    private BitcoinClient $node;

    private ?array $loadedWallets = null;

    public function __construct()
    {
        $this->client = $this->makeClient();
        $this->node = $this->makeClient();
    }

    private function makeClient(): BitcoinClient
    {
        return new BitcoinClient([
            'scheme' => config('bitcoinrpc.scheme', 'http'),
            'host' => config('bitcoinrpc.host', 'localhost'),
            'port' => config('bitcoinrpc.port', 8332),
            'user' => config('bitcoinrpc.user'),
            'password' => config('bitcoinrpc.password'),
        ]);
    }

    /**
     * Make sure bitcoind has this wallet open.
     *
     * Wallets created without load_on_startup are dropped when bitcoind restarts,
     * and users who never requested an address have no wallet file at all.
     * Returns false (without logging an error) when there is nothing to load.
     */
    public function ensureWalletLoaded(string $walletName, bool $createIfMissing = false): bool
    {
        $this->loadedWallets ??= $this->listLoadedWallets() ?? [];

        if (in_array($walletName, $this->loadedWallets, true)) {
            return true;
        }

        if ($this->walletFileExists($walletName)) {
            $ok = $this->loadWallet($walletName) === 'loaded';
        } elseif ($createIfMissing) {
            $ok = $this->createWallet($walletName);
        } else {
            return false;
        }

        if ($ok) {
            $this->loadedWallets[] = $walletName;
        }

        return $ok;
    }

    private function walletFileExists(string $walletName): bool
    {
        try {
            $result = $this->node->listWalletDir();
            $result = is_object($result) && method_exists($result, 'result')
                ? (array) $result->result()
                : (array) $result;

            foreach ($result['wallets'] ?? [] as $entry) {
                if (($entry['name'] ?? null) === $walletName) {
                    return true;
                }
            }
        } catch (\Exception $e) {
            Log::warning("listwalletdir failed: " . $e->getMessage());
        }

        return false;
    }

    /**
     * Check whether the Bitcoin RPC node is reachable.
     */
    public function isRpcAvailable(): bool
    {
        $host = config('bitcoinrpc.host', '127.0.0.1');
        $port = (int) config('bitcoinrpc.port', 8332);

        $socket = @fsockopen($host, $port, $errno, $errstr, 2);

        if ($socket) {
            fclose($socket);
            return true;
        }

        Log::error("Bitcoin RPC port {$port} not reachable: {$errstr} ({$errno})");
        return false;
    }

    /**
     * Create or get Bitcoin wallet for user.
     */
    public static function getOrCreateWalletForUser(User $user): BtcWallet
    {
        $walletName = $user->username_pri;

        // Check by name (which has unique constraint) to avoid duplicate key errors
        return BtcWallet::firstOrCreate(
            ['name' => $walletName],
            [
                'user_id' => $user->id,
                'xpub' => null, // Will be set when wallet is created
                'address_index' => 0,
                'is_active' => true,
                'last_active_at' => now(), // new wallets start inside the sync window
            ]
        );
    }

    /**
     * Generate new receiving address for wallet.
     */
    public static function generateNewAddress(BtcWallet $wallet): BtcAddress
    {
        // Get current address if unused
        $currentAddress = $wallet->getCurrentAddress();
        if ($currentAddress) {
            return $currentAddress;
        }

        // Generate new address
        return $wallet->generateNewAddress();
    }

    /**
     * Check for new transactions on all active wallets.
     */
    public static function syncAllWallets(): void
    {
        Log::debug("=== Starting Bitcoin wallet sync ===");

        $activeWallets = BtcWallet::where('is_active', true)->with('addresses')->get();

        Log::debug("Found {$activeWallets->count()} active wallets to sync");

        foreach ($activeWallets as $wallet) {
            Log::debug("Syncing wallet ID: {$wallet->id}, Name: {$wallet->name}, User ID: {$wallet->user_id}");
            static::syncWalletTransactions($wallet);
        }

        // Check for any pending featured listing payments that got confirmed
        Log::debug("Checking for confirmed featured listing payments...");
        $featuredPayments = BtcTransaction::where('status', 'confirmed')
            ->whereJsonContains('raw_transaction->purpose', 'feature_listing')
            ->whereDate('confirmed_at', '>=', now()->subDay())
            ->get();
        
        if ($featuredPayments->count() > 0) {
            Log::info("[FEATURED LISTING SYNC] Found {$featuredPayments->count()} confirmed featured listing payment(s) in last 24h");
            foreach ($featuredPayments as $payment) {
                $listingId = $payment->raw_transaction['listing_id'] ?? null;
                $feeUsd = $payment->raw_transaction['fee_usd'] ?? null;
                Log::info("[FEATURED LISTING] Txid: {$payment->txid}, Listing ID: {$listingId}, Fee: \${$feeUsd}, Confirmations: {$payment->confirmations}, Confirmed at: {$payment->confirmed_at}");
            }
        }

        Log::debug("=== Bitcoin wallet sync completed ===");
    }

    /**
     * Sync transactions for specific wallet.
     */
    public static function syncWalletTransactions(BtcWallet $wallet): void
    {
        try {
            Log::debug("  Wallet {$wallet->id}: Starting sync");

            $repository = new static();

            if (!$repository->ensureWalletLoaded($wallet->name)) {
                Log::debug("  Wallet {$wallet->id}: no wallet file on node yet, nothing to sync");
                return;
            }

            // Get ALL transactions for this wallet from Bitcoin node (once per wallet, not per address)
            $response = $repository->client->wallet($wallet->name)->listTransactions("*", 1000);

            // Handle Bitcoin RPC response object
            $transactions = $response;
            if (is_object($response)) {
                if (method_exists($response, 'result')) {
                    $transactions = $response->result();
                    Log::debug("  Extracted result from RPC response");
                } elseif (method_exists($response, 'toArray')) {
                    $transactions = $response->toArray();
                    Log::debug("  Converted response object to array using toArray()");
                } elseif ($response instanceof \Traversable) {
                    $transactions = iterator_to_array($response);
                    Log::debug("  Converted traversable object to array");
                } else {
                    Log::warning("  Unknown response object type: " . get_class($response));
                    $transactions = [];
                }
            }

            if (!is_array($transactions)) {
                Log::warning("  Transactions is not an array after conversion, type: " . gettype($transactions));
                $transactions = [];
            }

            $txCount = count($transactions);
            Log::debug("  Found {$txCount} transaction(s) from Bitcoin node");

            // Process each transaction
            foreach ($transactions as $tx) {
                Log::debug("    Processing txid: {$tx['txid']}, category: {$tx['category']}, amount: {$tx['amount']}, confirmations: " . ($tx['confirmations'] ?? 0));
                $repository->processWalletTransaction($wallet, $tx);
            }

            $oldBalance = $wallet->balance;
            $wallet->updateBalance();
            $newBalance = $wallet->fresh()->balance;

            Log::debug("  Wallet {$wallet->id}: Balance updated from {$oldBalance} to {$newBalance} BTC");

        } catch (\Exception $e) {
            Log::error("Failed to sync wallet {$wallet->id}: " . $e->getMessage());
        }
    }

    /**
     * Process individual transaction for a wallet.
     */
    private function processWalletTransaction(BtcWallet $wallet, array $txData): void
    {
        Log::debug("      === Processing Transaction ===");
        Log::debug("      TXID: {$txData['txid']}");
        Log::debug("      Category: {$txData['category']}");
        Log::debug("      Amount: {$txData['amount']}");
        Log::debug("      Confirmations: " . ($txData['confirmations'] ?? 0));
        Log::debug("      Address (from node): " . ($txData['address'] ?? 'N/A'));
        Log::debug("      Wallet ID: {$wallet->id}");
        Log::debug("      Wallet Name: {$wallet->name}");

        // Check if transaction already exists
        $existingTx = BtcTransaction::where('txid', $txData['txid'])
            ->where('btc_wallet_id', $wallet->id)
            ->first();

        if ($existingTx) {
            Log::debug("      Transaction exists in DB (ID: {$existingTx->id}), checking for updates");
            // Update confirmations for existing transaction
            $this->updateExistingTransaction($existingTx, $txData);
            return;
        }

        // Determine transaction type
        $type = match ($txData['category']) {
            'receive' => 'deposit',
            // TODO: remove 'generate' if not using mining or testing
            'generate' => 'deposit',
            'send' => 'withdrawal',
            default => null
        };

        Log::debug("      Mapped type: " . ($type ?? 'null (will skip)'));

        // Skip unsupported transaction types
        if (!$type) {
            Log::debug("      Skipping unsupported transaction category: {$txData['category']}");
            return;
        }

        // Check if this is a featured listing payment (before creating transaction)
        $isFeaturedPayment = false;
        if ($type === 'withdrawal') {
            // For new transactions, check if this might be a featured listing payment
            // by looking at recent transactions with same txid from other syncs
            $possibleFeaturePayment = BtcTransaction::where('txid', $txData['txid'])
                ->whereJsonContains('raw_transaction->purpose', 'feature_listing')
                ->first();
            
            if ($possibleFeaturePayment) {
                $isFeaturedPayment = true;
                $listingId = $possibleFeaturePayment->raw_transaction['listing_id'] ?? 'unknown';
                $feeUsd = $possibleFeaturePayment->raw_transaction['fee_usd'] ?? 'unknown';
                Log::info("[FEATURED LISTING DETECTED] Txid: {$txData['txid']}, Listing ID: {$listingId}, Fee: \${$feeUsd}, Amount: {$txData['amount']} BTC, Confirmations: " . ($txData['confirmations'] ?? 0));
            }
        }

        // Find the address associated with this transaction
        $btcAddressId = null;
        if (isset($txData['address'])) {
            Log::debug("      Looking up address in wallet's addresses...");
            $btcAddress = $wallet->addresses()->where('address', $txData['address'])->first();
            if ($btcAddress) {
                $btcAddressId = $btcAddress->id;
                Log::debug("      ✓ Found address in DB: {$txData['address']} (ID: {$btcAddressId})");
            } else {
                Log::warning("      ✗ Address not in DB: {$txData['address']} - transaction will still be recorded but without address link");
                Log::debug("      Wallet has " . $wallet->addresses()->count() . " addresses in DB");
                if ($wallet->addresses()->count() > 0) {
                    $existingAddresses = $wallet->addresses()->pluck('address')->toArray();
                    Log::debug("      Existing addresses: " . implode(', ', $existingAddresses));
                }
            }
        } else {
            Log::warning("      No 'address' field in transaction data!");
        }

        Log::debug("      Creating NEW transaction record: type={$type}, amount=" . abs($txData['amount']));

        $confirmations = $txData['confirmations'] ?? 0;

        // Use the on-chain time reported by the node, not the moment the sync
        // happened to notice the transaction. Otherwise an old send that the
        // sync only now picked up is stamped with today's date and looks like a
        // brand-new withdrawal. `blocktime` is the mined time; `time` is when
        // the wallet first saw it; fall back to now() only if neither is set.
        $onChainUnix = $txData['blocktime'] ?? $txData['time'] ?? null;
        $onChainAt = $onChainUnix ? \Illuminate\Support\Carbon::createFromTimestamp($onChainUnix, 'UTC') : now();
        $blockHeight = $txData['blockheight'] ?? null;

        // Calculate USD value at time of transaction
        $btcAmount = abs($txData['amount']);
        $usdValue = null;
        try {
            $btcRate = \App\Models\ExchangeRate::where('crypto_shortname', 'btc')->first();
            if ($btcRate) {
                $usdValue = $btcAmount * $btcRate->usd_rate;
                Log::debug("      Calculated USD value: \${$usdValue} (rate: \${$btcRate->usd_rate} per BTC)");
            }
        } catch (\Exception $e) {
            Log::warning("      Failed to calculate USD value: " . $e->getMessage());
        }

        // Value-based threshold: small deposits confirm sooner, large ones wait longer.
        $requiredConfirmations = self::requiredConfirmationsFor($usdValue);
        $isConfirmed = $confirmations >= $requiredConfirmations;
        Log::debug("      Required confirmations: {$requiredConfirmations} (USD value: " . ($usdValue ?? 'unknown') . ")");

        // Create transaction record
        $transaction = new BtcTransaction([
            'btc_wallet_id' => $wallet->id,
            'btc_address_id' => $btcAddressId,
            'txid' => $txData['txid'],
            'type' => $type,
            'amount' => $btcAmount,
            'usd_value' => $usdValue,
            'fee' => abs($txData['fee'] ?? 0),
            'confirmations' => $confirmations,
            'status' => $isConfirmed ? 'confirmed' : 'pending',
            'raw_transaction' => $txData,
            'block_hash' => $txData['blockhash'] ?? null,
            'block_height' => $blockHeight,
            'confirmed_at' => $isConfirmed ? $onChainAt : null,
        ]);
        // Backdate the ledger row to the on-chain time. created_at/updated_at are
        // not mass-assignable, so set them before the insert; being dirty, Eloquent
        // leaves them as-is instead of overwriting with now().
        $transaction->created_at = $onChainAt;
        $transaction->updated_at = $onChainAt;
        $transaction->save();

        Log::info("New BTC transaction detected: {$transaction->txid} ({$type}) for {$transaction->amount} BTC on wallet {$wallet->name}" . ($isFeaturedPayment ? ' [FEATURED LISTING PAYMENT]' : ''));

        // Mark address as used if this is a deposit
        if ($type === 'deposit' && $btcAddressId) {
            $btcAddress = BtcAddress::find($btcAddressId);
            if ($btcAddress && !$btcAddress->is_used) {
                $btcAddress->markAsUsed();
                Log::debug("      Marked address as used: {$btcAddress->address}");
            }
        }

        // Process confirmation if already confirmed
        if ($transaction->status === 'confirmed') {
            Log::debug("      Transaction already confirmed, processing confirmation");
            Log::debug("      This will trigger balance update and main wallet sync");
            if ($isFeaturedPayment) {
                Log::info("[FEATURED LISTING] Processing confirmation for featured listing payment txid: {$transaction->txid}");
            }
            $transaction->processConfirmation();
            if ($isFeaturedPayment) {
                Log::info("[FEATURED LISTING] Confirmation processing completed for txid: {$transaction->txid}");
            }
            Log::debug("      Confirmation processing completed");
        } else {
            Log::debug("      Transaction is pending (confirmations: {$transaction->confirmations})");
        }

        Log::debug("      === Transaction Processing Complete ===");
    }

    /**
     * Update existing transaction with new confirmation data.
     */
    private function updateExistingTransaction(BtcTransaction $transaction, array $txData): void
    {
        $oldConfirmations = $transaction->confirmations;
        $newConfirmations = $txData['confirmations'] ?? 0;

        // Check if this is a featured listing payment for logging
        $isFeaturedPayment = is_array($transaction->raw_transaction) && 
            ($transaction->raw_transaction['purpose'] ?? null) === 'feature_listing';

        // Calculate USD value if missing (for withdrawal transactions created by controllers)
        if ($transaction->usd_value === null || $transaction->usd_value == 0) {
            try {
                $btcRate = \App\Models\ExchangeRate::where('crypto_shortname', 'btc')->first();
                if ($btcRate) {
                    $usdValue = $transaction->amount * $btcRate->usd_rate;
                    $transaction->update(['usd_value' => $usdValue]);
                    Log::debug("          Updated missing USD value: \${$usdValue} (rate: \${$btcRate->usd_rate} per BTC)");
                }
            } catch (\Exception $e) {
                Log::warning("          Failed to calculate USD value: " . $e->getMessage());
            }
        }

        // Value-based threshold, from the value recorded when the tx was first seen.
        $requiredConfirmations = self::requiredConfirmationsFor(
            $transaction->usd_value !== null ? (float) $transaction->usd_value : null
        );

        if ($isFeaturedPayment) {
            $listingId = $transaction->raw_transaction['listing_id'] ?? 'unknown';
            Log::info("[FEATURED LISTING UPDATE] Txid: {$transaction->txid}, Listing: {$listingId}, Old Confirmations: {$oldConfirmations}, New: {$newConfirmations}, Required: {$requiredConfirmations}");
        }

        // Only update if confirmations have changed
        if ($oldConfirmations === $newConfirmations) {
            Log::debug("          No confirmation change ({$oldConfirmations} confirmations)");
            return;
        }

        // Stop updating once transaction has reached required confirmations
        if ($oldConfirmations >= $requiredConfirmations) {
            Log::debug("          Transaction already has {$oldConfirmations} confirmations (>= {$requiredConfirmations} required), skipping update");
            if ($isFeaturedPayment) {
                Log::info("[FEATURED LISTING] Already fully confirmed, skipping update");
                
                // Verify the listing is actually featured, if not - feature it now
                $listingId = $transaction->raw_transaction['listing_id'] ?? null;
                if ($listingId) {
                    $listing = \App\Models\Listing::find($listingId);
                    if ($listing && $listing->is_featured) {
                        Log::info("[FEATURED LISTING] ✓ VERIFIED: Listing {$listingId} is featured");
                    } elseif ($listing && !$listing->is_featured) {
                        Log::warning("[FEATURED LISTING] ⚠️ Transaction fully confirmed but listing {$listingId} is NOT featured! Featuring now...");
                        $listing->update(['is_featured' => true]);
                        Log::info("[FEATURED LISTING] ✓ Listing {$listingId} ('{$listing->title}') marked as featured (recovery action)");
                        
                        // Send notification to vendor
                        try {
                            \App\Models\UserMessage::create([
                                'sender_id' => 1,
                                'receiver_id' => $listing->user_id,
                                'message' => "Your listing '{$listing->title}' is now featured! Payment confirmed.",
                            ]);
                        } catch (\Exception $e) {
                            Log::error("[FEATURED LISTING] Failed to send notification: " . $e->getMessage());
                        }
                    } else {
                        Log::error("[FEATURED LISTING] ✗ ERROR: Listing {$listingId} not found!");
                    }
                }
            }
            return;
        }

        // Always update confirmations count, but skip status change if below threshold
        // This allows tracking of confirmation progress even before meeting threshold
        if ($transaction->status === 'pending' && $newConfirmations < $requiredConfirmations) {
            // Update confirmation count but keep pending status
            $transaction->update([
                'confirmations' => $newConfirmations,
                'block_hash' => $txData['blockhash'] ?? $transaction->block_hash,
                'block_height' => $txData['blockheight'] ?? $transaction->block_height,
            ]);
            Log::debug("          Updated confirmations ({$oldConfirmations} -> {$newConfirmations}) but keeping pending status (threshold: {$requiredConfirmations})");
            if ($isFeaturedPayment) {
                Log::info("[FEATURED LISTING] Still pending - waiting for {$requiredConfirmations} confirmations (currently at {$newConfirmations})");
            }
            return;
        }

        // Process full confirmation update (will trigger status change and balance update)
        Log::debug("          Updating confirmations: {$oldConfirmations} -> {$newConfirmations}");
        if ($isFeaturedPayment) {
            Log::info("[FEATURED LISTING] ✅ Reached required confirmations! Calling updateConfirmations() which should trigger processConfirmation()");
        }

        $transaction->updateConfirmations(
            $newConfirmations,
            $txData['blockhash'] ?? $transaction->block_hash,
            $txData['blockheight'] ?? $transaction->block_height
        );

        Log::info("Updated BTC transaction {$transaction->txid}: {$newConfirmations} confirmations");
        
        if ($isFeaturedPayment) {
            // Verify the listing was actually marked as featured
            $listingId = $transaction->raw_transaction['listing_id'] ?? null;
            if ($listingId) {
                $listing = \App\Models\Listing::find($listingId);
                if ($listing && $listing->is_featured) {
                    Log::info("[FEATURED LISTING] ✓ VERIFIED: Listing {$listingId} is now featured!");
                } elseif ($listing) {
                    Log::error("[FEATURED LISTING] ✗ ERROR: Listing {$listingId} exists but is_featured=false! processConfirmation may not have run!");
                } else {
                    Log::error("[FEATURED LISTING] ✗ ERROR: Listing {$listingId} not found!");
                }
            }
        }
    }

    /**
     * Get current Bitcoin price in USD.
     */
    /**
     * Current BTC/USD rate from the hourly exchange:update snapshot. Views call
     * this per render, so it must never make a network request.
     */
    public static function getCurrentPrice(): float
    {
        return \App\Models\ExchangeRate::getRate('btc') ?? 0.0;
    }

    /**
     * Confirmations a transaction of the given USD value needs before it is
     * credited, per the bitcoinrpc.confirmation_tiers config. An unknown
     * value gets the strictest (top-tier) requirement.
     */
    public static function requiredConfirmationsFor(?float $usdValue): int
    {
        $max = (int) config('bitcoinrpc.confirmations_required', 6);

        if ($usdValue === null || $usdValue <= 0) {
            return $max;
        }

        foreach (config('bitcoinrpc.confirmation_tiers', []) as $tier) {
            if ($usdValue < $tier['max_usd']) {
                return max(1, min((int) $tier['confirmations'], $max));
            }
        }

        return $max;
    }

    /**
     * Convert BTC to USD.
     */
    public static function convertToUsd(float $btcAmount): float
    {
        return convert_crypto_to_usd($btcAmount, 'btc');
    }

    /**
     * Get wallet info from Bitcoin node.
     */
    public function getWalletInfo(string $walletName): array
    {
        try {
            return $this->node->getWalletInfo($walletName);
        } catch (\Exception $e) {
            Log::error("Failed to get wallet info for {$walletName}: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Create new wallet on Bitcoin node.
     */
    public function createWallet(string $walletName): bool
    {
        try {
            // disable_private_keys, blank, passphrase, avoid_reuse, descriptors (node default),
            // load_on_startup=true so the wallet survives bitcoind restarts.
            $this->node->createWallet($walletName, false, false, '', false, null, true);
            return true;
        } catch (\Exception $e) {
            Log::error("Failed to create wallet {$walletName}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Generate new address from Bitcoin node.
     */
    public function getNewAddress(string $walletName): ?string
    {
        try {
            return $this->client->wallet($walletName)->getNewAddress();
        } catch (\Exception $e) {
            Log::error("Failed to generate address for {$walletName}: " . $e->getMessage());
            return null;
        }
    }

    // search wallet using client
    public function searchWallet(string $walletName): bool
    {
        try {
            $wallets = $this->node->listWallets();
            return in_array($walletName, $wallets->toArray());
        } catch (\Exception $e) {
            Log::error("Failed to search wallet {$walletName}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Return all wallet names currently loaded on the node.
     */
    public function listLoadedWallets(): ?array
    {
        try {
            $result = $this->node->listWallets();
            if (is_object($result) && method_exists($result, 'result')) {
                return (array) $result->result();
            }
            return (array) $result;
        } catch (\Exception $e) {
            Log::error('listLoadedWallets failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Load an existing wallet file from disk.
     * Returns 'loaded', 'not_found', or 'error'.
     */
    public function loadWallet(string $walletName): string
    {
        try {
            $this->node->loadWallet($walletName, true); // load_on_startup
            return 'loaded';
        } catch (\Exception $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, '-35') || str_contains($msg, 'already loaded')) {
                return 'loaded';
            }
            if (str_contains($msg, '-18') || str_contains($msg, 'not found') || str_contains($msg, 'does not exist')) {
                return 'not_found';
            }
            Log::warning("loadWallet({$walletName}) error: {$msg}");
            return 'error';
        }
    }

    public function generateBTCWallet(string $name) : void
    {
        if (!$this->ensureWalletLoaded($name, true)) {
            Log::error("Could not load or create Bitcoin wallet {$name} on the node");
        }
    }

    /**
     * Get wallet balance from Bitcoin node.
     *
     * @param string $walletName
     * @return float|null Balance in BTC, null on failure
     */
    public function getWalletBalance(string $walletName): ?float
    {
        if (!$this->ensureWalletLoaded($walletName)) {
            Log::debug("No wallet file on node for {$walletName}; balance left to local reconciliation");
            return null;
        }

        try {
            $wallet = $this->client->wallet($walletName);
            $balanceResponse = $wallet->getBalance();
            $balance = is_object($balanceResponse) && method_exists($balanceResponse, 'result')
                ? (float) $balanceResponse->result()
                : (float) $balanceResponse;

            return $balance;
        } catch (\Exception $e) {
            Log::error("Failed to get balance for wallet {$walletName}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Get appropriate fee rate (sat/vB) based on transaction amount.
     *
     * @param float $amount Amount in BTC
     * @return int Fee rate in satoshis per virtual byte
     */
    public static function getFeeRateForAmount(float $amount): int
    {
        $feeTiers = config('bitcoinrpc.fee_tiers', [
            ['min' => 0.0001, 'max' => 0.001, 'rate' => 5],
            ['min' => 0.001, 'max' => 0.01, 'rate' => 10],
            ['min' => 0.01, 'max' => 0.1, 'rate' => 20],
            ['min' => 0.1, 'max' => 1.0, 'rate' => 30],
            ['min' => 1.0, 'max' => null, 'rate' => 50],
        ]);

        foreach ($feeTiers as $tier) {
            if ($amount >= $tier['min'] && ($tier['max'] === null || $amount < $tier['max'])) {
                return $tier['rate'];
            }
        }

        // Default fallback (should never reach here with proper config)
        return 10;
    }

    /**
     * Estimate transaction fee based on number of outputs and fee rate.
     *
     * @param int $numOutputs Number of outputs in the transaction
     * @param int $feeRate Fee rate in satoshis per virtual byte
     * @return float Estimated fee in BTC
     */
    public static function estimateTransactionFee(int $numOutputs, int $feeRate): float
    {
        // Estimate transaction size in vBytes
        // Typical sizes: input ~148 vB, output ~34 vB, overhead ~10 vB
        $numInputs = 1; // Assuming 1 input for simplicity; adjust as needed
        $txSize = (148 * $numInputs) + (34 * $numOutputs) + 10;

        // Calculate fee in satoshis
        $feeSatoshis = $txSize * $feeRate;

        // Convert to BTC
        return $feeSatoshis / 100_000_000;
    }

    /**
     * Send Bitcoin from user's wallet to address.
     *
     * @param string $walletName User's wallet name (username_pri)
     * @param string $address Recipient Bitcoin address
     * @param float $amount Amount in BTC
     * @param bool $subtractFeeFromAmount If true, fee is deducted from amount (sender pays less)
     * @return string|null Transaction ID or null on failure
     */
    /**
     * Send Bitcoin from wallet to address.
     *
     * @param string $walletName
     * @param string $address
     * @param float $amount
     * @param bool $subtractFeeFromAmount If true, deduct fee from amount instead of adding on top
     * @return string|null Transaction ID on success, null on failure
     */
    public static function sendBitcoin(string $walletName, string $address, float $amount, bool $subtractFeeFromAmount = false): ?string
    {
        $repository = new self();

        try {
            // Validate wallet exists (and load it if bitcoind dropped it on restart)
            if (!$repository->ensureWalletLoaded($walletName)) {
                Log::error("Wallet not found: {$walletName}");
                return null;
            }

            // Load wallet
            $wallet = $repository->client->wallet($walletName);

            // Check available balance
            $balanceResponse = $wallet->getBalance();
            $balance = is_object($balanceResponse) && method_exists($balanceResponse, 'result')
                ? (float) $balanceResponse->result()
                : (float) $balanceResponse;

            if ($balance < $amount) {
                Log::error("Insufficient balance in wallet {$walletName}: {$balance} < {$amount}");
                return null;
            }

            // Calculate fee rate based on transaction amount using fee tiers
            $feeRate = static::getFeeRateForAmount($amount);

            // Send transaction with calculated fee rate
            // Parameters: address, amount, comment, comment_to, subtractFee, replaceable, conf_target, estimate_mode, avoid_reuse, fee_rate
            $txidResponse = $wallet->sendToAddress(
                $address,
                $amount,
                '',                      // comment
                '',                      // comment_to
                $subtractFeeFromAmount,  // subtractfeefromamount - deduct fee from amount if true
                true,                    // replaceable (BIP125)
                null,                    // conf_target
                'unset',                 // estimate_mode
                null,                    // avoid_reuse
                $feeRate                 // fee_rate in sat/vB
            );
            $txid = is_object($txidResponse) && method_exists($txidResponse, 'result')
                ? $txidResponse->result()
                : $txidResponse;

            if (!$txid) {
                Log::error("Failed to send Bitcoin from {$walletName} to {$address}");
                return null;
            }

            Log::info("Bitcoin sent successfully", [
                'wallet' => $walletName,
                'to' => $address,
                'amount' => $amount,
                'fee_rate' => $feeRate,
                'txid' => $txid,
            ]);

            return $txid;

        } catch (\Exception $e) {
            Log::error("Error sending Bitcoin: " . $e->getMessage(), [
                'wallet' => $walletName,
                'address' => $address,
                'amount' => $amount,
            ]);
            return null;
        }
    }
}
