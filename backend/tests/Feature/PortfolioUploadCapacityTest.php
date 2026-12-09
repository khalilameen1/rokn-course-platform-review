<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PortfolioItem;
use App\Models\PortfolioVideoUpload;
use App\Models\User;
use App\Services\PortfolioUploadCapacity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PortfolioUploadCapacityTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('reservationStates')]
    public function test_only_live_upload_reservations_occupy_a_project_slot(string $status, bool $expired, bool $occupies): void
    {
        config(['learner_contracts.portfolio_media_limits.per_item' => 1]);
        $item = $this->item();
        $this->reservation($item, $status, $expired);
        try {
            app(PortfolioUploadCapacity::class)->assertCanReserve($item);
            self::assertFalse($occupies);
        } catch (ValidationException $exception) {
            self::assertTrue($occupies);
            self::assertArrayHasKey('file', $exception->errors());
        }
    }

    public static function reservationStates(): array
    {
        return [
            ['allocating', false, true], ['pending', false, true],
            ['allocating', true, false], ['pending', true, false],
            ['attached', false, false], ['failed', false, false],
        ];
    }

    public function test_an_existing_upload_can_reuse_its_own_reservation_but_not_another_uploads(): void
    {
        config(['learner_contracts.portfolio_media_limits.per_item' => 1]);
        $item = $this->item();
        $reservation = $this->reservation($item, 'pending', false);
        $capacity = app(PortfolioUploadCapacity::class);
        $capacity->assertCanReserve($item, $reservation);
        $capacity->assertUnreservedContent($item, str_repeat('a', 64), $reservation);
        // Attaching consumes the existing reservation instead of allocating another slot.
        $capacity->assertCanAttach($item);
        self::assertSame(0, $item->mediaFiles()->count());
        self::assertSame(1, PortfolioVideoUpload::query()->count());

        $this->expectException(ValidationException::class);
        $capacity->assertUnreservedContent($item, str_repeat('a', 64));
    }

    public function test_batch_size_is_not_the_project_capacity_and_other_projects_do_not_consume_it(): void
    {
        config(['learner_contracts.portfolio_media_limits.per_item' => 2]);
        $item = $this->item();
        $item->mediaFiles()->create(['file_type' => 'image', 'file_path' => 'portfolio/image.webp']);
        $this->reservation($this->item(), 'pending', false);
        app(PortfolioUploadCapacity::class)->assertCanReserve($item);
        self::assertSame(1, (int) $item->expected_media_count);

        $item->mediaFiles()->create(['file_type' => 'image', 'file_path' => 'portfolio/other.webp']);
        $this->expectException(ValidationException::class);
        app(PortfolioUploadCapacity::class)->assertCanAttach($item);
    }

    private function item(): PortfolioItem
    {
        $user = new User(['name' => 'Learner', 'email' => Str::uuid().'@example.test', 'password' => 'unused']);
        $user->forceFill(['role' => 'student', 'active' => true])->save();

        return PortfolioItem::query()->create(['user_id' => $user->id, 'title' => 'Work', 'expected_media_count' => 1]);
    }

    private function reservation(PortfolioItem $item, string $status, bool $expired): PortfolioVideoUpload
    {
        return PortfolioVideoUpload::query()->create([
            'user_id' => $item->user_id, 'portfolio_item_id' => $item->id,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('b', 64),
            'content_sha256' => str_repeat('a', 64), 'size_bytes' => 1024,
            'mime_type' => 'video/mp4', 'original_name' => 'work.mp4',
            'status' => $status, 'expires_at' => $expired ? now()->subMinute() : now()->addHour(),
        ]);
    }
}
