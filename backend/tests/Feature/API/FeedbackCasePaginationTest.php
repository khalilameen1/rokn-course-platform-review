<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\FeedbackReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FeedbackCasePaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeTime();
    }

    public function test_learner_can_page_through_only_own_cases_and_open_the_twenty_first_case(): void
    {
        $learner = $this->learner('support-pages@rokn.test');
        $other = $this->learner('other-support-pages@rokn.test');
        $token = $learner->generateApiToken();
        $oldCase = $this->report($learner, 'البلاغ القديم المطلوب متابعته');
        $oldCase->forceFill(['updated_at' => now()->subDay()])->save();

        $recentIds = [];
        for ($index = 0; $index < 20; $index++) {
            $recentIds[] = $this->report($learner, 'بلاغ أحدث '.$index)->public_id;
        }
        // Other owners' newer cases must not consume this learner's page slots.
        $foreignCase = $this->report($other, 'بلاغ الحساب الآخر');
        $guestCase = $this->report(null, 'بلاغ ضيف');

        $first = $this->withToken($token)->getJson('/api/v1/feedback?page=1')
            ->assertOk()
            ->assertJsonCount(20, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.has_more', true);
        self::assertSame(array_reverse($recentIds), array_column($first->json('data.items'), 'public_id'));

        $second = $this->withToken($token)->getJson('/api/v1/feedback?page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.public_id', $oldCase->public_id)
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.has_more', false);
        self::assertSame(
            [...array_reverse($recentIds), $oldCase->public_id],
            array_column([...$first->json('data.items'), ...$second->json('data.items')], 'public_id')
        );

        $this->withToken($token)->getJson('/api/v1/feedback/'.$oldCase->public_id)
            ->assertOk()
            ->assertJsonPath('data.public_id', $oldCase->public_id)
            ->assertJsonPath('data.message', $oldCase->message)
            ->assertJsonPath('data.status', 'received');
        $this->withToken($token)->getJson('/api/v1/feedback/'.$foreignCase->public_id)->assertNotFound();
        $this->withToken($token)->getJson('/api/v1/feedback/'.$guestCase->public_id)->assertNotFound();
    }

    public function test_cursor_keeps_an_older_case_that_support_updates_between_reads(): void
    {
        $learner = $this->learner('support-cursor@rokn.test');
        $olderCase = $this->report($learner, 'Original support case');
        $recentIds = [];
        for ($index = 0; $index < 20; $index++) {
            $recentIds[] = $this->report($learner, 'Other case '.$index)->public_id;
        }
        $this->withToken($learner->generateApiToken());
        $first = $this->getJson('/api/v1/feedback?pagination_mode=cursor')
            ->assertOk()
            ->assertJsonPath('data.pagination.has_more', true);
        self::assertSame(array_reverse($recentIds), array_column($first->json('data.items'), 'public_id'));

        $this->travel(1)->minute();
        $olderCase->update(['status' => 'waiting_for_user']);
        $this->report($learner, 'New case from another device');

        // Numeric pages can now shift the old case to a page the learner
        // already read. The immutable boundary must still include it.
        $next = $first->json('data.pagination.next_before_id');
        self::assertIsInt($next);
        $this->getJson('/api/v1/feedback?pagination_mode=cursor&before_id='.$next)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.public_id', $olderCase->public_id)
            ->assertJsonPath('data.items.0.status', 'waiting_for_you')
            ->assertJsonPath('data.pagination.has_more', false)
            ->assertJsonPath('data.pagination.next_before_id', null);
    }

    public function test_empty_requested_page_is_terminal(): void
    {
        $learner = $this->learner('support-empty-page@rokn.test');
        $this->report($learner, 'حالة واحدة');
        // This is also Laravel's response after earlier pages shrink while a
        // client is following pagination, not a malformed pagination contract.
        $this->withToken($learner->generateApiToken())->getJson('/api/v1/feedback?page=2')
            ->assertOk()
            ->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.last_page', 1)
            ->assertJsonPath('data.pagination.has_more', false);
    }

    public function test_reply_returns_a_waiting_case_to_review_and_replaying_it_keeps_one_message(): void
    {
        $learner = $this->learner('waiting-case@rokn.test');
        $report = $this->report($learner, 'تفاصيل المشكلة');
        $report->update(['status' => 'waiting_for_user']);
        $this->withToken($learner->generateApiToken());
        $url = '/api/v1/feedback/'.$report->public_id;
        $reply = ['client_request_id' => (string) Str::uuid(), 'message' => 'التفاصيل المطلوبة'];
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'waiting_for_you');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson($url.'/messages', $reply)->assertOk()
                ->assertJsonPath('data.status', 'in_progress')
                ->assertJsonCount(1, 'data.messages');
        }
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'in_progress');
        $report->refresh();
        self::assertSame('reviewing', $report->status);
        self::assertNull($report->reopened_at);
        self::assertSame(2, (int) $report->version);
        $this->assertDatabaseHas('support_case_events', [
            'feedback_report_id' => $report->id, 'event_type' => 'learner_replied',
            'from_status' => 'waiting_for_user', 'to_status' => 'reviewing',
        ]);
    }

    public function test_guest_index_requires_authentication(): void
    {
        $this->getJson('/api/v1/feedback')->assertUnauthorized();
    }

    private function learner(string $email): User
    {
        return User::query()->forceCreate([
            'name' => 'Support Learner',
            'email' => $email,
            'role' => 'client',
            'active' => true,
        ]);
    }

    private function report(?User $owner, string $message): FeedbackReport
    {
        return FeedbackReport::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $owner?->id,
            'category' => 'bug',
            'status' => 'new',
            'priority' => 'normal',
            'message' => $message,
            'version' => 1,
        ]);
    }
}
