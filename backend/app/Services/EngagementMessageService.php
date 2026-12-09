<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AdminNotification;
use App\Models\Setting;
use App\Support\RoknAppLink;
use App\Support\NotificationTemplateVariables;

final class EngagementMessageService
{
    public function __construct(
        private readonly WelcomeRewardOfferService $welcomeOffer,
        private readonly SocialAuthProviderRegistry $providers
    ) {}

    /** @return array<string, mixed>|null */
    public function publicMessage(string $systemKey, array $variables = []): ?array
    {
        $message = AdminNotification::query()
            ->available()
            ->where('system_key', $systemKey)
            ->first();

        if (! $message) {
            return null;
        }

        if ($systemKey === 'guest_registration_prompt' && ! array_key_exists('coins', $variables)) {
            $settings = Setting::query()->first();
            $recommended = $this->providers->recommended($this->providers->available(), $settings);
            [$variables['coins']] = $this->welcomeOffer->discoveryAmounts($recommended, $settings);
        }

        return $this->serialize($message, $variables);
    }

    /**
     * Resolve one immutable delivery snapshot. A configured but inactive
     * template suppresses that automated message; an unknown key keeps legacy
     * call sites working with their explicit fallback copy.
     *
     * @param  array<string,mixed>  $variables
     * @param  array<string,mixed>  $fallback
     * @return array<string,mixed>|null
     */
    public function notificationPayload(string $systemKey, array $variables, array $fallback): ?array
    {
        $configured = AdminNotification::query()->where('system_key', $systemKey)->first();
        if (! $configured) {
            return $fallback;
        }

        $available = AdminNotification::query()
            ->available()
            ->whereKey($configured->id)
            ->first();
        if (! $available) {
            return null;
        }

        $payload = $this->serialize($available, $variables);

        return [
            ...$fallback,
            'title_ar' => $payload['title_ar'] ?: ($fallback['title_ar'] ?? ''),
            'title_en' => $payload['title_en'] ?: ($fallback['title_en'] ?? ''),
            'message_ar' => $payload['description_ar'] ?: ($fallback['message_ar'] ?? ''),
            'message_en' => $payload['description_en'] ?: ($fallback['message_en'] ?? ''),
            'action_label_ar' => $payload['action_label_ar'] ?: ($fallback['action_label_ar'] ?? null),
            'action_label_en' => $payload['action_label_en'] ?: ($fallback['action_label_en'] ?? null),
            'image_url' => $payload['image_url'] ?: ($fallback['image_url'] ?? null),
            'template_link' => $payload['link'] ?: null,
        ];
    }

    /** @return array<string,mixed> */
    private function serialize(AdminNotification $message, array $variables): array
    {
        if (! array_key_exists('coins', $variables)
            && in_array($message->system_key, ['guest_registration_prompt', 'welcome_bonus_received'], true)) {
            $variables['coins'] = $this->welcomeOffer->amountForProvider();
        }
        if (array_key_exists('coins', $variables)) {
            $variables['coins'] = max(0, (int) $variables['coins']);
        }
        $copy = [];
        foreach (NotificationTemplateVariables::COPY_FIELDS as $field) {
            $copy[$field] = NotificationTemplateVariables::render(
                (string) $message->{$field}, $message->system_key, $variables, str_ends_with($field, '_ar')
            );
        }
        // Effective welcome policy also covers old stored templates without
        // rewriting authored copy, schedules, images or reward ledger entries.
        $presentation = array_replace($message->getAttributes(), AdminNotification::presentationOverrides($message->system_key));

        return [
            'id' => (string) $message->id,
            'key' => (string) $message->system_key,
            'surface' => (string) $presentation['surface'],
            ...$copy,
            'link' => $this->safeTemplateLink($presentation['link'] ?? null),
            'image_url' => $message->public_image_url,
            'coins' => (int) ($variables['coins'] ?? 0),
            'dismissible' => (bool) $presentation['is_dismissible'],
            'cooldown_hours' => (int) $presentation['cooldown_hours'],
            'version' => optional($message->updated_at)->toIso8601String(),
        ];
    }

    private function safeTemplateLink(mixed $value): ?string
    {
        $link = trim((string) $value);
        if ($link === '') {
            return null;
        }

        return RoknAppLink::normalize($link);
    }
}
