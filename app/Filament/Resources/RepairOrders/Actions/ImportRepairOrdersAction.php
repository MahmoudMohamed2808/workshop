<?php

namespace App\Filament\Resources\RepairOrders\Actions;

use App\Services\RepairOrderExcelService;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ImportRepairOrdersAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'importRepairOrders';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('resources.repair_orders.excel.import'))
            ->icon('heroicon-o-arrow-up-tray')
            ->color('primary')
            ->modalHeading(__('resources.repair_orders.excel.import_heading'))
            ->modalDescription(__('resources.repair_orders.excel.import_hint'))
            ->modalSubmitActionLabel(__('resources.repair_orders.excel.import_submit'))
            ->deselectRecordsAfterCompletion()
            ->form([
                FileUpload::make('file')
                    ->label(__('resources.repair_orders.excel.file'))
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-excel',
                        'text/csv',
                        '.xlsx',
                        '.xls',
                        '.csv',
                    ])
                    ->maxSize(10240)
                    ->required()
                    ->storeFiles(false)
                    ->disk('local')
                    ->visibility('private')
                    ->helperText(__('resources.repair_orders.excel.import_hint')),
            ])
            ->action(function (Collection $records, array $data): void {
                $uploaded = $data['file'] ?? null;

                if ($uploaded instanceof TemporaryUploadedFile) {
                    $extension = strtolower($uploaded->getClientOriginalExtension() ?: 'xlsx');

                    if (! in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
                        $extension = 'xlsx';
                    }

                    $tmp = tempnam(sys_get_temp_dir(), 'ro-import').'.'.$extension;
                    copy($uploaded->getRealPath(), $tmp);
                } else {
                    $relativePath = is_array($uploaded) ? (array_values($uploaded)[0] ?? null) : $uploaded;

                    if (! is_string($relativePath) || $relativePath === '') {
                        Notification::make()
                            ->danger()
                            ->title(__('resources.repair_orders.excel.import_failed'))
                            ->send();

                        return;
                    }

                    $absolute = Storage::disk('local')->path($relativePath);

                    if (! is_file($absolute)) {
                        $absolute = storage_path('app/private/'.$relativePath);
                    }

                    if (! is_file($absolute)) {
                        $absolute = storage_path('app/'.$relativePath);
                    }

                    $tmp = $absolute;
                }

                try {
                    $result = RepairOrderExcelService::importFile($tmp);
                } catch (\Throwable $e) {
                    report($e);

                    Notification::make()
                        ->danger()
                        ->title(__('resources.repair_orders.excel.import_failed'))
                        ->body($e->getMessage())
                        ->send();

                    return;
                } finally {
                    if (isset($tmp) && str_starts_with($tmp, sys_get_temp_dir()) && is_file($tmp)) {
                        @unlink($tmp);
                    }
                }

                $body = __('resources.repair_orders.excel.import_result', [
                    'created' => $result['created'],
                    'updated' => $result['updated'],
                    'failed' => count($result['failed']),
                ]);

                if ($result['failed'] !== []) {
                    $lines = collect($result['failed'])
                        ->take(5)
                        ->map(fn (array $f): string => __('resources.repair_orders.excel.import_row_failed', ['row' => $f['row'], 'message' => $f['message']]))
                        ->implode("\n");

                    $body .= "\n".$lines;
                }

                Notification::make()
                    ->title(__('resources.repair_orders.excel.import_done'))
                    ->body($body)
                    ->{$result['failed'] === [] ? 'success' : 'warning'}()
                    ->send();
            });
    }
}
