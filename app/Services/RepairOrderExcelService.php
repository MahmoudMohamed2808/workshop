<?php

namespace App\Services;

use App\Filament\Resources\RepairOrders\RepairOrderStatus;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\DeviceModel;
use App\Models\DeviceType;
use App\Models\RepairOrder;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\Common\Creator\ReaderFactory;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

class RepairOrderExcelService
{
    /**
     * @return array<string, string> key => header label
     */
    public static function headers(): array
    {
        return [
            'order_number' => __('resources.repair_orders.excel.col_order_number'),
            'customer_name' => __('resources.repair_orders.excel.col_customer_name'),
            'customer_phone' => __('resources.repair_orders.excel.col_customer_phone'),
            'device_type' => __('resources.repair_orders.excel.col_device_type'),
            'brand' => __('resources.repair_orders.excel.col_brand'),
            'device_model' => __('resources.repair_orders.excel.col_device_model'),
            'serial_number' => __('resources.repair_orders.excel.col_serial'),
            'device_condition' => __('resources.repair_orders.excel.col_condition'),
            'accessories' => __('resources.repair_orders.excel.col_accessories'),
            'customer_complaint' => __('resources.repair_orders.excel.col_complaint'),
            'technician' => __('resources.repair_orders.excel.col_technician'),
            'status' => __('resources.repair_orders.excel.col_status'),
            'estimated_completion_date' => __('resources.repair_orders.excel.col_estimated_date'),
            'additional_cost' => __('resources.repair_orders.excel.col_additional_cost'),
            'discount' => __('resources.repair_orders.excel.col_discount'),
            'total_cost' => __('resources.repair_orders.excel.col_total'),
            'technician_diagnosis' => __('resources.repair_orders.excel.col_diagnosis'),
            'created_at' => __('resources.repair_orders.excel.col_created_at'),
        ];
    }

    /**
     * @param  Collection<int, RepairOrder>  $orders
     */
    public static function buildExportFile(Collection $orders, string $path): void
    {
        $writer = new Writer(new Options);
        $writer->openToFile($path);

        $writer->addRow(Row::fromValues(array_values(self::headers())));

        foreach ($orders as $order) {
            $accessories = $order->accessories;

            if (is_string($accessories)) {
                $decoded = json_decode($accessories, true);
                $accessories = is_array($decoded) ? $decoded : [$accessories];
            }

            if (is_array($accessories)) {
                $accessories = implode(' | ', array_filter(array_map(
                    fn (mixed $item): string => is_array($item) ? (string) ($item['item'] ?? '') : (string) $item,
                    $accessories
                )));
            }

            $writer->addRow(Row::fromValues([
                (string) ($order->order_number ?? ''),
                (string) ($order->customer?->name ?? ''),
                (string) ($order->customer?->phone ?? ''),
                (string) ($order->deviceType?->name ?? ''),
                (string) ($order->brand?->name ?? ''),
                (string) ($order->deviceModel?->name ?? ''),
                (string) ($order->serial_number ?? ''),
                (string) ($order->device_condition ?? ''),
                (string) ($accessories ?? ''),
                (string) ($order->customer_complaint ?? ''),
                (string) ($order->technician?->name ?? ''),
                (string) ($order->status ?? ''),
                $order->estimated_completion_date?->format('Y-m-d') ?? '',
                (float) ($order->additional_cost ?? 0),
                (float) ($order->discount ?? 0),
                (float) ($order->total_cost ?? 0),
                (string) ($order->technician_diagnosis ?? ''),
                $order->created_at?->format('Y-m-d H:i') ?? '',
            ]));
        }

        $writer->close();
    }

    public static function buildTemplateFile(string $path): void
    {
        $writer = new Writer(new Options);
        $writer->openToFile($path);

        $writer->addRow(Row::fromValues(array_values(self::headers())));

        // صف مثال استرشادي (يُحذف قبل الرفع).
        $writer->addRow(Row::fromValues([
            '',
            'اسم عميل مثال',
            '01000000000',
            'ثلاجة',
            'توشيبا',
            'GR-xxx',
            'SN123',
            'خدش بسيط بالباب',
            'شاحن | ريموت',
            'الجهاز لا يبرد',
            'اسم الفني',
            'received',
            now()->addWeek()->format('Y-m-d'),
            0,
            0,
            0,
            '',
            '',
        ]));

        $writer->close();
    }

    /**
     * @return array{created: int, updated: int, failed: array<int, array{row: int, message: string}>}
     */
    public static function importFile(string $path): array
    {
        $reader = ReaderFactory::createFromFile($path);
        $reader->open($path);

        $created = 0;
        $updated = 0;
        $failed = [];
        $rowNumber = 0;
        $headerMap = null;

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rowNumber++;

                $values = array_map(
                    fn ($cell): mixed => $cell->getValue(),
                    $row->getCells()
                );

                $values = array_map([self::class, 'normalizeCellValue'], $values);

                if ($rowNumber === 1) {
                    $headerMap = self::mapHeaderRow($values);

                    continue;
                }

                if ($headerMap === null) {
                    continue;
                }

                if (self::isEmptyRow($values)) {
                    continue;
                }

                $data = [];

                foreach ($headerMap as $index => $key) {
                    if ($key === null) {
                        continue;
                    }

                    $data[$key] = trim((string) ($values[$index] ?? ''));
                }

                try {
                    $wasUpdate = self::importRow($data);

                    if ($wasUpdate) {
                        $updated++;
                    } else {
                        $created++;
                    }
                } catch (\Throwable $e) {
                    $failed[] = ['row' => $rowNumber, 'message' => $e->getMessage()];

                    continue;
                }
            }

