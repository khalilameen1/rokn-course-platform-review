<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\AppLinkIdentity;
use DOMDocument;
use DOMXPath;
use Tests\TestCase;

final class AppLinkPathsTest extends TestCase
{
    public function test_checked_in_android_manifest_projects_the_public_link_contract_for_each_host(): void
    {
        $manifest = dirname(base_path()).'/mobile/android/app/src/main/AndroidManifest.xml';
        $document = new DOMDocument;
        self::assertTrue($document->load($manifest));
        $xml = new DOMXPath($document);
        $namespace = 'http://schemas.android.com/apk/res/android';
        $xml->registerNamespace('android', $namespace);
        $routes = config('learner_contracts.public_app_links');
        foreach (AppLinkIdentity::hosts() as $host) {
            $filters = $xml->query('//intent-filter[@android:autoVerify="true"][data/@android:host="'.$host.'"]');
            self::assertCount(1, $filters);
            $attributes = [];
            foreach ($xml->query('data', $filters->item(0)) as $data) {
                foreach ($data->attributes as $attribute) {
                    $attributes[$attribute->localName][] = $attribute->value;
                }
            }
            self::assertSame([
                'scheme' => ['https'],
                'host' => [$host],
                'path' => $routes['exact_paths'],
                'pathPattern' => [$routes['support_path_prefix'].str_repeat('.', $routes['support_case_id_length'])],
                'pathPrefix' => [$routes['course_path_prefix']],
            ], $attributes);
        }
    }
}
