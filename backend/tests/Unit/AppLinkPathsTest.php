<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\AppLinkIdentity;
use DOMDocument;
use DOMXPath;
use Tests\TestCase;

final class AppLinkPathsTest extends TestCase
{
    public function test_android_and_apple_claim_the_same_public_links(): void
    {
        $manifest = dirname(base_path()).'/mobile/android/app/src/main/AndroidManifest.xml';
        $document = new DOMDocument;
        self::assertTrue($document->load($manifest));
        $xml = new DOMXPath($document);
        $xml->registerNamespace('android', 'http://schemas.android.com/apk/res/android');
        $paths = [];
        foreach ($xml->query('//intent-filter[data/@android:host="rokn.app"]/data') as $data) {
            $exact = $data->getAttributeNS('http://schemas.android.com/apk/res/android', 'path');
            $prefix = $data->getAttributeNS('http://schemas.android.com/apk/res/android', 'pathPrefix');
            if ($exact !== '' || $prefix !== '') {
                $paths[] = $exact !== '' ? $exact : $prefix.'*';
            }
        }
        self::assertNotEmpty($paths);
        self::assertEqualsCanonicalizing(AppLinkIdentity::PUBLIC_PATHS, $paths);
    }
}
