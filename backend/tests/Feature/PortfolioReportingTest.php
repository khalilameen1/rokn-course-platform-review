<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminMfa;
use App\Models\FeedbackReport;
use App\Models\SupportCaseEvent;
use App\Models\User;
use App\Services\PortfolioReviewReadService;
use App\Services\PublicPortfolioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PortfolioReportingTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $role = 'student'): User
    {
        return User::query()->forceCreate([
            'name' => 'Learner', 'email' => Str::uuid().'@rokn.test',
            'password' => 'not-used', 'role' => $role, 'active' => true,
            'portfolio_slug' => 'rokn-'.strtolower(Str::random(24)),
        ]);
    }

    public function test_public_report_reaches_support_once_without_exposing_the_reporter(): void
    {
        $owner = $this->owner();
        $this->approveFixture($owner);
        $url = route('portfolio.report', $owner->portfolio_slug);
        $payload = ['message' => 'هذا المحتوى منسوخ دون إذن', 'email' => 'reporter@rokn.test'];
        $this->post($url, $payload)->assertRedirect(route('portfolio.public', $owner->portfolio_slug));
        $this->post($url, $payload)->assertRedirect();
        self::assertSame(1, FeedbackReport::query()->count());
        $report = FeedbackReport::query()->firstOrFail();
        self::assertSame('public_portfolio_report', $report->screen_key);
        self::assertSame($owner->id, $report->context['portfolio_owner_id']);
        self::assertNull($report->user_id);
        $this->get(route('portfolio.public', $owner->portfolio_slug))
            ->assertOk()->assertSee('الإبلاغ عن محتوى')->assertDontSee('reporter@rokn.test');
    }

    public function test_duplicate_check_shares_the_report_transaction_and_expires_after_ten_minutes(): void
    {
        $owner = $this->owner();
        $this->approveFixture($owner);
        $url = route('portfolio.report', $owner->portfolio_slug);
        $payload = ['message' => 'محتوى يحتاج مراجعة'];
        $outside = DB::transactionLevel();
        $checkedAt = [];
        DB::listen(static function ($event) use (&$checkedAt): void {
            if (str_starts_with(strtolower($event->sql), 'select exists')
                && str_contains($event->sql, 'request_fingerprint')) {
                $checkedAt[] = DB::transactionLevel();
            }
        });

        $this->post($url, $payload)->assertRedirect();
        $this->post($url, $payload)->assertRedirect();
        self::assertSame(1, FeedbackReport::query()->count());
        $this->travel(11)->minutes();
        $this->post($url, $payload)->assertRedirect();
        self::assertSame(2, FeedbackReport::query()->count());
        self::assertCount(3, $checkedAt);
        self::assertGreaterThan($outside, min($checkedAt));
    }

    public function test_only_admin_can_suspend_and_restore_sharing_without_deleting_work(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $owner = $this->owner();
        $this->approveFixture($owner);
        $this->post(route('portfolio.report', $owner->portfolio_slug), ['message' => 'محتوى غير مناسب للنشر'])->assertRedirect();
        $report = FeedbackReport::query()->firstOrFail();
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('operations'));
        $this->actingAs($this->owner('moderator'), 'web');
        self::assertFalse(\App\Filament\Resources\FeedbackResource::allows('portfolio-sharing'));
        $this->actingAs($this->owner('admin'), 'web');
        $page = \Livewire\Livewire::test(\App\Filament\Resources\FeedbackResource\Pages\ViewFeedback::class, ['record' => $report->id]);
        $page->callAction('portfolioSharing')->assertHasNoActionErrors();
        self::assertNotNull($owner->fresh()->portfolio_sharing_suspended_at);
        self::assertNull(app(PublicPortfolioService::class)->find($owner->portfolio_slug));
        self::assertNull(app(PublicPortfolioService::class)->mediaForPortfolio($owner->portfolio_slug, (string) Str::uuid()));
        self::assertNotNull(User::find($owner->id));
        $page->callAction('portfolioSharing')->assertHasNoActionErrors();
        self::assertNotNull(app(PublicPortfolioService::class)->find($owner->portfolio_slug));
    }

    public function test_invalid_or_suspended_profile_cannot_receive_public_reports(): void
    {
        $this->post('/@missing/report', ['message' => 'محتوى غير مناسب'])->assertNotFound();
        $owner = $this->owner();
        $owner->forceFill(['portfolio_sharing_suspended_at' => now()])->save();
        $this->post(route('portfolio.report', $owner->portfolio_slug), ['message' => 'محتوى غير مناسب'])->assertNotFound();
        self::assertSame(0, FeedbackReport::query()->count());
    }

    public function test_repeating_a_sharing_decision_records_one_case_event(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $owner = $this->owner();
        $this->approveFixture($owner);
        $this->post(route('portfolio.report', $owner->portfolio_slug), ['message' => 'محتوى غير مناسب للنشر'])->assertRedirect();
        $report = FeedbackReport::query()->firstOrFail();
        $moderation = app(\App\Services\PortfolioModerationService::class);
        $admin = $this->owner('admin');

        $moderation->setSharingSuspended($report, $admin->id, true);
        $suspendedAt = $owner->fresh()->portfolio_sharing_suspended_at;
        $this->travel(5)->minutes();
        $moderation->setSharingSuspended($report, $admin->id, true);

        self::assertEquals($suspendedAt, $owner->fresh()->portfolio_sharing_suspended_at);
        $events = SupportCaseEvent::query()->where('feedback_report_id', $report->id);
        self::assertSame(1, (clone $events)->where('event_type', 'portfolio_sharing_suspended')->count());
        self::assertSame((int) $admin->id, (int) (clone $events)->where('event_type', 'portfolio_sharing_suspended')->value('actor_id'));
        self::assertSame(0, (clone $events)->where('event_type', 'portfolio_sharing_restored')->count());
    }

    private function approveFixture(User $owner): void
    {
        $owner = $owner->fresh();
        $snapshot = app(PortfolioReviewReadService::class)->snapshot($owner);
        $owner->forceFill(['portfolio_sharing_status' => 'approved', 'portfolio_approved_hash' => $snapshot['hash']])->save();
        \App\Models\PortfolioPublication::query()->updateOrCreate(['user_id' => $owner->id], [
            'revision' => $snapshot['revision'], 'content_hash' => $snapshot['hash'],
            'content' => json_encode($snapshot['content'], JSON_THROW_ON_ERROR),
            'published_at' => now(),
        ]);
    }
}
