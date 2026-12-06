<?php

declare(strict_types=1);

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Lunar\Models\Order as LunarOrder;

function verifyCourseOrder(Order $payment): void
{
    $native = LunarOrder::where('user_id', $payment->user_id)->sole();
    $storage = DB::selectOne("SELECT TABLE_TYPE AS kind FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='orders'");
    $line = $native->digitalLines()->sole();
    $settled = $payment->isFinanciallyEffective();
    $check = static function (bool $matches, string $description): void {
        if (! $matches) {
            throw new RuntimeException($description);
        }
    };
    $check($storage->kind === 'VIEW' && $native->id === $payment->id && $native->reference === $payment->order_ref, 'Kashier must point at the sole native order');
    $check($line->identifier === 'course-plan-'.$payment->access_plan_id && (int) $line->quantity === 1, 'Wrong course tier');
    $check($native->currency_code === 'EGP' && $native->sub_total->value === 30000 && $native->discount_total->value === 6000 && $native->total->value === 24000 && $line->total->value === $native->total->value, 'Order and line must preserve the quote in piastres');
    $check($native->isPlaced() === $settled && $native->captures()->count() === (int) $settled, 'Native capture count or placement differs from settlement');
    if ($settled) {
        $capture = $native->captures()->sole();
        $check($capture->reference === $payment->transaction_id && $capture->driver === 'kashier' && $capture->success && $capture->amount->value === $native->total->value, 'Receipt does not match verified payment');
    }
}
