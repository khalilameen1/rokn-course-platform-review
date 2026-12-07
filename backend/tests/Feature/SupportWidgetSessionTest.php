<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

final class SupportWidgetSessionTest extends TestCase
{
    public function test_the_widget_signs_only_the_current_account_and_requires_login(): void
    {
        config(['services.chatwoot' => [
            'url' => 'http://localhost:3100', 'website_token' => 'test-website', 'identity_secret' => 'test-secret',
        ]]);
        $path = '/api/v1/support/widget-session';
        $this->getJson($path.'?identifier=rokn-user-9')->assertUnauthorized()->assertJsonMissingPath('data.website_token');

        $student = new User;
        $student->forceFill(['id' => 42]);
        $this->actingAs($student, 'api');
        $response = $this->getJson($path.'?identifier=rokn-user-9')
            ->assertOk()->assertJsonPath('data.user.identifier', 'rokn-user-42')
            ->assertJsonPath('data.user.identifier_hash', hash_hmac('sha256', 'rokn-user-42', 'test-secret'))
            ->assertDontSee('test-secret');
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}
