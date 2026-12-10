<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\RewardGrantDeferred;
use App\Models\InternalSignal;
use App\Services\ChatwootReports;
use App\Services\InternalSignalHandler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ProcessInternalSignal implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = InternalSignal::WORKER_TIMEOUT_SECONDS;

    public bool $failOnTimeout = true;

    public function __construct(public int $signalId, public ?string $signalType = null)
    {
        $this->onQueue(self::queueForType($signalType));
        if ($signalType === ChatwootReports::DELETE_THREAD_SIGNAL && config('queue.default') === 'sync') {
            $this->onConnection('database');
        }
    }

    public static function queueForType(?string $type): string
    {
        return match (trim((string) $type)) {
            InternalSignal::ADMIN_MFA_RESET,
            InternalSignal::ADMIN_PASSWORD_RESET,
            'financial_anomaly.opened',
            'financial_anomaly.alert_admin',
            'ai_usage.settled',
            'ai_usage.threshold',
            'ai_usage.threshold_admin' => (string) config('queue.channels.operations', 'operations'),
            ChatwootReports::DELETE_THREAD_SIGNAL,
            'course.attachments.grant',
            'course.watch_history.canonicalize' => (string) config('queue.channels.operations', 'operations'),
            default => (string) config('queue.connections.redis.queue', 'default'),
        };
    }

    public function handle(InternalSignalHandler $handler): void
    {
        $leaseId = (string) Str::uuid();
        $signal = $this->claim($leaseId);
        if (! $signal) {
            return;
        }

        try {
            $handler->handle($signal);
            InternalSignal::query()
                ->whereKey($signal->id)
                ->where('status', InternalSignal::STATUS_PROCESSING)
                ->where('lease_id', $leaseId)
                ->update([
                    'status' => InternalSignal::STATUS_HANDLED,
                    'handled_at' => now(),
                    'available_at' => null,
                    'locked_at' => null,
                    'lease_id' => null,
                    'last_error_fingerprint' => null,
                    'updated_at' => now(),
                ]);
        } catch (RewardGrantDeferred $exception) {
            InternalSignal::query()
                ->whereKey($signal->id)
                ->where('status', InternalSignal::STATUS_PROCESSING)
                ->where('lease_id', $leaseId)
                ->update([
                    'status' => InternalSignal::STATUS_PENDING,
                    'available_at' => $exception->retryAt,
                    // A scheduled business deferral is not a processing failure.
                    'attempts' => (int) $signal->attempts - 1,
                    'dispatched_at' => null,
                    'locked_at' => null,
                    'lease_id' => null,
                    'last_error_fingerprint' => null,
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $exception) {
            $exhausted = $signal->attempts >= InternalSignal::MAX_ATTEMPTS;
            $delay = min(3600, 15 * (2 ** min(8, max(0, (int) $signal->attempts - 1))));
            InternalSignal::query()
                ->whereKey($signal->id)
                ->where('status', InternalSignal::STATUS_PROCESSING)
                ->where('lease_id', $leaseId)
                ->update([
                    'status' => $exhausted ? InternalSignal::STATUS_FAILED : InternalSignal::STATUS_PENDING,
                    'available_at' => $exhausted ? null : now()->addSeconds($delay),
                    'dispatched_at' => null,
                    'locked_at' => null,
                    'lease_id' => null,
                    'last_error_fingerprint' => hash(
                        'sha256',
                        $exception::class.'|'.$exception->getMessage()
                    ),
                    'updated_at' => now(),
                ]);
            Log::log($exhausted ? 'error' : 'warning', 'Durable internal signal processing failed.', [
                'signal_id' => $signal->id,
                'signal_type' => $signal->type,
                'attempt' => $signal->attempts,
                'exception' => $exception::class,
            ]);
        }
    }

    private function claim(string $leaseId): ?InternalSignal
    {
        return DB::transaction(function () use ($leaseId): ?InternalSignal {
            $signal = InternalSignal::query()->lockForUpdate()->find($this->signalId);
            if (! $signal || ! in_array($signal->status, [InternalSignal::STATUS_PENDING, InternalSignal::STATUS_PROCESSING], true)) {
                return null;
            }
            if ($signal->available_at?->isFuture()) {
                return null;
            }
            $staleBefore = InternalSignal::leaseCutoff();
            if (
                $signal->status === InternalSignal::STATUS_PROCESSING
                && $signal->locked_at
                && $signal->locked_at->gt($staleBefore)
            ) {
                return null;
            }

            if ($signal->attempts >= InternalSignal::MAX_ATTEMPTS) {
                $signal->forceFill([
                    'status' => InternalSignal::STATUS_FAILED,
                    'locked_at' => null, 'lease_id' => null, 'available_at' => null,
                ])->save();

                return null;
            }

            $signal->forceFill([
                'status' => InternalSignal::STATUS_PROCESSING,
                'attempts' => (int) $signal->attempts + 1,
                'locked_at' => now(),
                'lease_id' => $leaseId,
                'available_at' => null,
            ])->save();

            return $signal->fresh();
        }, 3);
    }
}
