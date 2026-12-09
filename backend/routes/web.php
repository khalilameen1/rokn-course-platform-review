<?php

use App\Http\Controllers\AccountDeletionRequestController;
use App\Http\Controllers\Admin\StaffEmailChangeController;
use App\Http\Controllers\API\PaymentController;
use App\Http\Controllers\AppAssociationController;
use App\Http\Controllers\AppLinkFallbackController;
use App\Http\Controllers\CourseAttachmentDownloadController;
use App\Http\Controllers\CourseBrowserPaymentController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LandingPageController;
use App\Http\Controllers\PaymentEvidenceController;
use App\Http\Controllers\PortfolioReportController;
use App\Http\Controllers\PreviewAppDownloadController;
use App\Http\Controllers\PublicCertificateController;
use App\Http\Controllers\PublicPortfolioController;
use App\Http\Controllers\PublicPortfolioMediaController;
use App\Http\Controllers\StaticPageController;
use App\Http\Middleware\ApplyLocale;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/.well-known/assetlinks.json', [AppAssociationController::class, 'android'])
    ->name('app-association.android');
Route::get('/.well-known/apple-app-site-association', [AppAssociationController::class, 'apple'])
    ->name('app-association.apple');
Route::get('/apple-app-site-association', [AppAssociationController::class, 'apple'])
    ->name('app-association.apple.root');

Route::get('/', [LandingPageController::class, 'index'])->name('landing');
Route::get('/course-payment/{checkoutId}', CourseBrowserPaymentController::class)
    ->whereUuid('checkoutId')
    ->middleware(['signed', 'recovery.write', 'throttle:60,1'])
    ->name('course-payment.show');
Route::get('/course-attachments/{course}/{pdf}', CourseAttachmentDownloadController::class)
    ->whereNumber(['course', 'pdf'])
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->name('course-attachment.download');
Route::get('/downloads/rokn-preview.apk', PreviewAppDownloadController::class)
    ->name('app-download.preview');
// Kashier can still return a payment issued before standalone top-ups closed.
Route::get('/recharge/callback', [PaymentController::class, 'callback'])
    ->middleware(['recovery.write', 'throttle:kashier-callback']);
Route::get('/saved', AppLinkFallbackController::class);
Route::get('/profile/{tab}', AppLinkFallbackController::class)
    ->whereIn('tab', ['saved', 'certificates', 'portfolio']);
Route::get('/profile', AppLinkFallbackController::class)
    ->name('app-link.profile-fallback');
Route::get('/wallet', AppLinkFallbackController::class)
    ->name('app-link.wallet-fallback');
Route::get('/support/open/{ticket}', \App\Http\Controllers\SupportConversationController::class)
    ->where('ticket', '[A-Za-z0-9]{64}')->middleware('throttle:120,1')->name('support.conversation');
Route::get('/support/{case}', AppLinkFallbackController::class)
    ->where('case', '[0-9A-HJKMNP-TV-Z]{26}')
    ->name('app-link.support-fallback');
foreach (['course', 'courses'] as $coursePrefix) {
    Route::get("/{$coursePrefix}/{course}", AppLinkFallbackController::class)
        ->whereNumber('course');
    Route::get("/{$coursePrefix}/{course}/watch/{reel?}", AppLinkFallbackController::class)
        ->whereNumber('course')
        ->whereNumber('reel');
    Route::get("/{$coursePrefix}/{course}/project/{project}", AppLinkFallbackController::class)
        ->whereNumber('course')->whereNumber('project');
    Route::get("/{$coursePrefix}/{course}/lesson/{lesson}", AppLinkFallbackController::class)
        ->whereNumber('course')
        ->whereNumber('lesson');
}
Route::get('/about', [StaticPageController::class, 'about'])->name('about');
Route::get('/contact', [StaticPageController::class, 'contact'])->name('contact');
Route::get('/privacy-policy', [StaticPageController::class, 'privacy'])->name('privacy');
Route::get('/terms', [StaticPageController::class, 'terms'])->name('terms');
Route::get('/returns-policy', [StaticPageController::class, 'returnsPolicy'])->name('returns-policy');
Route::get('/account-deletion', [AccountDeletionRequestController::class, 'show'])
    ->name('account-deletion.show');
