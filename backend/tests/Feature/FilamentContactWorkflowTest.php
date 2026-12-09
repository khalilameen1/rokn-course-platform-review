<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\StudentIdentityBroker;
use App\Filament\Resources\ContactResource;
use App\Filament\Resources\ContactResource\Pages\ListContacts;
use App\Filament\Resources\ContactResource\Pages\ViewContact;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Contact;
use App\Models\SocialAccount;
use App\Models\StaffMember;
use App\Models\User;
use App\Support\ContactEditorVersion;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class FilamentContactWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('public');
        $this->actingAs($this->user('admin'), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_contact_phone_opens_the_dialer_from_the_list_and_details(): void
    {
        $message = $this->message();
        $message->update(['phone' => '٠١٠٠ ٠٦٩ ٤٥٦٧']);

        Livewire::test(ListContacts::class)->assertSeeHtml('href="tel:+201000694567"');
        Livewire::test(ViewContact::class, ['record' => $message->id])->assertSeeHtml('href="tel:+201000694567"');
        $message->update(['phone' => '—']);
        Livewire::test(ViewContact::class, ['record' => $message->id])->assertDontSeeHtml('href="tel:');
        $deletion = $this->message(deletion: true);
        Livewire::test(ViewContact::class, ['record' => $deletion->id])->assertDontSeeHtml('href="tel:');
    }

    public function test_reading_is_explicit_and_normal_message_deletion_uses_the_owner(): void
    {
        $message = $this->message();
        Livewire::test(ViewContact::class, ['record' => $message->id])->assertSee('رسالة عادية');
        self::assertFalse($message->fresh()->read);
        Livewire::test(ViewContact::class, ['record' => $message->id])->callAction('markRead');
        self::assertTrue($message->fresh()->read);
        Livewire::test(ViewContact::class, ['record' => $message->id])->callAction('deleteMessage')->assertRedirect(ContactResource::getUrl());
        self::assertNull($message->fresh());
    }

    public function test_deletion_request_requires_processing_and_valid_outcome_with_explicit_confirmation(): void
    {
        $student = $this->user();
        $request = $this->message($student, true);
        $page = Livewire::test(ViewContact::class, ['record' => $request->id])->assertSee('رقم '.$student->id)->assertActionHidden('closeRequest');
        $page->callAction('startProcessing');
        self::assertTrue($request->fresh()->isProcessing());
        self::assertSame((int) auth('web')->id(), $request->fresh()->getAttribute('resolution_metadata')['processing_started_by']);
        $page->callAction('closeRequest', ['outcome' => 'no_account_found', 'confirm_close' => true])->assertHasActionErrors(['outcome']);
        self::assertFalse($request->fresh()->isResolved());
        $page->unmountAction()->callAction('closeRequest', ['outcome' => 'duplicate', 'confirm_close' => false])->assertHasActionErrors(['confirm_close']);
        $page->unmountAction()->callAction('closeRequest', ['outcome' => 'duplicate', 'resolution_note' => 'طلب مكرر', 'confirm_close' => true])->assertHasNoActionErrors();
        self::assertTrue($request->fresh()->isResolved());
        self::assertSame('duplicate', $request->fresh()->getAttribute('resolution_metadata')['outcome']);
        self::assertNotNull($student->fresh());
    }

    public function test_verified_account_deletion_validates_identity_confirmations_then_retains_the_audit_request(): void
    {
        $student = $this->user();
        $request = $this->message($student, true);
        $page = Livewire::test(ViewContact::class, ['record' => $request->id])->callAction('startProcessing');
        $fields = ['account_email' => $student->email, 'verification_note' => 'تحققت من ملكية الحساب', 'confirm_identity' => true, 'confirm_delete' => true];
        $page->callAction('deleteAccount', [...$fields, 'confirm_identity' => false])->assertHasActionErrors(['confirm_identity']);
        self::assertFalse($student->fresh()->trashed());
        $page->unmountAction()->callAction('deleteAccount', [...$fields, 'account_email' => 'wrong@rokn.test'])->assertHasActionErrors(['account_email']);
        $page->unmountAction()->callAction('deleteAccount', $fields)->assertHasNoActionErrors();
        self::assertTrue(User::withTrashed()->findOrFail($student->id)->trashed());
        self::assertTrue($request->fresh()->isResolved());
        self::assertSame(Contact::RESOLUTION_FULFILLED, $request->fresh()->resolution_status);
        self::assertSame(Contact::MANUAL_VERIFIED_DELETION, $request->fresh()->getAttribute('resolution_metadata')['outcome']);
        $legacy = $this->message(deletion: true);
        $legacy->forceFill(['resolution_status' => Contact::RESOLUTION_CLOSED, 'resolved_at' => now(),
            'resolution_metadata' => ['outcome' => Contact::MANUAL_VERIFIED_DELETION]])->save();
        $closed = $this->message(deletion: true);
        $closed->forceFill(['resolution_status' => Contact::RESOLUTION_CLOSED, 'resolved_at' => now(),
            'resolution_metadata' => ['outcome' => 'duplicate']])->save();
        Livewire::test(ListContacts::class)->filterTable('resolution_status', Contact::RESOLUTION_FULFILLED)
            ->assertCanSeeTableRecords([$request, $legacy])->assertCanNotSeeTableRecords([$closed]);
        Livewire::test(ListContacts::class)->filterTable('resolution_status', Contact::RESOLUTION_CLOSED)
            ->assertCanSeeTableRecords([$closed])->assertCanNotSeeTableRecords([$request, $legacy]);
        Livewire::test(ViewContact::class, ['record' => $request->id])->assertActionHidden('deleteMessage')->assertActionHidden('deleteAccount');
    }

    public function test_stale_view_cannot_change_read_state_or_delete_a_message(): void
    {
        $message = $this->message();
        $page = Livewire::test(ViewContact::class, ['record' => $message->id]);
        $message->update(['message' => 'أحدث رسالة']);
        $page->callAction('markRead');
        self::assertFalse($message->fresh()->read);
        $page->callAction('deleteMessage');
        self::assertNotNull($message->fresh());
    }

    public function test_support_manager_can_process_a_deletion_request_but_cannot_erase_the_account(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $student = $this->user();
        $contact = $this->message($student, true);
        $support = $this->user('moderator');
        StaffMember::query()->create(['user_id' => $support->id])->givePermissionTo(
            Permission::findOrCreate('support.read', 'web'),
            Permission::findOrCreate('support.manage', 'web'),
        );
        $this->actingAs($support, 'web');
        Livewire::test(ViewContact::class, ['record' => $contact->id])->callAction('startProcessing')
            ->assertHasNoActionErrors()->assertActionHidden('deleteAccount')->assertActionVisible('closeRequest');

        $this->post(route('admin.contacts.execute-account-deletion', $contact))->assertForbidden();
        self::assertTrue($contact->fresh()->isProcessing());
        self::assertFalse($student->fresh()->trashed());
    }

    public function test_provider_outage_keeps_a_verified_request_open_in_both_staff_flows(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        foreach (['apple', 'keycloak'] as $provider) {
            $student = $this->user();
            if ($provider === 'apple') {
                config(['services.apple.team_id' => '']);
                SocialAccount::query()->create([
                    'user_id' => $student->id, 'provider' => 'apple', 'provider_user_id' => 'apple-student',
                    'apple_client_id' => 'com.rokn', 'apple_refresh_token' => 'fixture', 'last_verified_at' => now(),
                ]);
            } else {
                config(['social_auth.keycloak.issuer' => 'https://identity.rokn.test/realms/learners']);
                app(StudentIdentityBroker::class)->link($student, (string) Str::uuid());
                Http::fake(['identity.rokn.test/*' => Http::response([], 503)]);
            }
            $contact = $this->message($student, true);
            $page = Livewire::test(ViewContact::class, ['record' => $contact->id])->callAction('startProcessing');
            $fields = ['account_email' => $student->email, 'verification_note' => 'تحققت من ملكية الحساب', 'confirm_identity' => true, 'confirm_delete' => true];
            $page->callAction('deleteAccount', $fields)->assertHasActionErrors(['confirm_delete']);
            $this->post(route('admin.contacts.execute-account-deletion', $contact), [
                ...$fields, 'editor_version' => ContactEditorVersion::for($contact->refresh()),
            ])->assertRedirect()->assertSessionHasErrors('confirm_delete');
            self::assertTrue($contact->fresh()->isProcessing());
            self::assertTrue((bool) $student->fresh()->active);
        }
    }

    public function test_staff_deletion_limit_is_shared_by_the_classic_route_and_filament(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $student = $this->user();
        $contact = $this->message($student, true);
        $page = Livewire::test(ViewContact::class, ['record' => $contact->id])->callAction('startProcessing');
        $fields = [
            'account_email' => 'other@example.test',
            'verification_note' => 'تحققت من ملكية الحساب',
            'confirm_identity' => true,
            'confirm_delete' => true,
        ];
        $url = route('admin.contacts.execute-account-deletion', $contact);
        $editorVersion = ContactEditorVersion::for($contact->refresh());
        for ($i = 0; $i < 3; $i++) {
            $this->post($url, [...$fields, 'editor_version' => $editorVersion])
                ->assertRedirect()->assertSessionHasErrors('account_email');
            $page->unmountAction()->callAction('deleteAccount', $fields)->assertHasActionErrors(['account_email']);
        }

        $fields['account_email'] = $student->email;
        $page->unmountAction()->callAction('deleteAccount', $fields)->assertStatus(429);
        $this->post($url, [...$fields, 'editor_version' => $editorVersion])->assertStatus(429);
        self::assertTrue($contact->fresh()->isProcessing());
        self::assertFalse($student->fresh()->trashed());

        $this->travel(61)->seconds();
        Livewire::test(ViewContact::class, ['record' => $contact->id])
            ->callAction('deleteAccount', $fields)->assertHasNoActionErrors();
        self::assertTrue(User::withTrashed()->findOrFail($student->id)->trashed());
    }

    public function test_search_and_read_filter_do_not_mark_messages_read_and_bookmarks_are_preserved(): void
    {
        $message = $this->message();
        $read = $this->message();
        $read->update(['read' => true]);
        Livewire::test(ListContacts::class)->searchTable($message->email)->assertCanSeeTableRecords([$message]);
        Livewire::test(ListContacts::class)->filterTable('read', true)->assertCanSeeTableRecords([$read])->assertCanNotSeeTableRecords([$message]);
        self::assertFalse($message->fresh()->read);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->get(route('admin.contacts.index'))->assertRedirect(ContactResource::getUrl());
        $this->get(route('admin.contacts.show', $message))->assertRedirect(ContactResource::getUrl('view', ['record' => $message->id]));
        auth('web')->user()->forceFill(['role' => 'moderator'])->save();
        Livewire::test(ListContacts::class)->assertForbidden();
        Livewire::test(ViewContact::class, ['record' => $message->id])->assertForbidden();
    }

    private function message(?User $user = null, bool $deletion = false): Contact
    {
        $user ??= $this->user();
        $contact = Contact::query()->create(['name' => 'طالب للتجربة', 'email' => $user->email, 'phone' => '201055550003',
            'message' => $deletion ? '[ACCOUNT_DELETION_REQUEST] أريد حذف الحساب' : 'رسالة عادية', 'read' => false]);
        if ($deletion) {
            $contact->forceFill(['request_type' => Contact::TYPE_ACCOUNT_DELETION, 'resolution_status' => Contact::RESOLUTION_PENDING])->save();
        }

        return $contact;
    }

    private function user(string $role = 'client'): User
    {
        return User::query()->forceCreate(['name_ar' => 'حساب تجربة', 'email' => Str::uuid().'@contact.test', 'role' => $role, 'active' => true]);
    }
}
