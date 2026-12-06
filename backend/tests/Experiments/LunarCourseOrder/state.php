<?php

require __DIR__.'/bootstrap.php';
use App\Models\Bill;
use App\Models\CourseEnrollment;
use App\Models\Order;
use App\Models\WalletTransaction;
use App\Services\CourseEntitlementService;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;

$o = Order::findOrFail((int) $argv[1]);
require_once __DIR__.'/verify.php';
verifyCourseOrder($o);
$e = CourseEnrollment::where('user_id', $o->user_id)->where('course_id', $o->course_id)->first();
echo json_encode(['balance' => app(WalletService::class)->balances($o->user)['reward'], 'course_open' => app(CourseEntitlementService::class)->hasLearningAccess($o->user_id, $o->course_id),
    'order_count' => Order::where('user_id', $o->user_id)->count(), 'funding_orders' => Order::where('user_id', $o->user_id)->whereNotNull('package_id')->count(),
    'debits' => WalletTransaction::where('user_id', $o->user_id)->where('direction', 'debit')->count(),
    'debit_coins' => (int) WalletTransaction::where('user_id', $o->user_id)->where('direction', 'debit')->sum('reward_amount'),
    'invoices' => Bill::where('order_id', $o->id)->count(), 'invoice_amount' => Bill::where('order_id', $o->id)->value('total_amount'),
    'invoice_base' => Bill::where('order_id', $o->id)->value('amount'),
    'grant_writes' => DB::table('trial_enrollment_writes')->where('student', $o->user_id)->count(),
    'plan_linked' => $e && $e->access_plan_order_id == $o->id && $e->access_plan_id == $o->access_plan_id,
    'receipts' => $o->transaction_id ? 1 : 0, 'status' => $o->status], JSON_THROW_ON_ERROR);