Route::post('/account-deletion', [AccountDeletionRequestController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('account-deletion.store');

Route::get('/payment-evidence/{order}', [PaymentEvidenceController::class, 'show'])
    ->whereNumber('order')
    ->middleware(['signed', 'throttle:60,1'])
    ->name('payment.evidence');

Route::get('/c/{publicId}', [PublicCertificateController::class, 'show'])
    ->whereUuid('publicId')
    ->middleware('throttle:60,1')
    ->name('certificate.public');
Route::withoutMiddleware([
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    VerifyCsrfToken::class,
    ApplyLocale::class,
])->group(function (): void {
    Route::get('/c/{publicId}/artifact', [PublicCertificateController::class, 'artifact'])
        ->whereUuid('publicId')
        ->middleware('throttle:60,1')
        ->name('certificate.artifact');
    Route::get('/c/{publicId}/download', [PublicCertificateController::class, 'download'])
        ->whereUuid('publicId')
        ->middleware('throttle:30,1')
        ->name('certificate.download');
});
Route::get('/@{slug}/media/{mediaId}', [PublicPortfolioMediaController::class, 'portfolio'])
    ->where('slug', '[a-z0-9-]+')
    ->whereUuid('mediaId')
    ->middleware('throttle:240,1')
    // Public approval checks and link previews require no browser session.
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        VerifyCsrfToken::class,
        ApplyLocale::class,
    ])
    ->name('portfolio.media');
Route::get('/@{slug}/p/{projectId}', [PublicPortfolioController::class, 'project'])
    ->where('slug', '[a-z0-9-]+')
    ->whereUuid('projectId')
    ->middleware('throttle:60,1')
    ->name('portfolio.project');
