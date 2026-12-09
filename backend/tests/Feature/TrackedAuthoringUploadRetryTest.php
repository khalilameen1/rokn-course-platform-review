<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminMfa;
use App\Jobs\DeleteAccountFile;
use App\Models\AccountFileDeletion;
use App\Models\Coupon;
use App\Models\Level;
use App\Models\User;
use App\Services\StoredFileReferenceService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use App\Filament\Resources\CouponResource;
use App\Services\AdminAuthoringCreateIntentService;
use App\Services\AdminCouponAuthoringService;
use App\Services\AdminLevelAuthoringService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TrackedAuthoringUploadRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('public');
        $admin = new User;
        $admin->forceFill([
            'name_ar' => 'مدير', 'email' => 'upload-retry-admin@example.test',
            'role' => 'admin', 'active' => true,
        ])->save();
        $this->actingAs($admin, 'web');
        $this->app['request']->setUserResolver(fn () => auth('web')->user());
        $this->withoutMiddleware(RequireAdminMfa::class);
    }

    #[DataProvider('authoringRoutes')]
    public function test_retry_after_owner_write_failure_survives_old_cleanup(string $kind): void
    {
        $payload = $this->payload($kind);
        $fixture = $this->image();
        $table = $kind === 'levels' ? 'levels' : 'photos';
        DB::statement("CREATE TRIGGER reject_owned_upload BEFORE INSERT ON {$table}
            BEGIN SELECT RAISE(ABORT, 'owner write unavailable'); END");
        try {
            $this->assertCreateFailure($kind, $payload, $fixture);
        } finally {
            DB::statement('DROP TRIGGER reject_owned_upload');
        }
        self::assertSame('failed', DB::table('admin_authoring_create_intents')->value('status'));
        self::assertSame(0, DB::table('photos')->count());
        $cleanup = AccountFileDeletion::query()->sole();
        $path = (string) $cleanup->path;
        $disk = Storage::disk('public');
        $disk->assertExists($path);
        $observedDisk = \Mockery::mock($disk);
        $observedDisk->shouldReceive('delete')->once()->with($path)
            ->andReturnUsing(function () use ($kind, $payload, $fixture, $disk, $path): bool {
                // The worker checked references; the same creation receipt
                // now commits before the old storage deletion completes.
                $this->createImage($kind, $payload, $fixture);

                return $disk->delete($path);
            });
        Storage::set('public', $observedDisk);
        try {
            (new DeleteAccountFile((int) $cleanup->id))->handle(app(StoredFileReferenceService::class));
        } finally {
            Storage::set('public', $disk);
        }
        $owner = $this->owner($kind, $payload['authoring_request_id']);
        $photo = $owner->allPhotos()->sole();
        $disk->assertExists($photo->path);
        self::assertSame(file_get_contents($fixture->getPathname()), $disk->get($photo->path));
        self::assertNotSame($path, $photo->path);
        $disk->assertMissing($path);
        $this->assertAcceptedReplay($kind, $payload, $fixture, $photo->path);
    }

    #[DataProvider('photoPathFormats')]
    public function test_legacy_photo_committed_before_receipt_is_reused_by_same_intent(bool $legacyPath): void
    {
        $payload = $this->payload('coupons');
        $fixture = $this->image();
        // Simulate an interrupted create from the former checkpoint workflow.
        // New creates commit the owner/photo/receipt atomically instead.
        $legacyOwner = Coupon::query()->create($payload);
        $legacyOwner->storeImage($fixture, 'coupons', 'featured',
            'admin-coupon|'.$payload['authoring_request_id'].'|'.hash_file('sha256', $fixture->getRealPath()));
        DB::statement("CREATE TRIGGER reject_upload_receipt BEFORE UPDATE ON admin_authoring_create_intents
            WHEN NEW.status = 'completed' BEGIN SELECT RAISE(ABORT, 'receipt write unavailable'); END");
        try {
            $this->assertCreateFailure('coupons', $payload, $fixture);
        } finally {
            DB::statement('DROP TRIGGER reject_upload_receipt');
        }
        $owner = $this->owner('coupons', $payload['authoring_request_id']);
        $path = $owner->allPhotos()->sole()->path;
        if ($legacyPath) {
            $legacy = 'coupons/'.basename($path);
            if ($legacy !== $path) {
                self::assertTrue(Storage::disk('public')->move($path, $legacy));
                $owner->allPhotos()->sole()->update(['path' => $legacy]);
                $path = $legacy;
            }
        }
        self::assertSame('failed', DB::table('admin_authoring_create_intents')->value('status'));
        $this->createImage('coupons', $payload, $fixture);
        self::assertSame($path, $owner->fresh()->allPhotos()->sole()->path);
        self::assertSame(1, AccountFileDeletion::query()->count());
        $this->assertAcceptedReplay('coupons', $payload, $fixture, $path);
    }

    public function test_new_coupon_receipt_failure_rolls_back_its_owner_and_photo_then_retries_safely(): void
    {
        $payload = $this->payload('coupons');
        $fixture = $this->image();
        DB::statement("CREATE TRIGGER reject_coupon_receipt BEFORE UPDATE ON admin_authoring_create_intents
            WHEN NEW.status = 'completed' BEGIN SELECT RAISE(ABORT, 'receipt write unavailable'); END");
        try {
            $this->assertCreateFailure('coupons', $payload, $fixture);
        } finally {
            DB::statement('DROP TRIGGER reject_coupon_receipt');
        }
        self::assertSame(0, Coupon::withTrashed()->count());
        self::assertSame(0, DB::table('photos')->count());
        $receipt = DB::table('admin_authoring_create_intents')->sole();
        self::assertSame('failed', $receipt->status);
        self::assertNull($receipt->resource_id);
        $orphan = AccountFileDeletion::query()->sole();
        (new DeleteAccountFile((int) $orphan->id))->handle(app(StoredFileReferenceService::class));
        Storage::disk('public')->assertMissing($orphan->path);

        $this->createImage('coupons', $payload, $fixture);
        $path = $this->owner('coupons', $payload['authoring_request_id'])->allPhotos()->sole()->path;
        self::assertNotSame($orphan->path, $path);
        $this->assertAcceptedReplay('coupons', $payload, $fixture, $path);
    }

    public function test_owned_photo_reuse_is_scoped_to_owner_type_and_directory(): void
    {
        $payload = $this->payload('coupons');
        $fixture = $this->image();
        $this->createImage('coupons', $payload, $fixture);
        $owner = $this->owner('coupons', $payload['authoring_request_id']);
        $featured = $owner->allPhotos()->sole();
        $identity = 'admin-coupon|'.$payload['authoring_request_id'].'|'.hash_file('sha256', $fixture->getRealPath());
        self::assertSame($featured->id, $owner->storeImage($fixture, 'coupons', 'featured', $identity)->id);

        $gallery = $owner->storeImage($fixture, 'coupons', 'gallery', $identity);
        self::assertNotSame($featured->path, $gallery->path);
        self::assertSame(basename($featured->path), basename($gallery->path));
        self::assertSame('gallery', $gallery->type);

        $second = Coupon::create([...$this->payload('coupons'), 'code' => 'SECOND-OWNER']);
        $otherOwner = $second->storeImage($fixture, 'coupons', 'featured', $identity);
        self::assertNotSame($featured->path, $otherOwner->path);
        self::assertSame(basename($featured->path), basename($otherOwner->path));
        self::assertSame($second->id, $otherOwner->photoable_id);

        $otherDirectory = $owner->storeImage($fixture, 'other-coupons', 'featured', $identity);
        self::assertStringStartsWith('other-coupons/', $otherDirectory->path);
        self::assertNotSame($featured->path, $otherDirectory->path);
        self::assertSame(4, AccountFileDeletion::query()->count());
        self::assertSame(3, $owner->allPhotos()->count());
        self::assertSame(1, $second->allPhotos()->count());
        foreach ([$featured, $gallery, $otherOwner, $otherDirectory] as $photo) {
            Storage::disk('public')->assertExists($photo->path);
        }
        Http::assertNothingSent();
    }

    public static function photoPathFormats(): array
    {
        return ['current attempt path' => [false], 'legacy flat path' => [true]];
    }

    public static function authoringRoutes(): array
    {
        // Levels stage the upload before writing the owner row, the same path
        // the removed legacy category editor exercised here.
        return ['service-staged upload' => ['levels'], 'HasPhoto upload' => ['coupons']];
    }

    private function assertAcceptedReplay(string $kind, array $payload, UploadedFile $fixture, string $path): void
    {
        $disk = Storage::disk('public');
        $readOnlyDisk = \Mockery::mock($disk);
        $readOnlyDisk->shouldNotReceive('putFileAs');
        Storage::set('public', $readOnlyDisk);
        try {
            $this->createImage($kind, $payload, $fixture);
        } finally {
            Storage::set('public', $disk);
        }
        self::assertSame($path, $this->owner($kind, $payload['authoring_request_id'])->allPhotos()->sole()->path);
        self::assertSame([$path], $disk->allFiles($kind));
        self::assertSame('completed', DB::table('admin_authoring_create_intents')->value('status'));
        $this->assertConflictingReplay($kind, [...$payload, 'name_ar' => 'بيانات مختلفة'], $fixture);
        $changedImage = UploadedFile::fake()->createWithContent('image.png', file_get_contents($fixture->getPathname()).'different image');
        $this->assertConflictingReplay($kind, $payload, $changedImage);
        self::assertSame(1, DB::table($kind)->where('authoring_request_id', $payload['authoring_request_id'])->count());
        Http::assertNothingSent();
    }

    private function owner(string $kind, string $intentId): Level|Coupon
    {
        $class = $kind === 'levels' ? Level::class : Coupon::class;

        return $class::query()->where('authoring_request_id', $intentId)->sole();
    }

    private function createImage(string $kind, array $payload, UploadedFile $fixture): Level|Coupon
    {
        $image = new UploadedFile($fixture->getPathname(), 'image.png', 'image/png', null, true);
        $data = [...$payload, ($kind === 'levels' ? 'badge_upload' : 'image') => $image];
        $writer = app($kind === 'levels' ? AdminLevelAuthoringService::class : AdminCouponAuthoringService::class);

        return app(AdminAuthoringCreateIntentService::class)->createResource(
            $kind === 'levels' ? 'filament.levels.store' : CouponResource::draftOperation(),
            $payload['authoring_request_id'],
            $kind === 'levels' ? Level::class : Coupon::class,
            $data,
            fn ($complete) => $writer->create($data, $payload['authoring_request_id'], $image, $complete)
        );
    }

    private function assertCreateFailure(string $kind, array $payload, UploadedFile $fixture): void
    {
        try {
            $this->createImage($kind, $payload, $fixture);
            self::fail('The injected database failure must reach the caller.');
        } catch (QueryException $error) {
            self::assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    private function assertConflictingReplay(string $kind, array $payload, UploadedFile $fixture): void
    {
        try {
            $this->createImage($kind, $payload, $fixture);
            self::fail('A different image or form cannot reuse a completed receipt.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('authoring_request_id', $error->errors());
        }
    }

    private function payload(string $kind): array
    {
        return [
            'name_ar' => 'عنصر بصورة', 'name_en' => 'Item with image',
            'authoring_request_id' => (string) Str::uuid(),
            ...($kind === 'coupons' ? [
                'code' => 'RETRY-IMAGE', 'balance' => 10, 'active' => true,
                'expiry_date' => now()->addMonth()->format('Y-m-d'),
            ] : ['order' => 1]),
        ];
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('image.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a2uoAAAAASUVORK5CYII=',
            true
        ));
    }
}
