<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class StoreNotificationIngress
{
    public const MAX_BYTES = 131072;

    /** Laravel eagerly decodes JSON when it converts the Symfony request. */
    public static function rejectOversized(Request $request): ?JsonResponse
    {
        $path = rtrim(rawurldecode($request->getPathInfo()), '/');
        if (! $request->isMethod('POST') || ! in_array($path, [
            '/api/store-notifications/google', '/api/store-notifications/apple',
        ], true)) {
            return null;
        }

        if ((int) $request->headers->get('Content-Length') <= self::MAX_BYTES) {
            $stream = $request->getContent(true);
            $prefix = stream_get_contents($stream, self::MAX_BYTES + 1);
            if ($prefix === false) {
                return new JsonResponse(['error' => 'notification_payload_unreadable'], 400);
            }
            if (strlen($prefix) <= self::MAX_BYTES && feof($stream)) {
                return null;
            }
        }

        return new JsonResponse(['error' => 'notification_payload_too_large'], 413);
    }
}
