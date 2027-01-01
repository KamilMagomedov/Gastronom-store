<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod as PaymentMethodType;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

use function Illuminate\Support\enum_value;

class Order extends Model
{
    /** @use HasFactory<\Database\Factories\OrderFactory> */
    use HasFactory;

    private const FINANCIAL_FIELDS = ['subtotal', 'shipping_amount', 'delivery_cost', 'total_amount'];

    private const SETTLED_STATUSES = [
        PaymentStatus::PAID->value,
        PaymentStatus::PARTIALLY_REFUNDED->value,
        PaymentStatus::REFUNDED->value,
    ];

    protected $fillable = [
        'customer_id',
        'total_amount',
        'subtotal',
        'shipping_amount',
        'delivery_method_id',
        'delivery_cost',
        'delivery_phone',
        'delivery_notes',
        'delivery_street',
        'delivery_city',
        'delivery_apartment',
        'delivery_postal_code',
        'delivery_latitude',
        'delivery_longitude',
        'delivery_building',
        'delivery_entrance',
        'delivery_floor',
        'payment_method_id',
        'status',
        'payment_status',
        'notes',
        'delivered_at',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'delivery_cost' => 'decimal:2',
        'delivery_latitude' => 'decimal:8',
        'delivery_longitude' => 'decimal:8',
        'delivered_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updated(function (Order $order) {
            if ($order->wasChanged('status') && $order->status === OrderStatus::COMPLETED->value) {
                foreach ($order->orderItems as $item) {
                    ProductSale::updateSales(
                        $item->product_id,
                        $item->quantity,
                        $item->total_price
                    );
                }
            }
        });

        static::saved(function (Order $order): void {
            if ($order->isDirty(self::FINANCIAL_FIELDS)) {
                $order->recalculateTotals();
            }
        });
    }

    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    /** Check the final write set after saving/updating observers, including quiet saves. */
    protected function getDirtyForUpdate(): array
    {
        $dirty = parent::getDirtyForUpdate();
        $this->assertFinancialChangesAllowed($dirty);

        return $dirty;
    }

    protected function incrementOrDecrement($column, $amount, $extra, $method): int|bool
    {
        if (! $this->exists) {
            return parent::incrementOrDecrement($column, $amount, $extra, $method);
        }

        return $this->getConnection()->transaction(function () use ($column, $amount, $extra, $method): int|bool {
            $this->assertFinancialChangesAllowed([$column => $amount] + $extra);

            return parent::incrementOrDecrement($column, $amount, $extra, $method);
        });
    }

    private function assertFinancialChangesAllowed(array $changes): void
    {
        $changesTotals = array_intersect(self::FINANCIAL_FIELDS, array_keys($changes)) !== [];
        $settling = in_array(enum_value($changes['payment_status'] ?? null), self::SETTLED_STATUSES, true);
        $resetting = array_key_exists('payment_status', $changes) && ! $settling;

        if (! $changesTotals && ! $resetting) {
            return;
        }

        $current = $this->lockCurrentOrder();
        if ($resetting && $current->hasSettledPayment()) {
            throw new DomainException('A settled payment cannot be reset.');
        }

        if ($changesTotals && ($settling || $current->totalsAreLocked())) {
            throw new DomainException('Order totals are locked by a payment.');
        }
    }

    private function lockCurrentOrder(): self
    {
        return $this->newQuery()->lockForUpdate()->findOrFail($this->getKeyForSaveQuery());
    }

    private function totalsAreLocked(): bool
    {
        return $this->hasSettledPayment() || $this->hasActiveBankPayment();
    }

    private function hasSettledPayment(): bool
    {
        if (in_array($this->payment_status, self::SETTLED_STATUSES, true)) {
            return true;
        }

        // Lock the order first, then read current payments even inside a repeatable-read transaction.
        return $this->transactions()
            ->whereIn('status', [TransactionStatus::COMPLETED, TransactionStatus::REFUNDED])
            ->lockForUpdate()
            ->first(['id']) !== null;
    }

    /** Read after locking the order, including when validating a repeated decline. */
    public function hasActiveBankPayment(): bool
    {
        return $this->transactions()
            ->whereIn('status', [TransactionStatus::PROCESSING, TransactionStatus::PENDING])
            ->where(function (Builder $query): void {
                $query->whereNotNull('gateway')
                    ->orWhere('payment_method', '!=', PaymentMethodType::CASH)
                    ->orWhereNull('payment_method');
            })
            ->lockForUpdate()
            ->first(['id']) !== null;
    }

    /** Called after marking the attempt failed, with this order locked in the same transaction. */
    public function applyPaymentFailure(): bool
    {
        if ($this->hasSettledPayment()) {
            return true;
        }

        return $this->update([
            'payment_status' => $this->hasActiveBankPayment()
                ? PaymentStatus::PENDING->value
                : PaymentStatus::FAILED->value,
        ]);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function deliveryMethod(): BelongsTo
    {
        return $this->belongsTo(\App\Models\DeliveryMethod::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(\App\Models\PaymentMethod::class);
    }

    public function getStatusLabel(): string
    {
        return OrderStatus::tryFrom($this->status)?->getLabel() ?? $this->status;
    }

    public function getStatusColor(): string
    {
        return OrderStatus::tryFrom($this->status)?->getColor() ?? 'default';
    }

    public function getPaymentStatusLabel(): string
    {
        return PaymentStatus::tryFrom($this->payment_status)?->getLabel() ?? $this->payment_status;
    }

    public function getPaymentStatusColor(): string
    {
        return PaymentStatus::tryFrom($this->payment_status)?->getColor() ?? 'default';
    }

    public function getDeliveryCost(): float
    {
        return $this->delivery_cost ?? $this->deliveryMethod?->cost ?? 0.00;
    }

    public function recalculateTotals(): void
    {
        if (! $this->exists) {
            return;
        }

        $this->getConnection()->transaction(function (): void {
            $current = $this->lockCurrentOrder();
            if ($current->totalsAreLocked()) {
                return;
            }

            $subtotal = $current->orderItems()->sum('total_price');
            $current->fill([
                'subtotal' => $subtotal,
                'total_amount' => $subtotal + $current->shipping_amount + $current->delivery_cost,
            ]);

            $totals = ['subtotal', 'total_amount'];
            if ($current->isDirty($totals)) {
                $current->newQuery()->whereKey($current->getKey())->update($current->only($totals));
            }

            $this->fill($current->only(self::FINANCIAL_FIELDS))->syncOriginalAttributes(self::FINANCIAL_FIELDS);
        });
    }
}
