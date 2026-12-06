<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RendersAdminPages;
use Tests\TestCase;

final class AdminResponsiveShellContractTest extends TestCase
{
    use RefreshDatabase;
    use RendersAdminPages;

    public function test_course_workspace_uses_one_navigation_and_a_keyboard_drawer_control(): void
    {
        $page = $this->adminGet($this->dashboardUser('moderator'), route('admin.courses.create'))->assertOk();
        $xpath = $this->dom($page->getContent());
        self::assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]')->length);
        self::assertGreaterThan(0, $xpath->query('//button[@aria-controls="fi-main-sidebar"]')->length);
        self::assertSame(1, $xpath->query('//a[@href="#fi-main-content"]')->length);
        self::assertSame(1, $xpath->query('//main//form[@id="courseForm"]')->length);
    }
}
