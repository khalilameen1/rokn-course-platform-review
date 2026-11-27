<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class BunnyVideoAllocationIntent extends Model
{
    public const LEGACY_PORTFOLIO_CLEANUP = 'legacy_portfolio_cleanup';

    protected $fillable = ['marker', 'video_guid', 'status', 'context'];

    public function providerMarker(): string
    {
        $prefix = $this->context === self::LEGACY_PORTFOLIO_CLEANUP
            ? 'rokn-portfolio'
            : 'rokn-upload';

        return '['.$prefix.':'.strtolower((string) $this->marker).']';
    }
}
