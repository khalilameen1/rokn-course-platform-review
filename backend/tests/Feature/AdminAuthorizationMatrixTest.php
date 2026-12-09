<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\AdminPermissionMatrix;
use App\Filament\Pages\AppSettings;
use App\Filament\Pages\CourseCatalogue;
use App\Filament\Resources\ClassificationResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\ProjectSubmissionResource;
use App\Filament\Resources\StudentResource;
use App\Filament\Resources\TeacherResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\RendersAdminPages;
use Tests\TestCase;

final class AdminAuthorizationMatrixTest extends TestCase
{
    use RefreshDatabase;
    use RendersAdminPages;

    public function test_moderator_permissions_are_an_explicit_fail_closed_allow_list(): void
    {
        $matrix = app(AdminPermissionMatrix::class);

        self::assertTrue($matrix->allows('moderator', 'admin.courses.index', 'GET'));
        self::assertTrue($matrix->allows('moderator', 'admin.courses.draft.start', 'POST'));
        self::assertTrue($matrix->allows('moderator', 'admin.courses.update', 'PATCH'));
        self::assertTrue($matrix->allows('moderator', 'admin.courses.sections.update', 'PATCH'));
        self::assertTrue($matrix->allows('moderator', 'admin.classifications.index', 'GET'));
        self::assertTrue($matrix->allows('moderator', 'admin.classifications.edit', 'GET'));
        self::assertTrue($matrix->allows('moderator', 'admin.classifications.update', 'PATCH'));
        self::assertTrue($matrix->allows('moderator', 'admin.classifications.store', 'POST'));
        self::assertFalse($matrix->allows('moderator', 'admin.classifications.destroy', 'DELETE'));
        self::assertTrue($matrix->allows('moderator', 'admin.admin_data', 'GET'));
        self::assertTrue($matrix->allows('moderator', 'admin.update_admin_data', 'POST'));

        self::assertTrue($matrix->allows('moderator', 'admin.project-submissions.reject', 'POST'));
        self::assertFalse($matrix->allows('moderator', 'admin.settings', 'GET'));
        self::assertFalse($matrix->allows('moderator', 'admin.payment-reconciliation-findings.index', 'GET'));
        self::assertFalse($matrix->allows('moderator', 'admin.payment-reconciliation-findings.resolve', 'PATCH'));
        self::assertFalse($matrix->allows('moderator', 'admin.payment-reconciliation-findings.ignore', 'PATCH'));
        self::assertFalse($matrix->allows('moderator', 'admin.payment-reconciliation-findings.reopen', 'PATCH'));
        self::assertFalse($matrix->allows('moderator', 'admin.future-route', 'GET'));
        self::assertFalse($matrix->allows('moderator', 'admin.project-submissions.future-action', 'POST'));
        self::assertFalse($matrix->allows('moderator', null, 'GET'));
        self::assertFalse($matrix->allows('client', 'admin.courses.index', 'GET'));

        self::assertTrue($matrix->allows('admin', 'admin.future-route', 'DELETE'));
        self::assertTrue($matrix->allowsCapability('admin', AdminPermissionMatrix::CONTENT_CURATION));
        self::assertTrue($matrix->allowsCapability('moderator', AdminPermissionMatrix::CONTENT_CURATION));
        self::assertFalse($matrix->allowsCapability('client', AdminPermissionMatrix::CONTENT_CURATION));
        self::assertFalse($matrix->allowsCapability('moderator', AdminPermissionMatrix::ACCOUNT_CREDENTIALS));
        self::assertFalse($matrix->allowsCapability('admin', 'unknown.capability'));
    }

    public function test_sensitive_routes_require_an_administrator_and_all_dashboard_routes_require_mfa(): void
    {
        $matrix = app(AdminPermissionMatrix::class);
        foreach ([
            'admin.settings',
            'admin.orders.index',
            'admin.courses.destroy',
            'admin.student-progress.index',
            'admin.users.index',
            'admin.product-operations.features.update',
            'admin.payment-reconciliation-findings.index',
            'admin.payment-reconciliation-findings.resolve',
            'admin.payment-reconciliation-findings.ignore',
            'admin.payment-reconciliation-findings.reopen',
            'admin.moderators.index',
            'admin.operating-costs.index',
            'admin.operating-costs.report',
            'admin.operating-costs.report.export',
            'admin.courses.commercial-report.export',
        ] as $name) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing expected route {$name}");
            self::assertContains('admin', $route->gatherMiddleware(), "{$name} must require dashboard authorization");
            self::assertContains('admin.mfa', $route->gatherMiddleware(), "{$name} must require admin MFA");
            foreach ($route->methods() as $method) {
                self::assertFalse($matrix->allows('moderator', $name, $method), "{$method} {$name} must deny the legacy moderator");
            }
        }

