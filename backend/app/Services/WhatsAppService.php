<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class WhatsAppService
{
    private string $apiUrl;

    private string $apiKey;

    private string $device;

    public function __construct()
    {
        $this->apiUrl = trim((string) config('whatsapp.whatspie.api_url'));
        $this->apiKey = trim((string) config('whatsapp.whatspie.api_key'));
        $this->device = trim((string) config('whatsapp.whatspie.device'));
    }

    /**
     * Send a message via WhatsApp using Whatspie API
     */
    public function sendTextMessage(string $phone, string $message): bool
    {
        return $this->sendMessage($phone, $message);
    }

    public static function generateCode(): string
    {
        $length = max(4, min(10, (int) config('whatsapp.verification.code_length', 6)));
        $upperBound = (10 ** $length) - 1;

        return str_pad((string) random_int(0, $upperBound), $length, '0', STR_PAD_LEFT);
    }

    protected function sendMessage(string $phone, string $message): bool
    {
        $formattedPhone = (string) preg_replace('/\D+/', '', $phone);

        $data = [
            'device' => $this->device,
            'receiver' => $formattedPhone,
            'type' => 'chat',
            'params' => [
                'text' => $message,
            ],
            'simulate_typing' => 1,
        ];

        if ($this->apiUrl === '' || $this->apiKey === '' || $this->device === '') {
            Log::warning('WhatsApp delivery skipped because the provider is not configured');

            return false;
        }

        try {
            $response = Http::acceptJson()->withToken($this->apiKey)
                ->withoutRedirecting()
                ->connectTimeout(max(1, (int) config('whatsapp.whatspie.connect_timeout_seconds', 5)))
                ->timeout(max(1, (int) config('whatsapp.whatspie.timeout_seconds', 15)))
                ->post($this->apiUrl, $data);

            if (! $response->successful()) {
                Log::warning('WhatsApp API rejected a message', ['status' => $response->status()]);

                return false;
            }

            Log::info('WhatsApp message sent');

            return true;
        } catch (Throwable $exception) {
            Log::error('WhatsApp API exception', ['exception' => $exception::class]);

            return false;
        }
    }
}
