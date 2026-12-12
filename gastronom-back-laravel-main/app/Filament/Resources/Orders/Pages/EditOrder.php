<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use App\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, [
            'delivery_phone',
            'delivery_notes',
            'delivery_city',
            'delivery_street',
            'delivery_building',
            'delivery_apartment',
            'delivery_entrance',
            'delivery_postal_code',
            'delivery_floor',
            'delivery_latitude',
            'delivery_longitude',
            'notes',
        ]);
    }

    protected function handleRecordUpdate(
        Model $record,
        array $data
    ): Model {
        $safeData = $this->mutateFormDataBeforeSave($data);

        return DB::transaction(function () use (
            $record,
            $safeData
        ): Model {
            $order = Order::query()
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($safeData !== []) {
                $order->updateQuietly($safeData);
            }

            return $order->refresh();
        }, 3);
    }

    public function getTitle(): string
    {
        return __('enums.order.resource.edit_title');
    }
}
