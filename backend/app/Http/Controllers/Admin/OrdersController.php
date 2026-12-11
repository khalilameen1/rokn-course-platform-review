<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\OrderResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderIndexRequest;
use App\Models\Order;
use App\Services\AdminPaymentOperationsReadService;
use App\Support\CsvCell;
use App\Support\CsvDownload;
use Illuminate\Http\RedirectResponse;
use League\Csv\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrdersController extends Controller
{
    /** Preserve old bookmarks; the native resource owns the only list UI. */
    public function index(OrderIndexRequest $request): RedirectResponse
    {
        return redirect()->to(OrderResource::listUrl($request->validated(), max(1, $request->integer('page', 1))));
    }

    /** Streamed CSV of the current filters (UTF-8 BOM so Excel reads Arabic). */
    public function export(OrderIndexRequest $request, AdminPaymentOperationsReadService $payments): StreamedResponse
    {
        $filters = $request->validated();
        $labels = $payments->channelLabels();

        $filename = 'orders-'.now()->format('Ymd-His').'.csv';

        return CsvDownload::bounded($filename, function (Writer $csv) use ($payments, $filters, $labels): bool {
            $csv->insertOne([
                'order_id', 'order_ref', 'created_at', 'student', 'email', 'phone', 'product',
                'payment_method', 'operation_state', 'status', 'financial_status',
                'amount', 'discount_amount', 'final_amount', 'gateway_currency',
                'total_coins', 'paid_coins', 'reward_coins', 'coupon_code',
                'coin_allocation_complete', 'gateway_settlement_status',
                'gateway_gross_amount', 'gateway_fee_amount', 'gateway_net_amount',
            ]);

            return $payments->eachForExport($filters, function (Order $order) use ($csv, $labels): void {
                $allocationComplete = (bool) $order->getAttribute('coin_allocation_complete');
                $csv->insertOne(CsvCell::row([
                    $order->id,
                    $order->order_ref,
                    $order->created_at?->toIso8601String(),
                    $order->user?->name,
                    $order->user?->email,
                    $order->user?->phone,
                    $order->course?->title ?? $order->package?->name_ar ?? $order->package?->name_en,
                    $labels[$order->payment_method] ?? $order->payment_method,
                    $order->payment_operation_label,
                    $order->status,
                    $order->financial_status,
                    $order->amount,
                    $order->discount_amount,
                    $order->final_amount,
                    $order->gateway_currency,
                    $allocationComplete ? $order->getAttribute('ledger_total_coins') : null,
                    $allocationComplete ? $order->getAttribute('ledger_paid_coins') : null,
                    $allocationComplete ? $order->getAttribute('ledger_reward_coins') : null,
                    $order->coupon_code,
                    $allocationComplete ? '1' : '0',
                    $order->gateway_settlement_status,
                    $order->gateway_gross_amount,
                    $order->gateway_fee_amount,
                    $order->gateway_net_amount,
                ]));
            });
        });
    }

    /** Keep saved detail links, not a second financial interface. */
    public function show(Order $order): RedirectResponse
    {
        return redirect()->to(OrderResource::getUrl('view', ['record' => $order->id]));
    }
}
