<?php

namespace App\Filament\Resources\RepairOrders\Actions;

use App\Services\RepairOrderExcelService;
use Filament\Actions\BulkAction;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadRepairOrdersTemplateAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'downloadRepairOrdersTemplate';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('resources.repair_orders.excel.template'))
            ->icon('heroicon-o-document-arrow-down')
            ->color('gray')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): StreamedResponse {
                $fileName = 'repair-orders-template.xlsx';

                return response()->streamDownload(function (): void {
                    $tmp = tempnam(sys_get_temp_dir(), 'ro-template');

                    RepairOrderExcelService::buildTemplateFile($tmp);

                    readfile($tmp);
                    @unlink($tmp);
                }, $fileName, [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ]);
            });
    }
}
