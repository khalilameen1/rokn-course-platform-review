<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\EraseChatwootContact;
use App\Models\User;
use App\Services\ChatwootSupport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SupportWidgetSessionTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/support/widget-session';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.chatwoot' => [
            'url' => 'https://support.example.test', 'website_token' => 'website', 'identity_secret' => 'identity-secret',
            'account_id' => 1, 'api_token' => 'staff-token',
        ]]);
        Http::preventStrayRequests();
    }

    public function test_a_student_only_opens_their_own_verified_widget_and_repeat_open_reuses_it(): void
    {
        $this->postJson(self::PATH)->assertUnauthorized();
        $first = User::query()->forceCreate(['role' => 'client']);
        $second = User::query()->forceCreate(['role' => 'client']);
        Http::fake(function (Request $request) use ($first, $second) {
            if ($request->method() === 'GET') {
                return Http::response(['payload' => [['website_token' => 'website', 'hmac_mandatory' => true]]]);
            }
            if ($request->method() === 'POST') {
                return Http::response(['website_channel_config' => ['auth_token' => 'bootstrap']]);
            }
            $id = $request['identifier'] === 'rokn-user-'.$first->id ? $first->id : $second->id;
            self::assertSame(hash_hmac('sha256', 'rokn-user-'.$id, 'identity-secret'), $request['identifier_hash']);
            self::assertTrue($request->hasHeader('X-Auth-Token', 'bootstrap'));

            return Http::response(['id' => $id + 100, 'widget_auth_token' => 'widget-'.$id]);
        });

        foreach ([$first, $first, $second] as $user) {
            $this->actingAs($user, 'api');
            $response = $this->postJson(self::PATH, ['identifier' => 'rokn-user-999'])
                ->assertOk()->assertDontSee('identity-secret')->assertDontSee('staff-token');
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $url = $response->json('data.open_url');
            self::assertStringNotContainsString('cw_conversation', $url);
            $this->get($url)->assertOk()->assertSee('widget-'.$user->id)->assertSee('/packs/js/sdk.js')->assertHeader('Referrer-Policy', 'no-referrer');
            $this->get($url)->assertOk()->assertSee('widget-'.$user->id);
            $this->app['session']->flush();
            $this->get($url)->assertGone();
        }
        Http::assertSentCount(6);
        $this->assertDatabaseCount('chatwoot_contacts', 2);
    }

    public function test_deletion_can_finish_during_identity_binding_without_leaving_a_live_session(): void
    {
        $learner = User::query()->forceCreate(['role' => 'client']);
        $support = app(ChatwootSupport::class);
        $level = DB::transactionLevel();
        Http::fake(function (Request $request) use ($learner, $support, $level) {
            self::assertSame($level, DB::transactionLevel());
            if (str_ends_with($request->url(), '/inboxes')) {
                return Http::response(['payload' => [['website_token' => 'website', 'hmac_mandatory' => true]]]);
            }
            if (str_contains($request->url(), '/widget/config')) {
                return Http::response(['website_channel_config' => ['auth_token' => 'bootstrap']]);
            }
            if ($request->method() === 'PATCH') {
                $learner->delete();

                return Http::response(['id' => 19]);
            }
            if (str_ends_with($request->url(), '/contacts/filter')) {
                return Http::response(['payload' => [['identifier' => 'rokn-user-'.$learner->id, 'id' => 19]]]);
            }
            self::assertSame('DELETE', $request->method());
            self::assertSame($support->account().'/contacts/19', $request->url());

            return Http::response(null, 204);
        });

        $this->actingAs($learner, 'api')->postJson(self::PATH)->assertServiceUnavailable();
        self::assertNull($support->widgetSession($learner->id));
        $this->assertDatabaseHas('chatwoot_contacts', ['user_id' => $learner->id, 'verified_at' => null]);
        $support->eraseDeletedContact($learner->id);
        $this->assertDatabaseMissing('chatwoot_contacts', ['user_id' => $learner->id]);
        Http::assertSentCount(5);
    }

    public function test_account_erasure_removes_only_the_deleted_contact_and_retries_provider_failure(): void
    {
        $active = User::query()->forceCreate(['role' => 'client']);
        $deleted = User::query()->forceCreate(['role' => 'client']);
        $support = app(ChatwootSupport::class);
        $other = User::query()->forceCreate(['role' => 'client']);
        foreach ([$active, $deleted, $other] as $user) {
            DB::table('chatwoot_contacts')->insert([
                'user_id' => $user->id, 'account' => $support->account(), 'contact_id' => $user->id + 100,
                'verified_at' => now(), 'widget_token' => 'unused',
            ]);
        }
        $deleted->delete();
        $other->delete();
        Queue::fake();
        $support->queueDeletedContacts();
        Queue::assertPushed(EraseChatwootContact::class, 2);
        Queue::assertPushed(EraseChatwootContact::class,
            fn ($job) => $job->userId === $deleted->id && $job->queue === 'operations');
        $job = new EraseChatwootContact($deleted->id);
        Http::fake([
            $support->account().'/contacts/'.($deleted->id + 100) => Http::sequence()->pushStatus(503)->pushStatus(200),
            $support->account().'/contacts/'.($other->id + 100) => Http::response(null, 204),
        ]);
        try {
            $job->handle($support);
            self::fail('The failed erasure must remain pending');
        } catch (RequestException) {
            $this->assertDatabaseHas('chatwoot_contacts', ['user_id' => $deleted->id]);
        }
        (new EraseChatwootContact($other->id))->handle($support);
        $this->assertDatabaseMissing('chatwoot_contacts', ['user_id' => $other->id]);
        $this->assertDatabaseHas('chatwoot_contacts', ['user_id' => $deleted->id]);
        $job->handle($support);
        $this->assertDatabaseMissing('chatwoot_contacts', ['user_id' => $deleted->id]);
        $this->assertDatabaseHas('chatwoot_contacts', ['user_id' => $active->id]);
        Http::assertSentCount(3);
    }

    /** @param array{name:?string,name_ar:?string,name_en:?string} $attributes */
    #[DataProvider('contactDisplayNames')]
    public function test_support_uses_the_same_display_name_as_the_student_profile(array $attributes): void
    {
        $learner = User::query()->forceCreate(['role' => 'client', ...$attributes]);
        Http::fake(function (Request $request) use ($learner) {
            if ($request->method() === 'GET') {
                return Http::response(['payload' => [['website_token' => 'website', 'hmac_mandatory' => true]]]);
            }
            if ($request->method() === 'POST') {
                return Http::response(['website_channel_config' => ['auth_token' => 'bootstrap']]);
            }
            self::assertSame($learner->name ?: 'rokn-user-'.$learner->id, $request['name']);
            self::assertSame('rokn-user-'.$learner->id, $request['identifier']);

            return Http::response(['id' => $learner->id + 100, 'widget_auth_token' => 'widget-'.$learner->id]);
        });
        $this->actingAs($learner, 'api')->postJson(self::PATH)->assertOk();
    }

    /** @return iterable<string,array{array{name:?string,name_ar:?string,name_en:?string}}> */
    public static function contactDisplayNames(): iterable
    {
        yield 'chosen name' => [['name' => 'أحمد حسن', 'name_ar' => null, 'name_en' => null]];
        yield 'localized name' => [['name' => 'Provider name', 'name_ar' => 'اسم العرض', 'name_en' => null]];
        yield 'unnamed account' => [['name' => null, 'name_ar' => null, 'name_en' => null]];
    }
}
