<?php

namespace Tests\Unit;

use App\Repositories\BitcoinRepository;
use Tests\TestCase;

class BitcoinConfirmationTiersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bitcoinrpc.confirmations_required' => 6,
            'bitcoinrpc.confirmation_tiers' => [
                ['max_usd' => 1000.0, 'confirmations' => 1],
                ['max_usd' => 10000.0, 'confirmations' => 3],
            ],
        ]);
    }

    public function test_small_transactions_need_one_confirmation(): void
    {
        $this->assertSame(1, BitcoinRepository::requiredConfirmationsFor(5.0));
        $this->assertSame(1, BitcoinRepository::requiredConfirmationsFor(999.99));
    }

    public function test_medium_transactions_need_three_confirmations(): void
    {
        $this->assertSame(3, BitcoinRepository::requiredConfirmationsFor(1000.0));
        $this->assertSame(3, BitcoinRepository::requiredConfirmationsFor(9999.99));
    }

    public function test_large_transactions_need_the_top_tier(): void
    {
        $this->assertSame(6, BitcoinRepository::requiredConfirmationsFor(10000.0));
        $this->assertSame(6, BitcoinRepository::requiredConfirmationsFor(250000.0));
    }

    public function test_unknown_value_fails_safe_to_the_top_tier(): void
    {
        $this->assertSame(6, BitcoinRepository::requiredConfirmationsFor(null));
        $this->assertSame(6, BitcoinRepository::requiredConfirmationsFor(0.0));
    }
}
