<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\NotificationCampaign;
use App\Models\User;
use App\Support\PublicDiskUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PruneNotificationAssetStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleanup_reaches_orphans_past_a_batch_of_referenced_and_recent_images(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $user = User::query()->forceCreate([
            'name' => 'Notification cleanup learner', 'email' => 'notification-cleanup@rokn.test', 'role' => 'client', 'active' => true,
        ]);
        $old = now()->subDays(2)->timestamp;
        $campaignImage = 'student-notifications/campaign-attempt/a-campaign.png';
        $recentImage = 'student-notifications/recent-attempt/a-recent.png';
        $disk->put($campaignImage, 'campaign image');
        $disk->put($recentImage, 'recent upload');
        touch($disk->path($campaignImage), $old);
        NotificationCampaign::query()->create([
            'delivery_key' => (string) Str::uuid(), 'notification_type' => 'service_notice', 'audience' => 'all',
            'title_ar' => 'حملة لها صورة', 'message_ar' => 'النص', 'image_url' => PublicDiskUrl::from($campaignImage),
            'status' => NotificationCampaign::STATUS_SCHEDULED,
        ]);

        $protectedPaths = [$campaignImage, $recentImage];
        $inboxRows = [];
        for ($index = 1; $index <= 98; $index++) {
            $filename = sprintf('b-%03d protected.png', $index);
            $path = 'student-notifications/'.$filename;
            $disk->put($path, 'inbox image');
            touch($disk->path($path), $old);
            $protectedPaths[] = $path;
            $inboxRows[] = [
                'user_id' => $user->id, 'notification_type' => 'service_notice', 'is_read' => false,
                'title_ar' => 'عنوان', 'title_en' => 'Title', 'message_ar' => 'نص', 'message_en' => 'Body',
                'image_url' => '/storage/student-notifications/'.rawurlencode($filename).'?v=2#preview',
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('student_notifications')->insert($inboxRows);

        $orphanPaths = ['student-notifications/z-orphan-first.png', 'student-notifications/failed-attempt/z-orphan-second.png'];
        foreach ($orphanPaths as $path) {
            $disk->put($path, 'old orphan');
            touch($disk->path($path), $old);
        }

        $this->artisan('data:prune-operational', ['--limit' => 100, '--max-seconds' => 0])->assertSuccessful();

        $disk->assertExists($protectedPaths)->assertMissing($orphanPaths);
        self::assertSame(98, DB::table('student_notifications')->count());
        self::assertSame(1, NotificationCampaign::query()->count());
    }

    public function test_cleanup_stays_within_the_number_of_deletion_attempts_requested(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $old = now()->subDays(2)->timestamp;
        for ($index = 1; $index <= 101; $index++) {
            $path = 'student-notifications/attempt-'.$index.'/orphan.png';
            $disk->put($path, 'old orphan');
            touch($disk->path($path), $old);
        }

        $this->artisan('data:prune-operational', ['--limit' => 100, '--max-seconds' => 0])
            ->expectsOutputToContain('notification_assets=100')->assertSuccessful();
        self::assertCount(1, $disk->allFiles('student-notifications'));
        $this->artisan('data:prune-operational', ['--limit' => 100, '--max-seconds' => 0])
            ->expectsOutputToContain('notification_assets=1')->assertSuccessful();
        self::assertSame([], $disk->allFiles('student-notifications'));
    }
}
