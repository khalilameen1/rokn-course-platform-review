<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\PlaybackOperations;
use App\Filament\Resources\BunnyCleanupResource;
use App\Filament\Resources\BunnyCleanupResource\Pages\ListBunnyCleanup;
use App\Filament\Resources\ContactResource;
use App\Filament\Resources\ContactResource\Pages\ViewContact;
use App\Filament\Resources\FeedbackResource;
use App\Filament\Resources\FeedbackResource\Pages\ViewFeedback;
use App\Filament\Resources\PaymentFindingResource;
use App\Filament\Resources\PaymentFindingResource\Pages\ListPaymentFindings;
use App\Http\Middleware\AuditAdminMutation;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AdminAuditLog;
use App\Models\BunnyVideoCleanupCandidate;
use App\Models\Contact;
use App\Models\Course;
use App\Models\FeedbackReport;
use App\Models\Lesson;
use App\Models\PaymentReconciliationFinding;
use App\Models\PlaybackSession;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithStaffPage;
use Tests\TestCase;

final class NativeStaffDecisionAuditTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithStaffPage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RequireAdminMfa::class);
        Http::preventStrayRequests();
        Queue::fake();
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_contact_read_and_deletion_record_the_actor_without_copying_the_message(): void
    {
        $contact = Contact::query()->create(['name' => 'private-contact', 'email' => 'private-contact@example.test',
            'phone' => '-', 'message' => 'private-message', 'read' => false]);
        $url = ContactResource::getUrl('view', ['record' => $contact->id]);
        $this->performStaffAction(ViewContact::class, $url, 'markRead');
        self::assertTrue($contact->fresh()->read);
        $this->assertChange('Contact', (string) $contact->id, 'updated', ['read' => true]);
        $this->performStaffAction(ViewContact::class, $url, 'deleteMessage');
        self::assertNull($contact->fresh());
        $this->assertChange('Contact', (string) $contact->id, 'deleted');
        self::assertSame(2, AdminAuditLog::query()->count());
        self::assertStringNotContainsString('private-', AdminAuditLog::all()->toJson());
    }

    public function test_case_state_and_staff_message_are_audited_without_duplicating_conversation_text(): void
    {
        $case = FeedbackReport::query()->create(['public_id' => (string) Str::ulid(), 'category' => 'bug',
            'status' => 'new', 'priority' => 'normal', 'message' => 'private-original', 'version' => 1]);
        $url = FeedbackResource::getUrl('view', ['record' => $case->id]);
        $this->performStaffAction(ViewFeedback::class, $url, 'state', ['status' => 'reviewing', 'priority' => 'high']);
        self::assertSame('reviewing', $case->fresh()->status);
        $this->assertChange('FeedbackReport', (string) $case->id, 'updated', ['status' => 'reviewing']);
        $this->performStaffAction(ViewFeedback::class, $url, 'message', ['visibility' => 'internal', 'message' => 'private-staff-note']);
        $message = $case->messages()->sole();
        $this->assertChange('SupportCaseMessage', (string) $message->id, 'created', ['visibility' => 'internal']);
        self::assertSame(2, AdminAuditLog::query()->count());
        self::assertStringNotContainsString('private-', AdminAuditLog::all()->toJson());
    }

    public function test_financial_review_records_each_decision_and_preserves_the_reviewer(): void
    {
        $finding = PaymentReconciliationFinding::query()->create(['provider' => 'kashier', 'order_ref' => 'AUDIT-REVIEW',
            'fingerprint' => hash('sha256', 'AUDIT-REVIEW'), 'kind' => 'provider_unavailable', 'state' => 'open',
            'first_seen_at' => now(), 'last_seen_at' => now(), 'evidence' => ['private' => 'private-provider-detail']]);
        foreach (['resolve' => 'resolved', 'reopen' => 'open', 'ignore' => 'ignored'] as $action => $state) {
            $this->performStaffAction(ListPaymentFindings::class, PaymentFindingResource::listUrl(['state' => $finding->fresh()->state]),
                $action, ['note' => 'راجعنا دليل البوابة'], (string) $finding->id);
            self::assertSame($state, $finding->fresh()->state);
            $this->assertChange('PaymentReconciliationFinding', (string) $finding->id, 'updated', ['state' => $state]);
        }
        self::assertSame(3, AdminAuditLog::query()->count());
        self::assertStringNotContainsString('private-provider-detail', AdminAuditLog::all()->toJson());
    }

    public function test_stale_playback_termination_records_the_result_without_device_diagnostics(): void
    {
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس', 'is_coming_soon' => true]);
        $lesson = Lesson::query()->create(['list_id' => $course->id, 'title_ar' => 'مقطع']);
        $session = PlaybackSession::query()->create(['id' => (string) Str::uuid(), 'user_id' => auth('web')->id(),
            'lesson_id' => $lesson->id, 'started_at' => now()->subHour(), 'last_heartbeat_at' => now()->subHour(),
            'source_host' => 'private-delivery', 'diagnostics' => ['secret' => 'private-device']]);
        $this->performStaffAction(PlaybackOperations::class, PlaybackOperations::getUrl(), 'terminate', record: $session->id);
        self::assertSame('admin_stale_termination', $session->fresh()->end_reason);
        $this->assertChange('PlaybackSession', $session->id, 'updated', ['end_reason' => 'admin_stale_termination']);
        self::assertStringNotContainsString('private-', AdminAuditLog::all()->toJson());
    }

    public function test_cleanup_approval_records_the_reviewer_without_deleting_the_video(): void
    {
        $candidate = BunnyVideoCleanupCandidate::query()->create(['video_guid' => 'audit-video', 'reason' => 'superseded_video',
            'eligible_after' => now()->addDay(), 'requires_review' => true]);
        $this->performStaffAction(ListBunnyCleanup::class, BunnyCleanupResource::getUrl(), 'approve', record: (string) $candidate->id);
        self::assertNotNull($candidate->fresh()->reviewed_at);
        self::assertNull($candidate->fresh()->remote_deleted_at);
        $this->assertChange('BunnyVideoCleanupCandidate', (string) $candidate->id, 'updated', ['reviewed_by' => auth('web')->id()]);
        Http::assertNothingSent();
    }

    private function assertChange(string $subject, string $id, string $event, array $attributes = []): void
    {
        $entry = AdminAuditLog::query()->where('event', AuditAdminMutation::LIVEWIRE_ROUTE)->latest('id')->firstOrFail();
        self::assertSame((int) auth('web')->id(), (int) $entry->causer_id);
        self::assertSame('POST', $entry->getExtraProperty('http_method'));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $entry->getExtraProperty('ip_address'));
        $change = collect($entry->getExtraProperty('changes'))->first(fn (array $change): bool =>
            $change['subject'] === $subject && $change['id'] === $id && $change['event'] === $event);
        self::assertNotNull($change);
        foreach ($attributes as $key => $value) {
            self::assertSame($value, $change['attributes'][$key]);
        }
    }
}
