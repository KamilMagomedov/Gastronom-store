<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Payment\Exceptions\PaymentException;
use App\Services\Payment\Exceptions\WebhookConflictException;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\PaymentManager;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function __construct(
        private PaymentManager $paymentManager
    ) {}

    public function initiate(Request $request, Order $order)
    {
        if ($order->customer_id !== auth('customers')->id()) {
            return ApiResponse::laravelError('Access denied', statusCode: 403);
        }

        if ($order->payment_status === 'paid') {
            return ApiResponse::laravelError('Order is already paid', statusCode: 422);
        }

        $validated = $request->validate([
            'payment_method_type' => ['nullable', 'string', 'in:bank_card,sbp'],
        ]);

        try {
            $result = $this->paymentManager->initiateOnlinePayment(
                $order,
                $validated['payment_method_type'] ?? null
            );

            if (! $result) {
                return ApiResponse::laravelError('This payment method does not support online payment', statusCode: 422);
            }

            return ApiResponse::success([
                'payment_url' => $result['payment_url'],
                'transaction_id' => $result['transaction_id'],
                'payment_method_type' => $result['payment_method_type'] ?? 'bank_card',
            ]);
        } catch (PaymentException $e) {
            Log::error('Payment initiation failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::laravelError($e->getMessage(), statusCode: 422);
        } catch (\Throwable $e) {
            Log::error('Payment provider request failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::laravelError(
                'Payment service is temporarily unavailable',
                statusCode: 502
            );
        }
    }

    public function webhook(Request $request, string $gateway)
    {
        try {
            $paymentGateway = $this->paymentManager->resolve($gateway);
            $payload = $paymentGateway instanceof TinkoffGateway
                ? $this->tinkoffNotification($request)
                : $request->all();
            $paymentGateway->handleWebhook($payload);

            return response('OK', 200);
        } catch (WebhookConflictException $e) {
            Log::error('Payment webhook requires reconciliation', [
                'order_id' => $e->orderId,
            ]);

            return response('ERROR', 409);
        } catch (PaymentException $e) {
            Log::warning('Payment webhook rejected', ['exception_class' => $e::class]);

            return response('ERROR', 400);
        } catch (\Throwable $e) {
            Log::error('Payment webhook processing failed', [
                'exception_class' => $e::class,
            ]);

            return response('ERROR', 500);
        }
    }

    /** The bank signs the original JSON values, before input normalization or query merging. */
    private function tinkoffNotification(Request $request): array
    {
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || array_is_list($payload)) {
            throw new PaymentException('Invalid Tinkoff notification body');
        }

        return $payload;
    }

    public function callback(Order $order, Request $request)
    {
        return ApiResponse::success([
            'order_id' => $order->id,
            'payment_status' => $order->payment_status,
            'status' => $order->status,
        ]);
    }
}
