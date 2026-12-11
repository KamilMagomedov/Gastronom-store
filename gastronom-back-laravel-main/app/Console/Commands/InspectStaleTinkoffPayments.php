<?php

namespace App\Console\Commands;

use App\Enums\TransactionStatus;
use App\Models\Transaction;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\PaymentManager;
use App\Services\Payment\TinkoffReconciliationService;
use Illuminate\Console\Command;

class InspectStaleTinkoffPayments extends Command
{
    protected $signature = 'payments:inspect-stale-tinkoff
        {--minutes=10 : Minimum age of payment attempt in minutes}
        {--check-bank : Check bank status without changing local data}
        {--limit=20 : Maximum number of bank checks per run}';

    protected $description =
        'Inspect stale Tinkoff payments without modifying payment states';

    public function handle(
        PaymentManager $paymentManager,
        TinkoffReconciliationService $reconciliation
    ): int {
        $minutes = filter_var(
            $this->option('minutes'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($minutes === false) {
            $this->error('Minutes must be a positive integer.');

            return self::FAILURE;
        }

        $checkBank = (bool) $this->option('check-bank');
        $limit = 20;
        $gateway = null;

        if ($checkBank) {
            $limit = filter_var(
                $this->option('limit'),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            if ($limit === false || $limit > 100) {
                $this->error('Limit must be between 1 and 100.');

                return self::FAILURE;
            }

            try {
                $resolved = $paymentManager->resolve('tinkoff');

                if (
                    ! $resolved instanceof TinkoffGateway
                    || ! $resolved->isAvailable()
                ) {
                    $this->error(
                        'T-Bank gateway is unavailable for inspection.'
                    );

                    return self::FAILURE;
                }

                $gateway = $resolved;
            } catch (\Throwable) {
                $this->error(
                    'T-Bank gateway is unavailable for inspection.'
                );

                return self::FAILURE;
            }
        }

        $cutoff = now()->subMinutes($minutes);

        $count = 0;
        $failures = 0;

        Transaction::query()
            ->where('gateway', 'tinkoff')
            ->where('status', TransactionStatus::PROCESSING->value)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($transactions) use (
                &$count,
                &$failures,
                $checkBank,
                $limit,
                $gateway,
                $reconciliation
            ) {
                foreach ($transactions as $transaction) {
                    if ($checkBank && $count >= $limit) {
                        return false;
                    }

                    $count++;

                    $this->line(sprintf(
                        'Transaction #%s | Order #%s | Gateway Order ID: %s | Status: processing',
                        $transaction->id,
                        $transaction->order_id,
                        $transaction->gateway_order_id ?? 'missing'
                    ));

                    if (! $checkBank) {
                        continue;
                    }

                    try {
                        $summary = $reconciliation->inspectSummary(
                            $transaction,
                            $gateway
                        );

                        $this->line(sprintf(
                            'Bank status: %s | Classification: %s',
                            $summary['bank_status'] ?? 'unknown',
                            $summary['classification'] ?? 'unknown'
                        ));
                    } catch (\Throwable) {
                        $failures++;

                        $this->warn(sprintf(
                            'Bank inspection failed for transaction #%s.',
                            $transaction->id
                        ));
                    }
                }
            });

        if ($checkBank) {
            $this->info(
                "Inspected {$count} stale Tinkoff payment attempts."
            );
        } else {
            $this->info(
                "Found {$count} stale Tinkoff payment attempts."
            );
        }

        if ($failures > 0) {
            $this->error(
                "{$failures} bank inspection(s) failed."
            );

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
