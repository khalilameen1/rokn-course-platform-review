<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\About;
use App\Support\DatabaseCapabilities;
use App\Support\ManagedContentPage;

use Illuminate\Support\Str;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class ManagedPublicContentService
{
    // Seed prompts are not published policy text. Keep genuine dashboard edits.
    private const SEED_PLACEHOLDERS = [
        'about_ar' => 'ركن منصة تعليمية تعتمد على خطوات قصيرة وتطبيق عملي.',
        'about_en' => 'Rokn is a learning platform built around short, practical steps.',
        'privacy_ar' => 'راجع سياسة الخصوصية المنشورة داخل التطبيق.',
        'privacy_en' => 'See the privacy policy published in the application.',
        'policy_ar' => 'راجع شروط الاستخدام المنشورة داخل التطبيق.',
        'policy_en' => 'See the terms of use published in the application.',
    ];

    public function body(string $page, string $locale): ?string
    {
        $field = ManagedContentPage::tryFrom($page)?->field($locale);
        if ($field === null || ! DatabaseCapabilities::hasTable('abouts')) {
            return null;
        }

        return self::publishedBody($field, About::query()->value($field));
    }

    public function html(?string $body): ?string
    {
        if ($body === null) {
            return null;
        }

        $config = (new HtmlSanitizerConfig)->allowLinkSchemes(['http', 'https'])->allowElement('a', ['href']);
        foreach (['p', 'br', 'ul', 'ol', 'li', 'strong', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as $tag) {
            $config = $config->allowElement($tag);
        }

        return (new HtmlSanitizer($config))->sanitize(Str::markdown($body, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]));
    }

    public static function publishedBody(string $field, ?string $text): ?string
    {
        $value = trim($text ?? '');

        return $value !== '' && $value !== (self::SEED_PLACEHOLDERS[$field] ?? null)
            ? $value
            : null;
    }
}