            break; // الورقة الأولى فقط.
        }

        $reader->close();

        return ['created' => $created, 'updated' => $updated, 'failed' => $failed];
    }

    /**
     * @param  array<string, string>  $data
     */
    protected static function importRow(array $data): bool
    {
        $orderNumber = trim($data['order_number'] ?? '');
        $customerPhone = trim($data['customer_phone'] ?? '');
        $customerName = trim($data['customer_name'] ?? '');
        $deviceTypeName = trim($data['device_type'] ?? '');

        if ($customerPhone === '') {
            throw new \InvalidArgumentException(__('resources.repair_orders.excel.err_phone_required'));
        }

        if ($deviceTypeName === '') {
            throw new \InvalidArgumentException(__('resources.repair_orders.excel.err_device_type_required'));
        }

        $customer = Customer::query()->where('phone', $customerPhone)->first();

        if ($customer === null) {
            if ($customerName === '') {
                throw new \InvalidArgumentException(__('resources.repair_orders.excel.err_customer_name_required', ['phone' => $customerPhone]));
            }

            $customer = Customer::query()->create([
                'name' => $customerName,
                'phone' => $customerPhone,
            ]);
        } elseif ($customerName !== '' && $customer->name !== $customerName) {
            $customer->update(['name' => $customerName]);
        }

        $deviceType = DeviceType::query()->where('name', $deviceTypeName)->first();

        if ($deviceType === null) {
            $deviceType = DeviceType::query()->create([
                'name' => $deviceTypeName,
                'slug' => self::uniqueDeviceTypeSlug($deviceTypeName),
                'is_active' => true,
            ]);
        }

        $brand = null;
        $brandName = trim($data['brand'] ?? '');

        if ($brandName !== '') {
            $brand = Brand::query()->firstOrCreate(
                ['name' => $brandName, 'device_type_id' => $deviceType->getKey()],
                ['name' => $brandName, 'device_type_id' => $deviceType->getKey()]
            );
        }

        $deviceModel = null;
        $modelName = trim($data['device_model'] ?? '');

        if ($modelName !== '' && $brand !== null) {
            $deviceModel = DeviceModel::query()->firstOrCreate(
                ['name' => $modelName, 'brand_id' => $brand->getKey()],
                ['name' => $modelName, 'brand_id' => $brand->getKey()]
            );
        }

        $technician = null;
        $technicianName = trim($data['technician'] ?? '');

        if ($technicianName !== '') {
            $technician = User::query()->where('name', $technicianName)->first();
        }

        $status = self::normalizeStatus(trim($data['status'] ?? ''));

        $estimatedDate = self::parseDate($data['estimated_completion_date'] ?? null);

        $accessoriesRaw = trim($data['accessories'] ?? '');

        $accessories = $accessoriesRaw === ''
            ? null
            : array_values(array_filter(array_map(
                'trim',
                preg_split('/[|،,;\n]+/u', $accessoriesRaw) ?: []
            )));

        $payload = [
            'customer_id' => $customer->getKey(),
            'device_type_id' => $deviceType->getKey(),
            'brand_id' => $brand?->getKey(),
            'device_model_id' => $deviceModel?->getKey(),
            'serial_number' => trim($data['serial_number'] ?? '') ?: null,
            'device_condition' => trim($data['device_condition'] ?? '') ?: null,
            'accessories' => $accessories,
            'customer_complaint' => trim($data['customer_complaint'] ?? '') ?: null,
            'technician_diagnosis' => trim($data['technician_diagnosis'] ?? '') ?: null,
            'technician_id' => $technician?->getKey(),
            'status' => $status,
            'estimated_completion_date' => $estimatedDate,
            'additional_cost' => self::parseMoney($data['additional_cost'] ?? 0),
            'discount' => self::parseMoney($data['discount'] ?? 0),
        ];

        if ($orderNumber !== '') {
            /** @var RepairOrder|null $existing */
            $existing = RepairOrder::query()->where('order_number', $orderNumber)->first();

            if ($existing !== null) {
                $existing->update($payload);
                app(CostCalculatorService::class)->recalculateOrderTotal($existing->refresh());

                return true;
            }
        }

        /** @var RepairOrder $order */
        $order = RepairOrder::query()->create([
            ...$payload,
            'order_number' => $orderNumber !== '' ? $orderNumber : 'pending',
            'created_by' => Auth::id(),
            'labor_cost' => 0,
            'total_cost' => 0,
        ]);

        if ($order->order_number === 'pending' || blank($order->order_number) || $orderNumber === '') {
            $order->updateQuietly([
                'order_number' => sprintf('RO-%s-%06d', $order->created_at?->format('Y') ?? now()->format('Y'), $order->getKey()),
            ]);
        }

        app(CostCalculatorService::class)->recalculateOrderTotal($order->refresh());

        return false;
    }

    /**
     * @param  array<int, mixed>  $headerValues
     * @return array<int, string|null>
     */
    protected static function mapHeaderRow(array $headerValues): array
    {
        $aliases = self::headerAliases();

        $map = [];

        foreach ($headerValues as $index => $value) {
            $normalized = mb_strtolower(trim((string) $value));
            $normalized = (string) preg_replace('/\s+/u', ' ', $normalized);

            $map[$index] = $aliases[$normalized] ?? null;
        }

        // لو ملف بدون هيدر متطابق (كلها null) اعتبر الترتيب الافتراضي حسب headers().
        if (count(array_filter($map)) === 0) {
            return array_keys(array_fill_keys(array_keys(self::headers()), null));
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    protected static function headerAliases(): array
    {
        $keys = array_keys(self::headers());

        $aliases = [];

        foreach ($keys as $key) {
            $aliases[$key] = $key;
            $aliases[mb_strtolower((string) __(key: "resources.repair_orders.excel.col_{$key}", locale: 'ar'))] = $key;
        }

        // أسماء عربية شائعة + الحالات بالعربي.
        $aliases += [
            'رقم الأمر' => 'order_number',
            'اسم العميل' => 'customer_name',
            'هاتف العميل' => 'customer_phone',
            'التليفون' => 'customer_phone',
            'الموبايل' => 'customer_phone',
            'نوع الجهاز' => 'device_type',
            'الماركة' => 'brand',
            'الموديل' => 'device_model',
            'السيريال' => 'serial_number',
            'الرقم التسلسلي' => 'serial_number',
            'حالة الجهاز' => 'device_condition',
            'الملحقات' => 'accessories',
            'شكوى العميل' => 'customer_complaint',
            'الشكوى' => 'customer_complaint',
            'الفني' => 'technician',
            'الحالة' => 'status',
            'تاريخ الإنجاز المتوقع' => 'estimated_completion_date',
            'تكلفة إضافية' => 'additional_cost',
            'خصم' => 'discount',
            'الإجمالي' => 'total_cost',
            'التكلفة الإجمالية' => 'total_cost',
            'تشخيص الفني' => 'technician_diagnosis',
            'تاريخ الاستلام' => 'created_at',
        ];

        return $aliases;
    }

    protected static function normalizeStatus(string $status): string
    {
        if ($status === '') {
            return RepairOrderStatus::RECEIVED;
        }

        $map = [
            'received' => RepairOrderStatus::RECEIVED,
            'تم الاستلام' => RepairOrderStatus::RECEIVED,
            'استلام' => RepairOrderStatus::RECEIVED,
            'in_repair' => RepairOrderStatus::IN_REPAIR,
            'قيد الإصلاح' => RepairOrderStatus::IN_REPAIR,
            'ready_for_delivery' => RepairOrderStatus::READY_FOR_DELIVERY,
            'جاهز للتسليم' => RepairOrderStatus::READY_FOR_DELIVERY,
            'جاهز' => RepairOrderStatus::READY_FOR_DELIVERY,
            'delivered' => RepairOrderStatus::DELIVERED,
            'تم التسليم' => RepairOrderStatus::DELIVERED,
            'cancelled' => RepairOrderStatus::CANCELLED,
            'ملغي' => RepairOrderStatus::CANCELLED,
            'beyond_repair' => RepairOrderStatus::BEYOND_REPAIR,
            'غير قابل للإصلاح' => RepairOrderStatus::BEYOND_REPAIR,
        ];

        $normalized = $map[mb_strtolower($status)] ?? $map[$status] ?? null;

        if ($normalized === null || ! in_array($normalized, RepairOrderStatus::all(), true)) {
            throw new \InvalidArgumentException(__('resources.repair_orders.excel.err_invalid_status', ['status' => $status]));
        }

        return $normalized;
    }

    protected static function parseDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y'] as $format) {
            $parsed = \DateTime::createFromFormat($format, $value);

            if ($parsed !== false) {
                return $parsed->format('Y-m-d');
            }
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    protected static function parseMoney(mixed $value): float
    {
        if (is_numeric($value)) {
            return max(0, (float) $value);
        }

        $cleaned = (string) preg_replace('/[^\d.\-]/', '', (string) $value);

        return $cleaned === '' ? 0 : max(0, (float) $cleaned);
    }

    protected static function normalizeCellValue(mixed $value): mixed
    {
        if ($value instanceof CarbonInterface || $value instanceof DateTimeInterface) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return $value;
    }

    protected static function uniqueDeviceTypeSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'device-type';
        $slug = $base;
        $counter = 2;

        while (DeviceType::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected static function isEmptyRow(array $values): bool
    {
        foreach ($values as $value) {
            if ($value instanceof DateTimeInterface) {
                return false;
            }

            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }
}
