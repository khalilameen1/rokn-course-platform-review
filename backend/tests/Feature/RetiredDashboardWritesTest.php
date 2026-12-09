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
}
