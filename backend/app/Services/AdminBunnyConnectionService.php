<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Resolves credentials only on an explicit connection test, never in browser state. */
final class AdminBunnyConnectionService
{
    public function __construct(private readonly BunnyConfiguration $configuration) {}

    public function test(#[\SensitiveParameter] array $data): array
    {
        $settings = Setting::query()->first();
        $apiKey = $data['api_key'] ?? null;
        $apiKey = $apiKey ?: config('bunny.stream_api_key') ?: $settings?->bunny_api_key_secret;
        $savedLibraryId = ltrim((string) (config('bunny.library_id') ?: $settings?->bunny_library_id), '0');
        $libraryId = ltrim((string) (($data['library_id'] ?? null) ?: $savedLibraryId), '0');
        if (! $apiKey || ! ctype_digit($libraryId)) {
            return ['success' => false, 'code' => 'credentials_missing', 'message' => 'بيانات Bunny غير مكتملة.'];
        }

        $connection = BunnyService::testConnection($apiKey, $libraryId);
        if (! $connection['success']) {
            return $connection;
        }

        $auditKey = trim((string) config('bunny.library_audit_key'));
        $warnings = match (true) {
            $libraryId !== $savedLibraryId => ['فحص حماية الفيديو يخص المكتبة المحفوظة في إعدادات رُكن'],
            $auditKey === '' => ['حماية الفيديو غير مؤكدة. مفتاح قراءة إعدادات المكتبة غير مضبوط'],
            default => $this->inspectDelivery($libraryId, $auditKey),
        };

        return [...$connection, 'delivery_settings_verified' => $warnings === [], 'delivery_warnings' => $warnings];
    }

    /** @return list<string> */
    private function inspectDelivery(string $libraryId, #[\SensitiveParameter] string $auditKey): array
    {
        $client = Http::baseUrl('https://api.bunny.net')
            ->connectTimeout(3)->timeout(6)->withoutRedirecting()->acceptJson()
            ->withHeaders(['AccessKey' => $auditKey]);
        try {
            $response = $client->get("/videolibrary/{$libraryId}");
        } catch (ConnectionException) {
            return ['تعذّر قراءة إعدادات حماية مكتبة Bunny'];
        }
        $library = $response->json();
        if (! $response->successful() || ! is_array($library) || (string) ($library['Id'] ?? '') !== $libraryId) {
            return ['تعذّر قراءة إعدادات حماية مكتبة Bunny'];
        }

        $warnings = [];
        foreach ([
            'ExposeOriginals' => 'إتاحة ملفات الفيديو الأصلية',
            'AllowEarlyPlay' => 'تشغيل الملفات الأصلية قبل اكتمال الترميز',
            'EnableMP4Fallback' => 'إتاحة نسخ MP4 من الدروس',
        ] as $field => $label) {
            $value = $library[$field] ?? null;
            if ($value !== false) {
                $warnings[] = $value === true ? $label.' مفعّلة' : 'تعذّر التحقق من إعداد '.$label;
            }
        }
        $playerTokenEnabled = $library['PlayerTokenAuthenticationEnabled'] ?? null;
        if ($playerTokenEnabled !== true) {
            $warnings[] = $playerTokenEnabled === false
                ? 'حماية مشغّل Bunny بالتوقيع متوقفة'
                : 'تعذّر التحقق من حماية مشغّل Bunny بالتوقيع';
        }

        $zoneId = (string) ($library['PullZoneId'] ?? '');
        if (! ctype_digit($zoneId) || $zoneId === '0') {
            return [...$warnings, 'تعذّر تحديد منطقة CDN المرتبطة بالمكتبة'];
        }
        try {
            $response = $client->get("/pullzone/{$zoneId}");
        } catch (ConnectionException) {
            return [...$warnings, 'تعذّر قراءة إعدادات منطقة CDN'];
        }
        $zone = $response->json();
        if (! $response->successful() || ! is_array($zone) || (string) ($zone['Id'] ?? '') !== $zoneId) {
            return [...$warnings, 'تعذّر قراءة إعدادات منطقة CDN'];
        }

        $hostname = $this->configuration->getCdnHostname();
        if ($hostname === null || ! in_array($hostname, array_column((array) ($zone['Hostnames'] ?? []), 'Value'), true)) {
            $warnings[] = 'نطاق تشغيل الفيديو في رُكن غير مطابق لمنطقة CDN المرتبطة بالمكتبة';
        }
        $key = (string) $this->configuration->getSecurityKey();
        $zoneKey = $zone['ZoneSecurityKey'] ?? null;
        $zoneTokenEnabled = $zone['ZoneSecurityEnabled'] ?? null;
        if ($zoneTokenEnabled !== true) {
            $warnings[] = $zoneTokenEnabled === false
                ? 'حماية روابط CDN بالتوقيع متوقفة'
                : 'تعذّر التحقق من حماية روابط CDN بالتوقيع';
        } elseif ($key === '' || ! is_string($zoneKey) || ! hash_equals($zoneKey, $key)) {
            $warnings[] = 'تعذّر تأكيد تطابق مفتاح توقيع الفيديو مع إعدادات CDN';
        }

        return $warnings;
    }
}
