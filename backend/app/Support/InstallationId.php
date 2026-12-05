<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class InstallationId
{
    public const HEADER = 'X-Rokn-Installation';

    public static function fromRequest(Request $request, bool $canonicalOnly = false): ?string
    {
        $id = strtolower(trim((string) $request->header(self::HEADER)));
        if ($canonicalOnly && ! Str::isUuid($id)) {
            return null;
        }

        return Str::isUuid($id, 4) ? $id : null;
    }
}
