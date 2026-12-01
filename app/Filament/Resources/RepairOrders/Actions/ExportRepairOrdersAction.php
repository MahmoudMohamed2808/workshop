<?php

namespace App\Filament\Resources\RepairOrders\Actions;

use App\Services\RepairOrderExcelService;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportRepairOrdersAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'exportRepairOrders';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('resources.repair_orders.excel.export'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('success')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): ?StreamedResponse {
                if ($records->isEmpty()) {
                    Notification::make()
                        ->warning()
                        ->title(__('resources.repair_orders.excel.empty'))
                        ->send();

                    return null;
                }

                $orders = $records->loadMissing(['customer', 'deviceType', 'brand', 'deviceModel', 'technician']);

                $fileName = 'repair-orders-'.now()->format('Y-m-d-His').'.xlsx';

                return response()->streamDownload(function () use ($orders): void {
                    $tmp = tempnam(sys_get_temp_dir(), 'ro-export');

                    RepairOrderExcelService::buildExportFile($orders, $tmp);

                    readfile($tmp);
                    @unlink($tmp);
                }, $fileName, [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ]);
            });
    }
}
