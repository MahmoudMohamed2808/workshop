<?php

use App\Filament\Widgets\LowStockPartsWidget;
use App\Filament\Widgets\TodayOverviewWidget;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\RepairOrder;
use App\Models\SparePart;
use Livewire\Livewire;

test('overview widget shows counts and money figures', function () {
    RepairOrder::factory()->create(['status' => 'in_repair']);
    RepairOrder::factory()->create(['status' => 'delivered', 'delivered_at' => now()]);

    $invoice = Invoice::factory()->create(['total' => 1000, 'issued_at' => now()]);
    Payment::factory()->create(['invoice_id' => $invoice->id, 'amount' => 400, 'paid_at' => now()]);

    Livewire::test(TodayOverviewWidget::class)
        ->assertOk()
        ->assertSee(__('dashboard.overview.in_repair'))
        ->assertSee(__('dashboard.overview.delivered_today'))
        ->assertSee(number_format(1000, 2))
        ->assertSee(number_format(400, 2));
});

test('low stock widget lists only low parts', function () {
    $low = SparePart::factory()->create(['quantity' => 2, 'minimum_stock' => 5]);
    $healthy = SparePart::factory()->create(['quantity' => 20, 'minimum_stock' => 5]);

    Livewire::test(LowStockPartsWidget::class)
        ->assertOk()
        ->assertSee($low->code)
        ->assertDontSee($healthy->code);
});
