<?php

declare(strict_types=1);

namespace App\Support;

enum ManagedContentPage: string
{
    case About = 'about';
    case Privacy = 'privacy';
    case Terms = 'terms';

    public function tab(): string
    {
        return $this === self::Terms ? 'policy' : $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::About => 'عن ركن',
            self::Privacy => 'سياسة الخصوصية',
            self::Terms => 'شروط الاستخدام',
        };
    }

    public function field(string $locale): string
    {
        return $this->tab().'_'.($locale === 'en' ? 'en' : 'ar');
    }

    /** @return list<string> */
    public static function fields(): array
    {
        $fields = [];
        foreach (self::cases() as $page) {
            $fields[] = $page->field('ar');
            $fields[] = $page->field('en');
        }

        return $fields;
    }
}
