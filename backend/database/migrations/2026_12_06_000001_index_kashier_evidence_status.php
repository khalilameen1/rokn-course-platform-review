<?php

declare(strict_types=1);

use App\Services\KashierGatewayEvidenceService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $evidence = app(KashierGatewayEvidenceService::class);
        DB::table('orders')->where('payment_method', 'kashier')->whereNotNull('payment_gateway_response')
            ->select('id')->chunkById(250, static function ($orders) use ($evidence): void {
                DB::transaction(static function () use ($orders, $evidence): void {
                    $rows = DB::table('orders')->whereIntegerInRaw('id', $orders->pluck('id'))
                        ->where('payment_method', 'kashier')->whereNotNull('payment_gateway_response')
                        ->lockForUpdate()->get(['id', 'payment_gateway_response']);
                    foreach ($rows as $row) {
                        $raw = json_decode($row->payment_gateway_response, true, flags: JSON_THROW_ON_ERROR);
                        if (! is_array($raw)) {
                            continue;
                        }
                        $indexed = $evidence->withStatusForFiltering($raw);
                        if ($indexed !== $raw) {
                            DB::table('orders')->where('id', $row->id)->update([
                                'payment_gateway_response' => json_encode($indexed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                            ]);
                        }
                    }
                }, 3);
            });
    }

    public function down(): void
    {
        // Earlier releases ignore the derived field in gateway evidence.
    }
};
