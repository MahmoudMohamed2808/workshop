<?php

namespace App\Filament\Resources\RepairOrders\Tables;

use App\Filament\Resources\RepairOrders\Actions\DownloadRepairOrdersTemplateAction;
use App\Filament\Resources\RepairOrders\Actions\ExportRepairOrdersAction;
use App\Filament\Resources\RepairOrders\Actions\ImportRepairOrdersAction;
use App\Filament\Resources\RepairOrders\Actions\InvoiceAction;
use App\Filament\Resources\RepairOrders\Actions\UpdateStatusAction;
use App\Filament\Resources\RepairOrders\PaymentStatus;
use App\Filament\Resources\RepairOrders\RepairOrderStatus;
use App\Models\RepairOrder;
use App\Models\User;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RepairOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('order_number')
                    ->label(__('resources.repair_orders.table.order_number'))
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('customer.name')
                    ->label(__('resources.repair_orders.table.customer'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('deviceType.name')
                    ->label(__('resources.repair_orders.table.device'))
                    ->formatStateUsing(fn ($state, $record): string => trim(implode(' · ', array_filter([
                        $record->deviceType?->name,
                        $record->brand?->name,
                        $record->deviceModel?->name,
                    ])) ?: '—'))
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('resources.repair_orders.table.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => RepairOrderStatus::label($state))
                    ->color(fn (string $state): string => RepairOrderStatus::color($state)),
                TextColumn::make('payment_status')
                    ->label(__('resources.repair_orders.table.payment_status'))
                    ->badge()
                    ->getStateUsing(fn (RepairOrder $record): string => $record->payment_status)
                    ->formatStateUsing(fn (string $state): string => PaymentStatus::label($state))
                    ->color(fn (string $state): string => PaymentStatus::color($state)),
                TextColumn::make('invoice.remaining_total')
                    ->label(__('resources.repair_orders.table.remaining'))
                    ->money('EGP')
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('total_cost')
                    ->label(__('resources.repair_orders.table.total_cost'))
                    ->money('EGP')
                    ->sortable(),
                TextColumn::make('technician.name')
                    ->label(__('resources.repair_orders.table.technician'))
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label(__('resources.repair_orders.table.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('workflow_stage')
                    ->label(__('resources.repair_orders.filters.workflow_stage'))
                    ->options(fn (): array => self::workflowStageOptions())
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if (blank($value) || $value === 'all') {
                            return $query;
                        }

                        return match ($value) {
                            'needs_action' => $query->whereIn('status', [RepairOrderStatus::RECEIVED]),
                            'in_progress' => $query->whereIn('status', [RepairOrderStatus::IN_REPAIR]),
                            'ready' => $query->where('status', RepairOrderStatus::READY_FOR_DELIVERY),
                            'delivered' => $query->where('status', RepairOrderStatus::DELIVERED),
                            'closed' => $query->whereIn('status', [RepairOrderStatus::CANCELLED, RepairOrderStatus::BEYOND_REPAIR]),
                            default => $query,
                        };
                    })
                    ->native(false),
                SelectFilter::make('payment_status')
                    ->label(__('resources.repair_orders.filters.payment_status'))
                    ->options(PaymentStatus::options())
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if (filled($value)) {
                            $query->wherePaymentStatus($value);
                        }

                        return $query;
                    }),
                SelectFilter::make('technician_id')
                    ->label(__('resources.repair_orders.filters.technician'))
                    ->relationship('technician', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('device_type_id')
                    ->label(__('resources.repair_orders.filters.device_type'))
                    ->relationship('deviceType', 'name')
                    ->searchable()
                    ->preload(),
                TrashedFilter::make(),
            ], layout: FiltersLayout::Dropdown)
            ->filtersFormColumns(1)
            ->recordActions([
                ViewAction::make(),
                UpdateStatusAction::make(),
                InvoiceAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ExportRepairOrdersAction::make(),
                    DownloadRepairOrdersTemplateAction::make(),
                    ImportRepairOrdersAction::make(),
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('resources.repair_orders.table.empty_heading'))
            ->emptyStateDescription(__('resources.repair_orders.table.empty_description'));
    }

    /**
     * خيارات مرحلة العمل مع الأعداد — بديل التبويبات العلوية داخل الجدول.
     *
     * @return array<string, string>
     */
    protected static function workflowStageOptions(): array
    {
        $counts = self::workflowStageCounts();

        return [
            'all' => __('resources.repair_orders.tabs.all')." ({$counts['all']})",
            'needs_action' => __('resources.repair_orders.tabs.needs_action')." ({$counts['needs_action']})",
            'in_progress' => __('resources.repair_orders.tabs.in_progress')." ({$counts['in_progress']})",
            'ready' => __('resources.repair_orders.tabs.ready')." ({$counts['ready']})",
            'delivered' => __('resources.repair_orders.tabs.delivered')." ({$counts['delivered']})",
            'closed' => __('resources.repair_orders.tabs.closed')." ({$counts['closed']})",
        ];
    }

    /**
     * @return array<string, int>
     */
    protected static function workflowStageCounts(): array
    {
        return [
            'all' => self::scopedBaseQuery()->count(),
            'needs_action' => self::scopedBaseQuery()->whereIn('status', [RepairOrderStatus::RECEIVED])->count(),
            'in_progress' => self::scopedBaseQuery()->whereIn('status', [RepairOrderStatus::IN_REPAIR])->count(),
            'ready' => self::scopedBaseQuery()->where('status', RepairOrderStatus::READY_FOR_DELIVERY)->count(),
            'delivered' => self::scopedBaseQuery()->where('status', RepairOrderStatus::DELIVERED)->count(),
            'closed' => self::scopedBaseQuery()->whereIn('status', [RepairOrderStatus::CANCELLED, RepairOrderStatus::BEYOND_REPAIR])->count(),
        ];
    }

    /**
     * @return Builder<RepairOrder>
     */
    protected static function scopedBaseQuery(): Builder
    {
        $query = RepairOrder::query();
        $user = auth()->user();

        if ($user instanceof User && $user->isTechnician()) {
            $query->where('technician_id', $user->getKey());
        }

        return $query;
    }

    /**
     * @param  Builder<RepairOrder>  $query
     */
    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with(['customer', 'deviceType', 'brand', 'deviceModel', 'technician', 'invoice']);
    }
}
