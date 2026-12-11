<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\CourseCodeSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoknExperienceDemoSeeder;
use Database\Seeders\VisitorTrialDataSeeder;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class DemoSeederSafetyTest extends TestCase
{
    public function test_production_blocks_database_seeder_even_when_fixture_flag_is_enabled(): void
    {
        $this->app['env'] = 'production';
        config()->set('demo.seed_enabled', true);

        $this->expectException(LogicException::class);
        (new DatabaseSeeder)->run();
    }

    #[DataProvider('directFixtureSeeders')]
    public function test_direct_fixture_seeder_cannot_bypass_production_gate(string $seeder): void
    {
        $this->app['env'] = 'production';
        config()->set('demo.seed_enabled', true);

        $this->expectException(LogicException::class);
        (new $seeder)->run();
    }

    public static function directFixtureSeeders(): array
    {
        return [
            'course codes' => [CourseCodeSeeder::class],
            'experience demo' => [RoknExperienceDemoSeeder::class],
            'synthetic visitors' => [VisitorTrialDataSeeder::class],
        ];
    }
}
