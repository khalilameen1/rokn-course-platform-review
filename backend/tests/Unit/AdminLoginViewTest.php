<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\Support\RendersAdminPages;
use Tests\TestCase;

final class AdminLoginViewTest extends TestCase
{
    use RendersAdminPages;

    public function test_staff_login_preserves_native_submission_and_autofill(): void
    {
        $html = $this->get(route('login'))->assertOk()->getContent();
        $xpath = $this->dom($html);
        $form = '//main//form[@method="POST" and @action="'.route('login').'"]';
        foreach (['input[@name="_token"]', 'input[@name="email" and @autocomplete="email" and @required]', 'input[@name="password" and @type="password" and @autocomplete="current-password" and @required]', 'input[@name="remember"]', 'button[@type="submit"]'] as $control) {
            self::assertSame(1, $xpath->query($form.'//'.$control)->length, $control);
        }
        self::assertSame(1, $xpath->query('//a[@href="'.route('password.request').'"]')->length);
        self::assertSame('rtl', $xpath->evaluate('string(/html/@dir)'));
    }
}
