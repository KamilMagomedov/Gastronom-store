<?php

namespace Tests\Unit;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transaction;
use Tests\TestCase;

class TransactionAdminReadOnlyTest extends TestCase
{
    public function test_transactions_cannot_be_manually_modified(): void
    {
        $transaction = new Transaction();

        $this->assertFalse(TransactionResource::canCreate());
        $this->assertFalse(
            TransactionResource::canEdit($transaction)
        );
        $this->assertFalse(
            TransactionResource::canDelete($transaction)
        );
        $this->assertFalse(
            TransactionResource::canDeleteAny()
        );
        $this->assertTrue(
            TransactionResource::canView($transaction)
        );
    }

    public function test_transaction_resource_has_no_mutation_pages(): void
    {
        $pages = TransactionResource::getPages();

        $this->assertArrayHasKey('index', $pages);
        $this->assertArrayNotHasKey('create', $pages);
        $this->assertArrayNotHasKey('edit', $pages);
    }
}