Route::get('/@{slug}', [PublicPortfolioController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->middleware('throttle:60,1')
    ->name('portfolio.public');
Route::post('/@{slug}/report', [PortfolioReportController::class, 'store'])
    ->where('slug', '[a-z0-9-]+')
    ->middleware('throttle:5,1')
    ->name('portfolio.report');
Route::group([
    'prefix' => 'dashboard/mfa',
    'namespace' => 'Admin',
    'as' => 'admin.mfa.',
    'middleware' => ['admin', \Filament\Http\Middleware\SetUpPanel::class.':operations'],
], function () {
    Route::get('setup', 'MfaController@setup')->name('setup');
    Route::post('setup', 'MfaController@confirmSetup')
        ->middleware('throttle:admin-mfa')->name('setup.confirm');
    Route::get('challenge', 'MfaController@challenge')->name('challenge');
    Route::post('challenge', 'MfaController@verifyChallenge')
        ->middleware('throttle:admin-mfa')->name('challenge.verify');
    Route::get('backup-codes', 'MfaController@backupCodes')
        ->middleware('admin.mfa')->name('backup-codes');
});

Route::group(['prefix' => 'dashboard', 'namespace' => 'Admin', 'as' => 'admin.', 'middleware' => ['admin', 'admin.mfa', 'admin.audit', \Filament\Http\Middleware\SetUpPanel::class.':operations']], function () {
    Route::get('/', 'HomeController@index')->name('dashboard');
    Route::get('product-operations', 'ProductOperationsController@index')->name('product-operations.index');
    Route::get('product-analytics', 'ProductAnalyticsController@index')->name('product-analytics.index');
    Route::post('product-operations/features/{feature}', 'ProductOperationsController@updateFeature')
        ->whereIn('feature', array_keys(config('product_features.definitions')))->name('product-operations.features.update');
    Route::post('product-operations/outbox/{outboxEvent}/retry', 'ProductOperationsController@retryOutbox')
        ->whereNumber('outboxEvent')->name('product-operations.outbox.retry');
    Route::post('product-operations/outbox/{outboxEvent}/skip', 'ProductOperationsController@skipOutbox')
        ->whereNumber('outboxEvent')->name('product-operations.outbox.skip');
    Route::post('product-operations/failed-jobs/{failedJob}/acknowledge', 'ProductOperationsController@acknowledgeFailedJob')
        ->whereNumber('failedJob')->name('product-operations.failed-jobs.acknowledge');
    Route::get('product-operations/playback', 'PlaybackOperationsController@index')->name('playback-operations.index');
    Route::post('product-operations/playback/{playbackSession}/terminate-stale', 'PlaybackOperationsController@terminateStale')
        ->whereUuid('playbackSession')->name('playback-operations.terminate-stale');
    Route::post('media-health/{lesson}/probe', 'MediaHealthController@probe')->name('media-health.probe');
    Route::get('audit-log', 'AuditLogController@index')->name('audit-log.index');
    Route::get('user-sessions', 'UserSessionController@index')->name('user-sessions.index');
    Route::delete('user-sessions/{sessionId}', 'UserSessionController@destroy')
        ->whereUuid('sessionId')->name('user-sessions.destroy');
    Route::get('feedback/export', 'FeedbackController@export')->name('feedback.export');
    Route::get('users/{user}/portfolio-preview', 'PortfolioPreviewController@show')
        ->whereNumber('user')->name('portfolio-preview.show');
    Route::get('users/{user}/portfolio-preview/media/{mediaId}', 'PortfolioPreviewController@media')
        ->whereNumber('user')->whereUuid('mediaId')->middleware('throttle:240,1')->name('portfolio-preview.media');
    Route::get('feedback', 'FeedbackController@index')->name('feedback.index');
    Route::get('feedback/{feedback}', 'FeedbackController@show')->name('feedback.show');
    Route::patch('feedback/{feedback}', 'FeedbackController@update')->name('feedback.update');
    Route::post('feedback/{feedback}/messages', 'FeedbackController@message')->name('feedback.message');
    Route::post('feedback/{feedback}/compensate', 'FeedbackController@compensate')->name('feedback.compensate');
    Route::get('feedback/{feedback}/attachments/{attachment}', 'FeedbackController@attachment')->name('feedback.attachment');
    // Support cases are closed, never deleted; retention prunes them.
    // The former urgent-tasks pages duplicated the orders pending filter and
    // the students inactive filter and were linked from nowhere.

    // Moderators own course authoring and commercial plan configuration.
    // Deleting a commercial shell remains administrator-only.
    Route::get('courses/{course}/commercial-report.csv', 'CourseController@exportCommercialReport')->name('courses.commercial-report.export');
    Route::post('courses/{courseId}/restore', 'CourseController@restore')
        ->whereNumber('courseId')->name('courses.restore');
    Route::resource('courses', 'CourseController')->only(['create', 'store']);
    Route::post('courses/{course}/authoring-draft', 'CourseController@startDraft')
        ->name('courses.draft.start');
    Route::resource('courses', 'CourseController')
        ->only(['edit', 'update'])->middleware('course.draft');
    Route::resource('courses', 'CourseController')
        ->only(['destroy']);
    Route::get('courses', [\App\Filament\Pages\CourseCatalogue::class, '__invoke'])->name('courses.index');
    Route::resource('courses', 'CourseController')->only(['show']);
    // Preview is a read. A published course without an active working copy
    // must not acquire a cloned draft merely because a moderator opened it.
    Route::get('courses/{course}/student-preview', 'CourseController@studentPreview')
        ->name('courses.student-preview');
    Route::get('courses/{course}/certificate-preview', 'CourseCertificatePreviewController')
        ->middleware('throttle:30,1')
        ->name('courses.certificate-preview');
    Route::post('courses/{course}/media-health/probe', 'MediaHealthController@probeCourse')
        ->middleware('course.draft')->name('courses.media-health.probe');

    // Course Sections routes
    Route::post('courses/{course}/sections/reorder', 'CourseSectionController@reorder')->middleware('course.draft')->name('courses.sections.reorder');
    Route::post('courses/{course}/sections/video-uploads', 'CourseSectionVideoUploadController@store')
        // One authenticated moderator can prepare a short course in a single
        // sitting. This still caps remote allocations while allowing the
        // common 15-reel authoring batch to proceed without an artificial stop.
        ->middleware(['course.draft', 'throttle:30,1'])->name('courses.sections.video-uploads.store');
    Route::post('courses/{course}/sections/video-uploads/renew', 'CourseSectionVideoUploadController@renew')
        ->middleware(['course.draft', 'throttle:60,1'])->name('courses.sections.video-uploads.renew');
    Route::get('courses/{course}/sections/create-intents/{intent}', 'CourseSectionController@createIntentReceipt')
        ->whereUuid('intent')->name('courses.sections.create-intents.show');
    Route::resource('courses.sections', 'CourseSectionController')->except(['index', 'show'])->middleware('course.draft');

    // Course Modules routes
    Route::post('courses/{course}/modules/reorder', 'CourseModuleController@reorder')->middleware('course.draft')->name('courses.modules.reorder');
    Route::resource('courses.modules', 'CourseModuleController')->except(['index', 'show'])->middleware('course.draft');
    // Course PDFs routes
    Route::get('courses/{course}/pdfs/create-intents/{intent}', 'CoursePdfController@createIntentReceipt')
        ->whereUuid('intent')->name('courses.pdfs.create-intents.show');
    Route::post('courses/{course}/pdfs/reorder', 'CoursePdfController@reorder')->middleware('course.draft')->name('courses.pdfs.reorder');
    Route::post('courses/{course}/pdfs/{pdf}/toggle-status', 'CoursePdfController@toggleStatus')->middleware('course.draft')->name('courses.pdfs.toggle-status');
    Route::get('courses/{course}/pdfs/{pdf}/preview', 'CoursePdfController@preview')->name('courses.pdfs.preview');
    Route::resource('courses.pdfs', 'CoursePdfController')->except(['show'])->middleware('course.draft');

    // App Versions routes
    Route::resource('app-versions', 'AppVersionController')->only(['index', 'create', 'edit']);

    // Design Settings
    Route::resource('design-settings', 'DesignSettingController')
        ->only(['index', 'store']);

    Route::post('contacts/{contact}/processing', 'ContactsController@markProcessing')->name('contacts.processing');
    Route::post('contacts/{contact}/read', 'ContactsController@markRead')->name('contacts.read');
    Route::post('contacts/{contact}/close-deletion-request', 'ContactsController@closeDeletionRequest')
        ->name('contacts.close-deletion-request');
    Route::post('contacts/{contact}/execute-account-deletion', 'ContactsController@executeAccountDeletion')
        ->middleware('throttle:admin-account-deletion')
        ->name('contacts.execute-account-deletion');
    Route::resource('contacts', 'ContactsController', ['only' => ['index', 'show']]);
    Route::delete('contacts/{contact}', 'ContactsController@destroy')->name('contacts.destroy');

    Route::resource('admin_notifications', 'AdminNotificationsController')
        ->only(['index', 'create', 'edit']);
    // Legacy categories and grades are not editable here: no course editor
    // field, learner screen or routed category API reads them any more.
    Route::resource('coupons', 'CouponController')->except(['show']);

    // Course Codes Management
    Route::get('course-codes/export-pdf', 'CourseCodeController@exportToPdf')->name('course-codes.export-pdf');
    Route::get('course-codes/export', 'CourseCodeController@export')->name('course-codes.export');
    Route::resource('course-codes', 'CourseCodeController')->only(['index', 'create', 'show', 'edit']);

    Route::name('admin_data')->get('admin_data', 'SettingsController@adminData');
    Route::match(['GET', 'POST'], 'account-email', StaffEmailChangeController::class)
        ->middleware(['signed', 'throttle:10,1'])->name('account-email');
    Route::name('update_admin_data')->post('update_admin_data', 'SettingsController@updateAdminData');

    // Teacher routes
    Route::resource('teachers', 'TeacherController')->except(['destroy']);
    Route::resource('teachers', 'TeacherController')->only(['destroy']);
    Route::patch('teachers/{teacher}/status', 'TeacherController@deactive')->name('teachers.deactive');
    Route::resource('moderators', 'ModeratorController')
        ->only(['index', 'create', 'store', 'edit', 'update']);
    Route::post('moderators/{moderator}/mfa-reset', 'ModeratorController@resetMfa')
        ->whereNumber('moderator')
        ->middleware('throttle:6,1')
        ->name('moderators.mfa-reset');

    // User notes routes
    Route::name('users.notes.store')->post('users/{user}/notes', 'UsersController@storeNote');
    Route::name('users.notes.delete')->delete('notes/{note}', 'UsersController@deleteNote');

    // Account deletion is irreversible and must only be executed from the
    // verified deletion-request workflow in ContactsController. Exposing the
    // resource destroy action would bypass its identity checks and resolution
    // evidence even though the dashboard does not render a delete button.
    Route::get('users/export', 'UsersController@export')
        ->middleware('throttle:admin-bulk')->name('users.export');
    Route::resource('users', 'UsersController')->except(['destroy']);
    Route::resource('packages', 'PackageController')->only(['index', 'show', 'create', 'edit']);
    // Home rows are editorial content. Moderators can arrange and rename
    // them, while physical taxonomy deletion remains owner-only.
    Route::resource('classifications', 'ClassificationController')->only(['index', 'create', 'edit']);
    Route::resource('paths', 'PathController')
        ->only(['create', 'store', 'edit', 'update', 'destroy']);
    Route::resource('paths', 'PathController')->only(['index']);
    // Moderators may use the shared level catalogue while authoring courses,
    // but changing the platform-wide learner progression ladder is an
    // administrator decision. Keep the reference list readable without
    // granting create, rename, reorder or delete access.
    Route::resource('levels', 'LevelController')
        ->only(['create', 'store', 'edit', 'update', 'destroy']);
    Route::resource('levels', 'LevelController')->only(['index']);
    Route::resource('coin-earning-methods', 'CoinEarningMethodController')
        ->only(['index', 'create', 'edit']);
    Route::name('users.deactive')->patch('users/{user}/status', 'UsersController@deactive');
    Route::name('users.reset-device')->post('users/{user}/reset-device', 'UsersController@resetDevice');

    /* ====== Student Progress ======= */
    Route::name('student-progress.index')->get('student-progress', 'StudentProgressController@index');
    Route::name('student-progress.show')->get('student-progress/{user}', 'StudentProgressController@show');

    /* ====== Project Submissions ======= */
    Route::get('project-submissions', 'ProjectSubmissionController@index')->name('project-submissions.index');
    Route::get('project-submissions/{projectSubmission}', 'ProjectSubmissionController@show')->name('project-submissions.show');
    Route::get('project-submissions/{projectSubmission}/download', 'ProjectSubmissionController@download')->name('project-submissions.download');
    Route::get('project-submissions/{projectSubmission}/attachments/{attachment}/download', 'ProjectSubmissionController@downloadAttachment')->name('project-submissions.attachments.download');

    /* ====== Orders ======= */
    Route::get('orders/export', 'OrdersController@export')
        ->middleware('throttle:admin-bulk')->name('orders.export');
    Route::resource('orders', 'OrdersController', ['only' => ['index', 'show']]);
    /* ====== Payment Reconciliation Review ======= */
    Route::get('payment-reconciliation/findings', 'PaymentReconciliationFindingController@index')->name('payment-reconciliation-findings.index');
    Route::patch('payment-reconciliation/findings/{paymentReconciliationFinding}/resolve', 'PaymentReconciliationFindingController@resolve')
        ->whereNumber('paymentReconciliationFinding')
        ->name('payment-reconciliation-findings.resolve');
    Route::patch('payment-reconciliation/findings/{paymentReconciliationFinding}/ignore', 'PaymentReconciliationFindingController@ignore')
        ->whereNumber('paymentReconciliationFinding')
        ->name('payment-reconciliation-findings.ignore');
    Route::patch('payment-reconciliation/findings/{paymentReconciliationFinding}/reopen', 'PaymentReconciliationFindingController@reopen')
        ->whereNumber('paymentReconciliationFinding')
        ->name('payment-reconciliation-findings.reopen');

    Route::get('operating-costs-report', 'OperatingCostPoolController@report')->name('operating-costs.report');
    Route::get('operating-costs-report.csv', 'OperatingCostPoolController@exportReport')->name('operating-costs.report.export');
    Route::resource('operating-costs', 'OperatingCostPoolController')
        ->only(['index', 'store', 'update', 'destroy'])
        ->parameters(['operating-costs' => 'operatingCost']);
    Route::post('operating-costs-exchange-rate', 'OperatingCostPoolController@updateExchangeRate')->name('operating-costs.exchange-rate');

    /* ====== Settings ======= */
    Route::get('/settings', 'SettingsController@index')->name('settings');
    Route::post('/settings', 'SettingsController@update')->name('settings.update');
    Route::post('/settings/test-bunny', 'SettingsController@testBunnyConnection')->name('settings.test-bunny');
    Route::post('/settings/bunny-cleanup/{candidate}/approve', 'SettingsController@approveBunnyCleanup')->name('settings.bunny-cleanup.approve');
    Route::post('/settings/bunny-cleanup/approve-batch', 'SettingsController@approveBunnyCleanupBatch')
        ->middleware('throttle:admin-bulk')->name('settings.bunny-cleanup.approve-batch');
    /* ====== About ======= */
    Route::name('privacy')->get('privacy', 'AboutsController@privacy');
    Route::name('policy')->get('policy', 'AboutsController@policy');
    Route::name('about')->get('about', 'AboutsController@about');
    /* ====== Send Notification ======= */
    Route::resource('notifications', 'NotificationsController', ['only' => ['index', 'create']]);

});
// Learners authenticate through the mobile social-auth contract. The web
// guard exists only for administrator and moderator accounts provisioned by
// an administrator, so public password registration must never be routable.
Auth::routes(['register' => false, 'verify' => false]);

Route::get('/home', [HomeController::class, 'index'])->name('home');

/*
|--------------------------------------------------------------------------
| Kashier Payment Web Routes
|--------------------------------------------------------------------------
| These are web routes (not API) so Kashier can redirect the browser here
| and we can render an HTML result page for the mobile WebView.
| The webhook route is excluded from CSRF in VerifyCsrfToken.php.
*/
Route::get('/payment/callback', [PaymentController::class, 'callback'])
    ->middleware(['recovery.write', 'throttle:kashier-callback'])
    ->name('payment.callback');

Route::post('/payment/webhook', [PaymentController::class, 'webhook'])
    ->middleware(['recovery.write', 'throttle:kashier-webhook'])
    ->name('payment.webhook');
