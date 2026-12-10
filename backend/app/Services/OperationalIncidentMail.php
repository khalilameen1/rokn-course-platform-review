<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\StaffAccess;
use App\Jobs\ProcessInternalSignal;
use App\Models\InternalSignal;
use App\Models\OperationalIncident;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Exception\TransportException;

final readonly class OperationalIncidentMail
{
    public function __construct(private InternalSignalService $signals, private StaffAccess $staffAccess) {}

    /** @param list<OperationalIncident> $alerts */
    public function record(array $alerts, CarbonInterface $reportedAt): void
    {
        if ($alerts === []) {
            return;
        }

        $reportTime = $reportedAt->toISOString();
        $codes = array_map(static fn (OperationalIncident $incident): string => $incident->code, $alerts);
        sort($codes);
        $reportKey = $reportTime.':'.implode('|', $codes);
        $body = "ركن رصد عطلًا تشغيليًا\nوقت الرصد: {$reportTime}\n\n";
        foreach ($alerts as $incident) {
            $body .= sprintf(
                "[%s] %s\nالمتأثرون أو العناصر: %d\nالرمز: %s\n\n",
                $incident->severity === 'critical' ? 'حرج' : 'تنبيه',
                $incident->summary,
                $incident->affected_count,
                $incident->code
            );
        }
        $body .= 'افتح مركز تشغيل المنتج للتفاصيل الآمنة والحالة الحالية';

        foreach ($this->recipients()->orderBy('id')->get(['id', 'email'])->unique('email') as $recipient) {
            $this->signals->record(
                InternalSignal::OPERATIONAL_ALERT_EMAIL,
                $reportKey.':admin:'.$recipient->id,
                ['admin_id' => (int) $recipient->id, 'body' => $body],
            );
        }
    }

    public function sendDue(): void
    {
        if (! Schema::hasTable('internal_signals')) {
            return;
        }

        $due = InternalSignal::query()
            ->where('type', InternalSignal::OPERATIONAL_ALERT_EMAIL)
            ->where('status', InternalSignal::STATUS_PENDING)
            ->where('available_at', '<=', now())
            ->orderBy('available_at')
            ->orderBy('id')
            ->limit(10)
            ->pluck('id');

        foreach ($due as $id) {
            ProcessInternalSignal::dispatchSync((int) $id, InternalSignal::OPERATIONAL_ALERT_EMAIL);
        }
    }

    public function send(InternalSignal $signal): void
    {
        $recipient = $this->recipients()->find((int) $signal->payload['admin_id']);
        if (! $recipient) {
            return;
        }

        $sent = Mail::raw((string) $signal->payload['body'], static function ($message) use ($signal, $recipient): void {
            $message->to($recipient->email)->subject('تنبيه تشغيل ركن');
            $message->getSymfonyMessage()
                ->getHeaders()
                ->addIdHeader('Message-ID', $signal->signal_key.'@rokn.app');
        });
        if ($sent === null) {
            throw new TransportException('The operational alert was not accepted by the mailer.');
        }
    }

    /** @return Builder<User> */
    private function recipients(): Builder
    {
        return $this->staffAccess->usersWithPermission('operations.read')
            ->whereNotNull('email')->where('email', '<>', '');
    }
}
