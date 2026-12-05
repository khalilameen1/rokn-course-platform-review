<?php

declare(strict_types=1);

namespace App\Support;

enum StoreProductId: string
{
    case Google = 'google';
    case Apple = 'apple';

    public const MAX_LENGTH = 191;

    public function field(): string
    {
        return $this->value.'_product_id';
    }

    public function enabledField(): string
    {
        return $this->value.'_enabled';
    }

    public function pattern(): string
    {
        return match ($this) {
            self::Google => '/^[a-z0-9._]+$/',
            self::Apple => '/^[A-Za-z0-9._-]+$/',
        };
    }
}
