<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class UserSerializationTest extends TestCase
{
    public function test_serializing_an_account_does_not_fetch_learning_history(): void
    {
        $user = (new User)->forceFill(['id' => 7, 'email' => 'learner@example.com', 'name' => 'Learner']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $account = $user->toArray();
            self::assertSame(7, $account['id']);
            self::assertSame('learner@example.com', $account['email']);
            self::assertArrayNotHasKey('completed_lessons_count', $account);
            self::assertArrayNotHasKey('lesson_progress_statistics', $account);
            self::assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
