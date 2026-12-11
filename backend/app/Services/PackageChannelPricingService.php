<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Package;
use App\Models\Setting;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class PackageChannelPricingService
{
    public const DEFAULT_DIRECT_DISCOUNT = 10;
    public const MAX_DIRECT_DISCOUNT = 50;

    public function directDiscountPercent(): float
    {
        $load = static function (): float {
            return min(self::MAX_DIRECT_DISCOUNT, max(0, (float) (
                Setting::query()->value('direct_checkout_discount_percent') ?? self::DEFAULT_DIRECT_DISCOUNT
            )));
        };

        try {
            return (float) Cache::remember('packages:direct-discount:v2', 60, $load);
        } catch (Throwable) {
            return $load();
        }
    }

    public function directPrice(Package $package, ?float $discountPercent = null): float
    {
        $price = Money::ofEgp($package->price)->max(0);
        $discount = min(self::MAX_DIRECT_DISCOUNT, max(0, $discountPercent ?? $this->directDiscountPercent()));

        return $price->mul(Money::ofEgp(100)->sub($discount))->div(100)->max('0.01')->toFloat();
    }

    /** @return array<string, mixed> */
    public function packagePayload(Package $package, ?float $discountPercent = null): array
    {
        $discountPercent ??= $this->directDiscountPercent();
        $channels = $package->availableChannels();

        return [
            'id' => $package->id,
            'name' => $package->name_ar,
            'name_ar' => $package->name_ar,
            'name_en' => $package->name_en,
            'price' => Money::ofEgp($package->price)->toFloat(),
            'direct_price' => $channels['direct']
                ? $this->directPrice($package, $discountPercent)
                : null,
            'direct_discount_percent' => $discountPercent,
            'coins' => (int) $package->coins,
            'store_products' => [
                'google' => $channels['google']
                    ? $package->google_product_id
                    : null,
                'apple' => $channels['apple']
                    ? $package->apple_product_id
                    : null,
            ],
            'channels' => $channels,
        ];
    }
}
