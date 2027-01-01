<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\PaymentManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PostCondition;
use Tests\TestCase;

class TinkoffWebhookAtomicityTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([]);
        $this->logs = new TestHandler;
        Log::swap(new Logger('fixture', [$this->logs]));
        $manager = new PaymentManager;
        $manager->register('tinkoff', new TinkoffGateway([
            'terminal_key' => 'fixture-terminal',
            'secret_key' => 'fixture-password',
        ]));
        $this->app->instance(PaymentManager::class, $manager);
        $this->order = Order::factory()->for(PaymentMethod::factory()->sbp(), 'paymentMethod')->create([
            'status' => 'pending', 'payment_status' => 'pending',
            'shipping_amount' => '0.00', 'delivery_cost' => '19.99',
        ])->refresh();
    }

    private function attempt(array $changes = []): Transaction
    {
        return Transaction::factory()->for($this->order)->create($changes + [
            'customer_id' => $this->order->customer_id,
            'amount' => '19.99', 'currency' => 'RUB', 'payment_method' => 'card',
            'gateway' => 'tinkoff', 'gateway_order_id' => 'attempt-test',
            'gateway_transaction_id' => null, 'status' => 'processing',
            'gateway_response' => null, 'processed_at' => null, 'notes' => null,
        ]);
    }

    private function sendWebhook(array $changes = []): TestResponse
    {
        $payload = $changes + [
            'TerminalKey' => 'fixture-terminal', 'OrderId' => 'attempt-test',
            'PaymentId' => '000123', 'Amount' => 1999, 'Success' => true,
            'Status' => 'CONFIRMED', 'ErrorCode' => '0',
        ];
        $fields = $payload + ['Password' => 'fixture-password'];
        ksort($fields);
        $payload['Token'] ??= hash('sha256', implode('', $fields));

        $response = $this->postJson(route('api.payments.webhook', ['gateway' => 'tinkoff']), $payload, options: JSON_PRESERVE_ZERO_FRACTION);
        Http::assertNothingSent();

        return $response;
    }

    #[PostCondition]
    protected function assertWebhookLogsAreSafe(): void
    {
        foreach ($this->logs->getRecords() as $record) {
            $this->assertSame([], array_diff(array_keys($record->context), ['order_id', 'exception_class']));
            $this->assertSame([], $record->extra);
            $this->assertDoesNotMatchRegularExpression('/SQLSTATE|fixture-|000123|Token|Password/', json_encode($record, JSON_THROW_ON_ERROR));
        }
    }

    private function snapshot(): array
    {
        return [
            $this->order->fresh()->getRawOriginal(),
            $this->order->transactions()->orderBy('id')->get()->map->getRawOriginal()->all(),
        ];
    }

    public static function finalEvents(): iterable
    {
        foreach ([false, true] as $legacy) {
            $prefix = $legacy ? 'legacy ' : 'reserved ';
            yield $prefix.'confirmed' => [$legacy, []];
            yield $prefix.'rejected' => [$legacy, ['Status' => 'REJECTED', 'Success' => false, 'ErrorCode' => '1']];
        }
    }

    #[DataProvider('finalEvents')]
    public function test_exception_rolls_back_every_write_then_retry_is_idempotent(bool $legacy, array $event): void
    {
        if ($legacy) {
            $event['OrderId'] = (string) $this->order->id;
        } else {
            $this->attempt();
        }
        $before = $this->snapshot();
        $fail = true;
        Order::saved(static function () use (&$fail): void {
            if ($fail) {
                DB::select('select ? from nonexistent_webhook_fixture', ['fixture-sql-binding']);
            }
        });

        $result = $this->sendWebhook($event);
        $this->assertSame($before, $this->snapshot());
        $result->assertServerError()->assertContent('ERROR');

        $fail = false;
        $this->sendWebhook($event)->assertOk()->assertContent('OK');
        $tx = $this->order->transactions()->sole();
        $this->assertSame('000123', $tx->gateway_transaction_id);
        $this->assertSame('19.99', $tx->amount);
        $this->assertSame(1999, $tx->gateway_response['Amount']);
        $this->assertSame('000123', $tx->gateway_response['PaymentId']);
        $this->assertSame(! isset($event['Status']), $tx->gateway_response['Success']);
        $this->assertSame(isset($event['Status']) ? 'failed' : 'completed', $tx->status->value);
        $this->assertSame(isset($event['Status']) ? 'failed' : 'paid', $this->order->fresh()->payment_status);

        $committed = $this->snapshot();
        $this->travel(1)->minute();
        $this->sendWebhook($event)->assertOk()->assertContent('OK');
        $this->assertSame($committed, $this->snapshot());
    }

    public function test_first_write_already_belongs_to_the_webhook_transaction(): void
    {
        $this->attempt();
        $before = DB::transactionLevel();
        $writes = [];
        DB::listen(static function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^(insert|update|delete)\b/i', $query->sql)) {
                $writes[] = $query->connection->transactionLevel();
            }
        });

        $this->sendWebhook()->assertOk();
        $this->assertNotEmpty($writes);
        $this->assertGreaterThan($before, min($writes));
        $this->assertSame($before, DB::transactionLevel());
    }

    public static function cancelledWrites(): iterable
    {
        foreach ([Order::class, Transaction::class] as $model) {
            foreach (['saving', 'updating'] as $event) {
                yield class_basename($model).' '.$event => [$model, $event, false];
            }
            yield class_basename($model).' rejected' => [$model, 'updating', true];
        }
        yield 'legacy creation' => [Transaction::class, 'creating', false];
    }

    #[DataProvider('cancelledWrites')]
    public function test_cancelled_save_is_never_acknowledged(string $model, string $event, bool $rejected): void
    {
        $payload = $rejected ? ['Status' => 'REJECTED', 'Success' => false, 'ErrorCode' => '1'] : [];
        if ($event === 'creating') {
            $payload['OrderId'] = (string) $this->order->id;
        } else {
            $this->attempt();
        }
        $before = $this->snapshot();
        $cancel = true;
        $model::$event(static function () use (&$cancel): bool {
            return ! $cancel;
        });

        $this->sendWebhook($payload)->assertServerError()->assertContent('ERROR');
        $this->assertSame($before, $this->snapshot());
        $cancel = false;
        $this->sendWebhook($payload)->assertOk()->assertContent('OK');
        $this->assertSame($rejected ? 'failed' : 'paid', $this->order->fresh()->payment_status);
        $this->assertSame($rejected ? 'failed' : 'completed', $this->order->transactions()->sole()->status->value);
    }

    public function test_query_exception_is_a_server_error(): void
    {
        $this->attempt();
        Order::updating(static fn (): array => DB::select('select * from nonexistent_webhook_fixture'));
        $this->sendWebhook()->assertServerError()->assertContent('ERROR');
    }

    public function test_logs_never_include_untrusted_webhook_fields_or_sql_bindings(): void
    {
        $this->attempt();
        Order::updating(static fn (): array => DB::select('select ? from nonexistent_webhook_fixture', ['fixture-sql-binding']));
        $this->sendWebhook(['Token' => 'fixture-token', 'PaymentId' => 'unverified-id'])->assertStatus(400);
        $response = $this->sendWebhook(['Message' => 'fixture-bank-message']);
        $this->assertNotEmpty($this->logs->getRecords());
        foreach ($this->logs->getRecords() as $record) {
            $logged = json_encode([$record->message, $record->context, $record->extra], JSON_THROW_ON_ERROR);
            foreach (['fixture-', 'unverified-id', 'SQLSTATE', 'nonexistent_webhook_fixture', 'Token', 'Password', '000123'] as $marker) {
                $this->assertStringNotContainsString($marker, $logged);
            }
        }
        $response->assertServerError()->assertContent('ERROR');
    }

    public static function mismatches(): iterable
    {
        yield 'contradictory rejection' => [[], ['Status' => 'REJECTED', 'Success' => true]];
        yield 'init amount disagrees' => [['status' => 'pending', 'gateway_response' => ['Amount' => 1998]], []];
        yield 'init currency disagrees' => [['status' => 'pending', 'gateway_response' => ['Currency' => 'EUR']], []];
        yield 'init id disagrees' => [['status' => 'pending', 'gateway_response' => ['PaymentId' => '8804']], []];
        yield 'intermediate cannot bind a different id' => [['gateway_response' => ['PaymentId' => '8804']], ['Status' => 'AUTHORIZED']];
        yield 'init amount was a float' => [['status' => 'pending', 'gateway_response' => ['Amount' => 1999.0]], []];
        yield 'failure with inconsistent pending order' => [
            ['status' => 'failed', 'gateway_transaction_id' => '000123', 'gateway_response' => ['Status' => 'REJECTED']],
            ['Status' => 'REJECTED', 'Success' => false, 'ErrorCode' => '1'],
        ];
        yield 'attempt amount' => [['amount' => '19.98'], []];
        yield 'attempt currency' => [['currency' => 'USD'], []];
        yield 'wrong gateway' => [['gateway' => 'sberbank'], []];
        yield 'offline attempt' => [['payment_method' => 'cash'], []];
        yield 'wrong attempt' => [[], ['OrderId' => 'another-attempt']];
        yield 'wrong payment' => [['gateway_transaction_id' => '123'], []];
        yield 'bank currency' => [[], ['Currency' => 'USD']];
        yield 'bank amount' => [[], ['Amount' => 1998]];
        yield 'fractional kopecks' => [[], ['Amount' => 1999.1]];
        yield 'float with zero fraction' => [[], ['Amount' => 1999.0]];
        yield 'exponent' => [[], ['Amount' => '1.999e3']];
        yield 'ambiguous identifier' => [[], ['PaymentId' => true]];
        yield 'unknown status' => [[], ['Status' => 'UNRECOGNIZED']];
        yield 'inconsistent success' => [[], ['Success' => false]];
        yield 'inconsistent code' => [[], ['ErrorCode' => '1']];
        yield 'refunded attempt' => [['status' => 'refunded'], []];
        yield 'late success after failure' => [['status' => 'failed'], []];
        yield 'completed without paid order' => [['status' => 'completed', 'gateway_transaction_id' => '000123'], []];
        yield 'legacy foreign gateway' => [['gateway' => 'sberbank', 'gateway_order_id' => null, 'gateway_transaction_id' => '000123'], ['OrderId' => null]];
        yield 'legacy unrelated attempt' => [['gateway_transaction_id' => '000123'], ['OrderId' => null]];
        yield 'legacy alongside modern attempt' => [[], ['OrderId' => null]];
    }

    #[DataProvider('mismatches')]
    public function test_mismatch_is_not_applied_or_acknowledged(array $attributes, array $payload): void
    {
        $this->attempt($attributes);
        if (array_key_exists('OrderId', $payload) && $payload['OrderId'] === null) {
            $payload['OrderId'] = (string) $this->order->id;
        }
        $this->assertRejectedWithoutChanges($payload);
    }

    private function assertRejectedWithoutChanges(array $payload): void
    {
        $before = $this->snapshot();
        for ($i = 0; $i < 2; $i++) {
            $result = $this->sendWebhook($payload);
            $this->assertContains($result->status(), [400, 409]);
            $result->assertContent('ERROR');
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_customer_must_own_attempt(): void
    {
        $this->attempt(['customer_id' => Customer::factory()->create()->id]);
        $this->assertRejectedWithoutChanges([]);
    }

    public function test_numeric_order_id_does_not_authorize_an_offline_payment(): void
    {
        $this->order->update(['payment_method_id' => PaymentMethod::factory()->cash()->create()->id]);
        $this->assertRejectedWithoutChanges(['OrderId' => (string) $this->order->id]);
    }

    public function test_refunded_order_with_stale_payment_status_is_not_automatically_settled(): void
    {
        $this->order->update(['status' => 'refunded']);
        $this->attempt();
        $this->assertRejectedWithoutChanges([]);
    }

    public function test_the_order_payment_method_must_belong_to_tinkoff(): void
    {
        $this->order->update(['payment_method_id' => PaymentMethod::factory()->online()->create()->id]);
        $this->attempt();
        $this->assertRejectedWithoutChanges([]);
    }

    public function test_failed_attempt_does_not_downgrade_another_successful_payment(): void
    {
        $this->order->update(['payment_status' => 'paid']);
        $paid = $this->attempt(['status' => 'completed', 'gateway_order_id' => 'original', 'gateway_transaction_id' => '8804'])->refresh();
        $this->attempt();
        $this->sendWebhook(['Status' => 'REJECTED', 'Success' => false, 'ErrorCode' => '1'])->assertOk()->assertContent('OK');
        $this->assertSame('paid', $this->order->fresh()->payment_status);
        $this->assertSame($paid->getRawOriginal(), $paid->fresh()->getRawOriginal());
    }

    public function test_only_last_decline_fails_order_and_failure_replay_is_safe(): void
    {
        $this->attempt();
        $this->attempt(['gateway_order_id' => 'second']);
        $decline = ['Status' => 'REJECTED', 'Success' => false, 'ErrorCode' => '1'];
        $this->sendWebhook($decline)->assertOk()->assertContent('OK');
        $first = $this->snapshot();
        $this->assertSame('pending', $first[0]['payment_status']);
        $this->sendWebhook($decline)->assertOk()->assertContent('OK');
        $this->assertSame($first, $this->snapshot());
        $this->sendWebhook($decline + ['OrderId' => 'second', 'PaymentId' => '000124'])->assertOk()->assertContent('OK');
        $this->assertSame('failed', $this->order->fresh()->payment_status);
    }

    public static function settledOrders(): array
    {
        return [['paid'], ['partially_refunded'], ['refunded']];
    }

    #[DataProvider('settledOrders')]
    public function test_another_confirmation_cannot_overwrite_settlement(string $status): void
    {
        $this->order->update(['payment_status' => $status]);
        $this->attempt();
        $this->assertRejectedWithoutChanges([]);
    }

    public function test_other_completed_payment_is_checked_even_if_order_is_stale(): void
    {
        $this->attempt(['status' => 'completed', 'gateway_order_id' => 'original', 'gateway_transaction_id' => '8804']);
        $this->attempt();
        $this->assertRejectedWithoutChanges([]);
    }

    public function test_conflicting_history_is_not_treated_as_a_safe_duplicate(): void
    {
        $this->order->update(['payment_status' => 'paid']);
        $this->attempt([
            'status' => 'completed', 'gateway_transaction_id' => '000123',
            'gateway_response' => ['PaymentId' => '000123', 'Status' => 'REJECTED'],
        ]);
        $this->assertRejectedWithoutChanges([]);
    }

    public function test_disputed_confirmation_gets_a_non_success_response_with_a_local_reference(): void
    {
        $this->order->update(['payment_status' => 'paid']);
        $this->attempt();
        $before = $this->snapshot();
        $this->sendWebhook()->assertStatus(409)->assertContent('ERROR');
        $this->assertSame($before, $this->snapshot());
        $this->assertCount(1, $this->logs->getRecords());
        $this->assertSame(['order_id' => $this->order->id], $this->logs->getRecords()[0]->context);
    }

    public function test_payment_id_owned_by_another_order_is_never_rebound(): void
    {
        $owner = Transaction::factory()->completed()->create(['gateway_transaction_id' => '000123'])->refresh();
        $this->attempt();
        $this->assertRejectedWithoutChanges([]);
        $this->assertSame($owner->getRawOriginal(), $owner->fresh()->getRawOriginal());
    }

    public function test_late_events_cannot_replace_a_confirmed_response(): void
    {
        $this->attempt();
        $this->sendWebhook()->assertOk();
        $accepted = $this->snapshot();
        $this->travel(1)->minute();
        $this->sendWebhook(['Status' => 'AUTHORIZED'])->assertOk();
        $this->sendWebhook(['Status' => 'REJECTED', 'Success' => false, 'ErrorCode' => '1'])->assertOk();
        $this->assertSame($accepted, $this->snapshot());
    }

    public function test_intermediate_event_cannot_erase_init_or_restore_a_rejected_link(): void
    {
        $this->attempt(['status' => 'pending', 'gateway_transaction_id' => '000123',
            'gateway_response' => ['PaymentId' => '000123', 'Amount' => 1999.0, 'PaymentURL' => 'https://example.test/pay']]);
        $before = $this->snapshot();
        $this->sendWebhook(['Status' => 'AUTHORIZED'])->assertOk();
        $this->assertSame($before, $this->snapshot());
    }
}
