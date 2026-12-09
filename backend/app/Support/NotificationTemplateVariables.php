<?php

declare(strict_types=1);

namespace App\Support;

final class NotificationTemplateVariables
{
    public const COPY_FIELDS = [
        'title_ar', 'title_en', 'description_ar', 'description_en',
        'action_label_ar', 'action_label_en', 'secondary_action_label_ar', 'secondary_action_label_en',
    ];

    /** Supported context for each template; delivery must also supply the value. @return list<string> */
    public static function namesFor(?string $systemKey): array
    {
        return match ($systemKey) {
            'guest_registration_prompt', 'welcome_bonus_received', 'package_purchased', 'whatsapp_connected' => ['coins'],
            'coin_offer', 'coins_claimed' => ['coins', 'task'],
            'learning_nudge', 'course_enrolled', 'institutional_grant', 'course_completed', 'certificate_ready',
            'course_update', 'new_course', 'course_promotion', 'continue_course' => ['course'],
            'new_course_lesson' => ['course', 'lesson'],
            'project_update' => ['course', 'project'],
            'support_case_update' => ['case'],
            default => [],
        };
    }

    /** @param list<string> $available @return list<string> */
    public static function missing(string $text, array $available): array
    {
        preg_match_all('/\{([^{}\r\n]+)\}/', $text, $matches);

        return array_values(array_diff(array_unique($matches[1]), $available));
    }

    /** @param array<string, mixed> $variables */
    public static function render(string $text, ?string $systemKey, array $variables, bool $arabic): string
    {
        $replacements = [];
        foreach (self::namesFor($systemKey) as $name) {
            if (! array_key_exists($name, $variables) || ! is_scalar($variables[$name])) {
                continue;
            }
            $value = (string) $variables[$name];
            if ($arabic && is_numeric($variables[$name])) {
                $value = strtr($value, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤',
                    '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']);
            }
            $replacements[$name] = $value;
        }
        // A saved template can outlive its context. Use the event's fallback
        // copy rather than sending an unresolved token or inventing a value.
        if (self::missing($text, array_keys($replacements)) !== []) {
            return '';
        }
        $tokens = [];
        foreach ($replacements as $name => $value) {
            $tokens['{'.$name.'}'] = $value;
        }

        return trim(strtr($text, $tokens));
    }
}
