<?php

declare(strict_types=1);

namespace App\Support;

use Ramsey\Uuid\Uuid;

final class DeterministicUuid
{
    /** Store bindings and submission retries must retain their original SHA-256 identities. */
    public static function fromSha256(string $hexDigest): string
    {
        $hex = substr($hexDigest, 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 3) | 8);

        return Uuid::fromBytes(pack('H*', $hex))->toString();
    }
}
