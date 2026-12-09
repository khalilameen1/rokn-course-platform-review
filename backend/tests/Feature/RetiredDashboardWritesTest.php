<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminMfa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class RetiredDashboardWritesTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_entity_urls_cannot_write_even_for_an_administrator(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        foreach (['teachers', 'moderators', 'users', 'paths', 'levels', 'operating-costs', 'coupons'] as $entity) {
            foreach (['store', 'update', 'destroy'] as $action) {
                self::assertFalse(Route::has('admin.'.$entity.'.'.$action));
            }
            $this->post('/dashboard/'.$entity, ['name_ar' => 'Rejected legacy write'])->assertStatus(405);
        }
        foreach (['teachers.deactive', 'moderators.mfa-reset', 'users.notes.store', 'users.notes.delete',
            'users.deactive', 'users.reset-device', 'operating-costs.exchange-rate'] as $action) {
            self::assertFalse(Route::has('admin.'.$action));
        }
        self::assertDatabaseCount('levels', 0);
    }
    public function test_settings_and_staff_profile_writes_use_only_native_forms(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        foreach (['settings.update', 'settings.test-bunny', 'settings.bunny-cleanup.approve',
            'settings.bunny-cleanup.approve-batch', 'update_admin_data'] as $name) {
            self::assertFalse(Route::has('admin.'.$name));
        }
        $this->post('/dashboard/settings')->assertStatus(405);
        foreach (['settings/test-bunny', 'settings/bunny-cleanup/1/approve',
            'settings/bunny-cleanup/approve-batch', 'update_admin_data'] as $path) {
            $this->post('/dashboard/'.$path)->assertNotFound();
        }
        self::assertDatabaseCount('settings', 0);
    }

    public function test_support_cases_have_no_parallel_http_mutations(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        foreach (['update', 'message', 'compensate'] as $action) {
            self::assertFalse(Route::has('admin.feedback.'.$action));
        }
        $this->patch('/dashboard/feedback/1')->assertStatus(405);
        $this->post('/dashboard/feedback/1/messages')->assertNotFound();
        $this->post('/dashboard/feedback/1/compensate')->assertNotFound();
    }

    public function test_contact_writes_are_unavailable_outside_native_actions(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        foreach (['processing', 'read', 'close-deletion-request', 'execute-account-deletion', 'destroy'] as $action) {
            self::assertFalse(Route::has('admin.contacts.'.$action));
        }
        $this->delete('/dashboard/contacts/1')->assertStatus(405);
        foreach (['processing', 'read', 'close-deletion-request', 'execute-account-deletion'] as $action) {
            $this->post('/dashboard/contacts/1/'.$action)->assertNotFound();
        }
    }

    public function test_operation_decisions_use_only_native_actions(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        foreach (['features.update', 'outbox.retry', 'outbox.skip', 'failed-jobs.acknowledge'] as $name) {
            self::assertFalse(Route::has('admin.product-operations.'.$name));
        }
        foreach (['features/checkout', 'outbox/1/retry', 'outbox/1/skip', 'failed-jobs/1/acknowledge'] as $path) {
            $this->post('/dashboard/product-operations/'.$path)->assertNotFound();
        }
    }

    public function test_session_termination_has_no_parallel_write_routes(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        self::assertFalse(Route::has('admin.user-sessions.destroy'));
        self::assertFalse(Route::has('admin.playback-operations.terminate-stale'));
        $id = '00000000-0000-4000-8000-000000000001';
        $this->delete('/dashboard/user-sessions/'.$id)->assertNotFound();
        $this->post('/dashboard/product-operations/playback/'.$id.'/terminate-stale')->assertNotFound();
    }

    public function test_financial_reviews_have_no_parallel_http_transition(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        foreach (['resolve', 'ignore', 'reopen'] as $action) {
            self::assertFalse(Route::has('admin.payment-reconciliation-findings.'.$action));
            $this->patch('/dashboard/payment-reconciliation/findings/1/'.$action)->assertNotFound();
        }
    }

    public function test_artwork_writes_use_the_native_form_and_receipt(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        self::assertFalse(Route::has('admin.design-settings.store'));
        $this->post('/dashboard/design-settings')->assertStatus(405);
    }

    public function test_media_probes_have_no_parallel_http_entry(): void
    {
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['role' => 'admin', 'active' => true]), 'web');
        self::assertFalse(Route::has('admin.media-health.probe'));
        self::assertFalse(Route::has('admin.courses.media-health.probe'));
        $this->post('/dashboard/media-health/1/probe')->assertNotFound();
        $this->post('/dashboard/courses/1/media-health/probe')->assertNotFound();
    }

}
