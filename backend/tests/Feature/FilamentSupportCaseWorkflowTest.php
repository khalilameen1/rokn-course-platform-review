<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\ContactResource;
use App\Filament\Resources\FeedbackResource;
use App\Filament\Resources\FeedbackResource\Pages\ViewFeedback;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Contact;
use App\Models\Course;
use App\Models\FeedbackAttachment;
use App\Models\FeedbackReport;
use App\Models\Order;
use App\Models\StaffMember;
use App\Models\SupportCaseMessage;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Services\ChatwootReports;
use App\Services\ChatwootSupport;
use Illuminate\Support\Facades\DB;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class FilamentSupportCaseWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('feedback');
        $this->actingAs($this->user('admin'), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->withoutMiddleware(RequireAdminMfa::class);
    }

    public function test_guest_case_labels_the_saved_reply_without_promising_delivery(): void
    {
        Mail::fake();
        $report = $this->report(['requester_email' => 'visitor@example.test']);
        $page = Livewire::test(ViewFeedback::class, ['record' => $report->id]);
        $page->mountAction('message')->assertActionMounted('message');
        $form = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName());
        self::assertSame(['customer' => 'رد محفوظ في البلاغ', 'internal' => 'ملاحظة داخلية للفريق'], $form->getComponent('visibility')->getOptions());
        self::assertSame('الرسالة تُحفظ في البلاغ للفريق ولا تُرسل إلى صاحب البلاغ', $page->instance()->getMountedAction()->getModalDescription());
        $page->unmountAction();
        self::assertSame(0, $report->messages()->count());
        $page->callAction('message', data: ['message' => 'ملاحظة داخلية للفريق', 'visibility' => 'internal'])->assertHasNoActionErrors();
        $page->callAction('message', data: ['message' => 'رد واضح للطالب', 'visibility' => 'customer'])->assertHasNoActionErrors();
        self::assertSame(2, $report->messages()->count());
        self::assertSame(1, $report->messages()->where('visibility', 'internal')->count());
        self::assertSame('reviewing', $report->fresh()->status);
        self::assertSame(3, $report->fresh()->version);
        $page->assertSee('ملاحظة داخلية للفريق')->assertSee('رد واضح للطالب')->assertSee('مشكلة تحتاج مراجعة')->assertSee('ملاحظة داخلية — حساب admin');
        self::assertCount(3, $page->instance()->conversation());
        $sent = $report->messages()->where('visibility', 'customer')->sole();
        $this->post(route('admin.feedback.message', $report), [
            'message' => $sent->body, 'visibility' => 'customer',
            'client_request_id' => $sent->client_request_id, 'version' => 2,
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'تم حفظ الرد في البلاغ');
        Mail::assertNothingOutgoing();
        self::assertSame(2, $report->messages()->count());
        self::assertSame(3, $report->fresh()->version);
    }

    public function test_signed_in_case_shows_saved_learner_messages_without_the_staff_channel(): void
    {
        Http::fake([]);
        $learner = $this->user();
        $report = $this->report(['user_id' => $learner->id]);
        app(\App\Services\SupportCaseService::class)->appendLearnerMessage(
            $report, $learner, 'رد الطالب المحفوظ قبل توصيله للقناة', (string) Str::uuid(), null
        );

        Livewire::test(ViewFeedback::class, ['record' => $report->id])
            ->assertSee($report->message)
            ->assertSee('رد الطالب المحفوظ قبل توصيله للقناة')
            ->assertActionVisible('reportConversation')->assertActionHidden('message');
        Http::assertNothingSent();
    }

    public function test_report_channel_outage_notifies_staff_and_marks_only_undelivered_messages(): void
    {
        $learner = $this->user();
        $report = $this->report(['user_id' => $learner->id]);
        $cases = app(\App\Services\SupportCaseService::class);
        $cases->appendLearnerMessage($report, $learner, 'رسالة لم تصل بعد', (string) Str::uuid());
        $delivered = $cases->appendLearnerMessage($report, $learner, 'رسالة وصلت من قبل', (string) Str::uuid());
        $delivered->forceFill(['chatwoot_message_id' => 41])->save();
        config(['services.chatwoot' => ['url' => 'https://support.example.test', 'account_id' => 7,
            'website_token' => 'fixture-site', 'identity_secret' => 'fixture-hmac', 'api_token' => 'fixture-token',
            'report_inbox_id' => 9]]);
        DB::table('chatwoot_contacts')->insert(['user_id' => $learner->id, 'account' => app(ChatwootSupport::class)->account(),
            'contact_id' => 19, 'verified_at' => now()]);
        Http::fake(['*/inboxes/9' => Http::response(null, 503)]);
        $page = Livewire::test(ViewFeedback::class, ['record' => $report->id]);
        $messages = collect($page->instance()->conversation())->keyBy('body');
        self::assertStringContainsString('لسه ما وصلش', $messages['رسالة لم تصل بعد']['kind']);
        self::assertSame('الطالب', $messages['رسالة وصلت من قبل']['kind']);
        $page->callAction('reportConversation')->assertNotified('محادثة الدعم مش متاحة دلوقتي')
            ->assertSee('رسالة لم تصل بعد');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('report_conversations', 0);
    }

    public function test_read_only_staff_can_open_a_linked_thread_but_cannot_create_one(): void
    {
        $report = $this->report(['user_id' => $this->user()->id]);
        $reader = $this->user('moderator');
        StaffMember::query()->create(['user_id' => $reader->id])->givePermissionTo(Permission::findOrCreate('support.read', 'web'));
        $this->actingAs($reader, 'web');
        config(['services.chatwoot.url' => 'https://support.example.test', 'services.chatwoot.account_id' => 7,
            'services.chatwoot.report_inbox_id' => 9]);
        Http::fake([]);
        Livewire::test(ViewFeedback::class, ['record' => $report->id])
            ->assertActionHidden('reportConversation')->call('mountAction', 'reportConversation')->assertNoRedirect();
        $this->assertDatabaseCount('report_conversations', 0);
        DB::table('report_conversations')->insert(['report_id' => $report->id, 'account_key' => app(ChatwootReports::class)->accountKey(),
            'inbox_id' => 9, 'conversation_id' => 32]);
        Livewire::test(ViewFeedback::class, ['record' => $report->id])
            ->assertActionVisible('reportConversation')->callAction('reportConversation')
            ->assertRedirect('https://support.example.test/app/accounts/7/conversations/32');
        Http::assertNothingSent();
    }

    public function test_navigation_badges_count_only_the_work_on_each_support_screen(): void
    {
        $this->report(['status' => 'new']);
        $this->report(['status' => 'waiting_for_user']);
        $this->report(['status' => 'resolved']);
        $sender = ['name' => 'زائر', 'email' => 'visitor@example.test', 'phone' => '01000000000'];
        Contact::query()->create($sender + ['message' => 'رسالة غير مقروءة', 'read' => false]);
        Contact::query()->create($sender + ['message' => 'رسالة تمت قراءتها', 'read' => true]);
        $deletion = Contact::query()->forceCreate($sender + ['message' => 'طلب حذف قائم', 'read' => true,
            'request_type' => Contact::TYPE_ACCOUNT_DELETION, 'resolution_status' => Contact::RESOLUTION_PROCESSING]);
        Contact::query()->forceCreate($sender + ['message' => 'طلب حذف مغلق', 'read' => true,
            'request_type' => Contact::TYPE_ACCOUNT_DELETION, 'resolution_status' => Contact::RESOLUTION_CLOSED]);

        $feedbackBadge = fn () => FeedbackResource::getNavigationItems()[0]->getBadge();
        $contactsBadge = fn () => ContactResource::getNavigationItems()[0]->getBadge();
        self::assertSame('2', $feedbackBadge());
        self::assertSame('2', $contactsBadge());

        $reader = $this->user('moderator');
        StaffMember::query()->create(['user_id' => $reader->id])->givePermissionTo(Permission::findOrCreate('support.read', 'web'));
        $this->actingAs($reader, 'web');
        self::assertTrue(FeedbackResource::canViewAny());
        self::assertTrue(ContactResource::canViewAny());
        self::assertSame('2', $feedbackBadge());
        $deletion->forceFill(['resolution_status' => Contact::RESOLUTION_CLOSED])->save();
        self::assertSame('1', $contactsBadge());
        self::assertSame('2', $feedbackBadge());

        $other = $this->user('moderator');
        StaffMember::query()->create(['user_id' => $other->id])->givePermissionTo(Permission::findOrCreate('finance.read', 'web'));
        $this->actingAs($other, 'web');
        self::assertFalse(FeedbackResource::canViewAny());
        self::assertNull($feedbackBadge());
        self::assertNull($contactsBadge());
    }

    public function test_native_state_action_and_stale_page_do_not_overwrite_newer_decisions(): void
    {
        $report = $this->report();
        $stale = Livewire::test(ViewFeedback::class, ['record' => $report->id]);
        Livewire::test(ViewFeedback::class, ['record' => $report->id])->callAction('state', data: [
            'status' => 'reviewing', 'priority' => 'high', 'assigned_to' => auth('web')->id(), 'resolution_kind' => null,
        ])->assertHasNoActionErrors();
        self::assertSame('high', $report->fresh()->priority);
        $stale->callAction('state', data: ['status' => 'closed', 'priority' => 'normal', 'assigned_to' => null, 'resolution_kind' => 'fixed']);
        self::assertSame('reviewing', $report->fresh()->status);
        self::assertSame(1, $report->events()->count());
    }

    public function test_current_initial_message_is_not_duplicated_in_the_conversation(): void
    {
        $requestId = (string) Str::uuid();
        $report = $this->report(['client_request_id' => $requestId]);
        SupportCaseMessage::query()->create(['public_id' => (string) Str::ulid(), 'feedback_report_id' => $report->id,
            'author_type' => 'learner', 'visibility' => 'customer', 'body' => $report->message,
            'client_request_id' => $requestId, 'request_fingerprint' => hash('sha256', 'initial')]);
        $page = Livewire::test(ViewFeedback::class, ['record' => $report->id])->assertSee($report->message);
        self::assertCount(1, $page->instance()->conversation());
    }

    public function test_compensation_needs_confirmation_obeys_ceiling_and_credits_once_through_the_order_ledger(): void
    {
        [$report, $owner] = $this->settledCase();
        $data = ['amount' => 100, 'note' => 'عطل تشغيل موثق بعد المراجعة'];
        Livewire::test(ViewFeedback::class, ['record' => $report->id])->callAction('compensate', data: $data)
            ->assertHasActionErrors(['confirm_credit']);
        self::assertSame(0, WalletTransaction::query()->where('category', 'course_service_compensation')->count());
        Livewire::test(ViewFeedback::class, ['record' => $report->id])->callAction('compensate', data: [...$data, 'amount' => 501, 'confirm_credit' => true])
            ->assertHasActionErrors(['amount' => 'max']);
        $page = Livewire::test(ViewFeedback::class, ['record' => $report->id]);
        $page->callAction('compensate', data: [...$data, 'confirm_credit' => true])->assertHasNoActionErrors();
        self::assertSame(100, (int) $owner->fresh()->wallet_coins);
        self::assertSame(100, (int) WalletTransaction::query()->where('category', 'course_service_compensation')->sum('amount'));
        self::assertSame(400, $page->instance()->compensableCoins());
        self::assertSame('compensated', $report->fresh()->resolution_kind);
    }

    public function test_private_attachments_are_linked_through_the_authorized_delivery_route_and_case_get_does_not_write(): void
    {
        $report = $this->report(['guest_access_hash' => 'must-not-render-guest-secret']);
        Storage::disk('feedback')->put('private/native.jpg', 'test-image-bytes');
        $attachment = FeedbackAttachment::query()->create(['feedback_report_id' => $report->id, 'disk' => 'feedback', 'path' => 'private/native.jpg',
            'mime_type' => 'image/jpeg', 'sha256' => hash('sha256', 'test-image-bytes'), 'size_bytes' => 16, 'scan_status' => 'sanitized']);
        $before = $report->refresh()->getAttributes();
        Livewire::test(ViewFeedback::class, ['record' => $report->id])->assertSee(route('admin.feedback.attachment', [$report, $attachment]))
            ->assertDontSee('private/native.jpg')->assertDontSee('must-not-render-guest-secret');
        $this->get(route('admin.feedback.attachment', [$report, $attachment]))->assertOk()->assertContent('test-image-bytes')
            ->assertHeader('Content-Disposition', 'inline; filename='.$report->public_id.'.jpg');
        self::assertSame($before, $report->fresh()->getAttributes());
        self::assertSame(0, $report->events()->count());
    }

    public function test_portfolio_report_keeps_the_existing_suspend_restore_workflow_and_permissions(): void
    {
        $owner = $this->user();
        $report = $this->report(['screen_key' => 'public_portfolio_report', 'context' => ['portfolio_owner_id' => $owner->id]]);
        $page = Livewire::test(ViewFeedback::class, ['record' => $report->id]);
        $page->callAction('portfolioSharing')->assertHasNoActionErrors();
        self::assertNotNull($owner->fresh()->portfolio_sharing_suspended_at);
        $page->callAction('portfolioSharing')->assertHasNoActionErrors();
        self::assertNull($owner->fresh()->portfolio_sharing_suspended_at);
        $this->actingAs($this->user('moderator'), 'web');
        Livewire::test(ViewFeedback::class, ['record' => $report->id])->assertForbidden();
    }

    private function report(array $data = []): FeedbackReport
    {
        return FeedbackReport::query()->create(['public_id' => (string) Str::ulid(), 'category' => 'bug', 'status' => 'new', 'priority' => 'normal',
            'message' => 'مشكلة تحتاج مراجعة', 'version' => 1, ...$data]);
    }

    private function settledCase(): array
    {
        $owner = $this->user();
        $course = Course::factory()->create(['tenant_id' => 1, 'is_coming_soon' => true]);
        $wallet = app(WalletService::class);
        $wallet->credit($owner->id, 500, 'test-credit', (string) Str::uuid());
        $debit = $wallet->debit($owner->id, 500, 'course_purchase', (string) Str::uuid(), $course);
        $order = Order::query()->create(['user_id' => $owner->id, 'course_id' => $course->id, 'wallet_transaction_id' => $debit->id,
            'payment_method' => Order::PAYMENT_METHOD_WALLET_COINS, 'amount' => 500, 'final_amount' => 500, 'total_coins' => 500,
            'status' => Order::STATUS_APPROVED, 'financial_status' => Order::FINANCIAL_SETTLED]);

        return [$this->report(['user_id' => $owner->id, 'order_id' => $order->id]), $owner];
    }

    private function user(string $role = 'client'): User
    {
        return User::query()->forceCreate(['name' => 'حساب '.$role, 'email' => Str::uuid().'@native-support.test', 'role' => $role, 'active' => true]);
    }
}
