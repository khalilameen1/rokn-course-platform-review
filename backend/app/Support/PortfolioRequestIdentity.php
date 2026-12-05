<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\ValidationException;

use Illuminate\Http\Request;

final class PortfolioRequestIdentity
{
    public static function assertMatches(Request $request, string $field, string $message): void
    {
        if (! $request->hasHeader('Idempotency-Key') || ! $request->has($field)) {
            return;
        }
        $header = strtolower(trim((string) $request->header('Idempotency-Key')));
        $body = strtolower(trim((string) $request->input($field)));
        if ($header === '' || $body === '' || ! hash_equals($header, $body)) {
            throw ValidationException::withMessages([
                $field => [$message],
            ]);
        }
    }
}
