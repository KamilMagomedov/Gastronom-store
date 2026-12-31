<?php

namespace Tests\Unit;

use App\Events\CustomerCreated;
use App\Events\ResendOTPCreated;
use App\Listeners\SendCustomerOTPVerificationListener;
use App\Listeners\SendNewOTPListener;
use App\Models\Customer;
use App\Notifications\SendOTPVerificationNotification;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class OtpFailureLoggingTest extends TestCase
{
    private TestHandler $logs;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logs = new TestHandler;
        Log::swap(new Logger('otp', [$this->logs]));
        $this->customer = Customer::factory()->make(['id' => 73, 'email' => 'otp@example.test']);
    }

    public static function codes(): array
    {
        return [
            'four digits' => ['6815'],
            'leading zeros' => ['0042'],
        ];
    }

    #[DataProvider('codes')]
    public function test_notification_failure_logs_only_safe_diagnostics(string $otp): void
    {
        $notification = new SendOTPVerificationNotification($otp, $this->customer->id);
        $job = new SendQueuedNotifications($this->customer, $notification, ['mail']);

        $this->assertSafeFailureLogs($job, 'Send to customer OTP notification failed');
    }

    #[DataProvider('codes')]
    public function test_queued_listener_failure_logs_only_safe_diagnostics(string $otp): void
    {
        $event = new CustomerCreated($this->customer, $otp);
        $job = new CallQueuedListener(SendCustomerOTPVerificationListener::class, 'handle', [$event]);

        $this->assertSafeFailureLogs($job, 'Failed to send OTP');
    }

    private function assertSafeFailureLogs(SendQueuedNotifications|CallQueuedListener $job, string $message): void
    {
        $exceptions = [
            new RuntimeException('password=synthetic-password'),
            new LogicException('Authorization: Bearer synthetic-token'),
        ];

        foreach ($exceptions as $exception) {
            $job->failed($exception);
        }

        $records = $this->logs->getRecords();
        $this->assertCount(2, $records);
        foreach ($records as $index => $record) {
            $this->assertSame(Level::Error, $record->level);
            $this->assertSame($message, $record->message);
            $this->assertSame([
                'customer_id' => $this->customer->id,
                'exception_class' => $exceptions[$index]::class,
            ], $record->context);
            $this->assertSame([], $record->extra);
        }
    }

    public function test_registration_and_resend_queue_and_deliver_the_code_by_mail(): void
    {
        Queue::fake();
        config(['mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array']]);
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        (new SendCustomerOTPVerificationListener)->handle(new CustomerCreated($this->customer, '0042'));
        (new SendNewOTPListener)->handle(new ResendOTPCreated($this->customer, '6815'));

        $jobs = Queue::pushed(SendQueuedNotifications::class);
        $this->assertCount(2, $jobs);
        foreach (['0042', '6815'] as $index => $otp) {
            $job = $jobs[$index];
            $this->assertInstanceOf(SendOTPVerificationNotification::class, $job->notification);
            $this->assertTrue($job->afterCommit);
            $this->assertSame(['mail'], $job->channels);
            $job->handle(app(ChannelManager::class));

            $mail = $transport->messages()->sole()->getOriginalMessage();
            $this->assertSame($this->customer->email, $mail->getTo()[0]->getAddress());
            $this->assertSame('Your Verification Code', $mail->getSubject());
            $this->assertStringContainsString($otp, $mail->getTextBody());
            $this->assertStringContainsString($otp, $mail->getHtmlBody());
            $transport->flush();
        }
        $this->assertSame([], $this->logs->getRecords());
    }
}