        $moderatorRoute = Route::getRoutes()->getByName('admin.courses.update');
        self::assertNotNull($moderatorRoute);
        self::assertNotContains('admin.only', $moderatorRoute->gatherMiddleware());
        self::assertContains('admin.mfa', $moderatorRoute->gatherMiddleware());

        $startDraftRoute = Route::getRoutes()->getByName('admin.courses.draft.start');
        self::assertNotNull($startDraftRoute);
        self::assertNotContains('admin.only', $startDraftRoute->gatherMiddleware());
        self::assertContains('admin.mfa', $startDraftRoute->gatherMiddleware());

        $contentReviewRoute = Route::getRoutes()->getByName('admin.project-submissions.index');
        self::assertNotNull($contentReviewRoute);
        self::assertNotContains('admin.only', $contentReviewRoute->gatherMiddleware());
        self::assertContains('admin.mfa', $contentReviewRoute->gatherMiddleware());
    }

    public function test_moderator_permissions_authorize_the_current_http_or_filament_workflow(): void
    {
        $matrix = app(AdminPermissionMatrix::class);

        $this->actingAs($this->dashboardUser('moderator'), 'web');
        $resourceActions = [
            'admin.classifications.store' => [ClassificationResource::class, 'create'],
            'admin.classifications.update' => [ClassificationResource::class, 'update'],
            'admin.teachers.store' => [TeacherResource::class, 'create'],
            'admin.teachers.update' => [TeacherResource::class, 'update'],
        ];
        foreach ($matrix->moderatorRules() as $name => $allowedMethods) {
            if (in_array($name, ['admin.project-submissions.pass', 'admin.project-submissions.reject'], true)) {
                self::assertTrue(ProjectSubmissionResource::allows(substr($name, strrpos($name, '.') + 1)), $name);

                continue;
            }
            if (isset($resourceActions[$name])) {
                [$resource, $action] = $resourceActions[$name];
                self::assertTrue($resource::getAuthorizationResponse($action)->allowed(), $name);

                continue;
            }
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Stale moderator permission: {$name}");
            $routeMethods = array_values(array_diff($route->methods(), ['HEAD']));

            foreach ($allowedMethods as $method) {
                self::assertContains($method, $routeMethods, "{$name} does not support {$method}");
            }
            self::assertNotContains(
                'admin.only',
                $route->gatherMiddleware(),
                "Contradictory moderator permission: {$name} is also administrator-only"
            );
        }
    }

    public function test_every_dashboard_route_uses_the_shared_dashboard_gate(): void
    {
        $mfaBootstrapRoutes = [
            'admin.mfa.setup',
            'admin.mfa.setup.confirm',
            'admin.mfa.challenge',
            'admin.mfa.challenge.verify',
        ];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = $route->getName();
            if (! is_string($name) || ! str_starts_with($name, 'admin.')) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            self::assertContains('admin', $middleware, "{$name} must require dashboard authentication");
            if (! in_array($name, $mfaBootstrapRoutes, true)) {
                self::assertContains('admin.mfa', $middleware, "{$name} must require dashboard MFA");
            }

            self::assertNotContains('admin.only', $middleware, "{$name} already uses the dashboard matrix");
            if (in_array($name, ['admin.feedback.message', 'admin.feedback.compensate'], true)) {
                self::assertSame(1, count(array_keys($middleware, 'admin.audit', true)));
            }
        }
    }

    public function test_moderator_navigation_does_not_render_administrator_only_links(): void
    {
        $html = $this->adminGet($this->dashboardUser('moderator'), route('admin.courses.create'))->assertOk()->getContent();
        $xpath = $this->dom($html);
        foreach (['course-catalogue', 'teachers', 'classifications', 'project-submissions'] as $slug) {
            self::assertGreaterThan(0, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.url('operations/'.$slug).'"]')->length, $slug);
        }
        foreach (['levels', 'paths', 'app-settings', 'orders', 'payment-findings', 'students', 'student-progress', 'feedback', 'contacts', 'operating-costs', 'notifications'] as $slug) {
            self::assertSame(0, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.url('operations/'.$slug).'"]')->length, $slug);
        }
    }

    public function test_administrator_navigation_normalizes_legacy_role_case(): void
    {
        $page = $this->adminGet($this->dashboardUser('Admin'), route('admin.courses.create'))->assertOk();
        $xpath = $this->dom($page->getContent());
        foreach ([CourseCatalogue::getUrl(), AppSettings::getUrl(), OrderResource::getUrl(), StudentResource::getUrl()] as $url) {
            self::assertGreaterThan(0, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.$url.'"]')->length, $url);
        }
    }
}
