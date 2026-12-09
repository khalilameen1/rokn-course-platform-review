<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Tests\TestCase;

final class BusinessClockTest extends TestCase
{
    public function test_business_form_accepts_local_minutes_and_rejects_date_only_or_offset(): void
    {
        foreach (['2026-12-06T19:30' => true, '2026-12-06 19:30:20' => true, '2026-12-06' => false, '2026-12-06T19:30:00Z' => false] as $input => $accepted) {
            $validator = validator(['when' => $input], ['when' => ['required', new \App\Rules\BusinessDateTime]]);
            self::assertSame($accepted, $validator->passes(), $input);
        }
    }

    public function test_the_shared_calendar_owns_the_day_even_with_a_stale_environment_override(): void
    {
        config(['app.business_timezone' => 'Pacific/Honolulu']);
        self::assertSame('Africa/Cairo', BusinessClock::timezoneName());
        self::assertSame('2026-07-02T01:30', BusinessClock::forDateTimeInput('2026-07-01T22:30:00Z'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_native_immutable_date_is_formatted_in_the_business_timezone(): void
    {
        config()->set('learner_contracts.business_calendar.timezone', 'Africa/Cairo');
        $date = new \DateTimeImmutable('2026-07-01T12:00:00+03:00');
        self::assertSame('09:00', BusinessClock::toUtc($date)?->format('H:i'));
        self::assertSame('2026-07-01T12:00', BusinessClock::forDateTimeInput($date));
    }

    public function test_visible_instants_use_cairo_and_arabic_digits(): void
    {
        config()->set('app.timezone', 'UTC');
        config()->set('learner_contracts.business_calendar.timezone', 'Africa/Cairo');
        app()->setLocale('ar');

        self::assertSame(
            '٢٠٢٦-٠٩-٠١ ٠١:٣٠',
            BusinessClock::display('2026-08-31T22:30:00Z')
        );
    }

    public function test_relative_time_uses_cairo_calendar_boundaries(): void
    {
        config()->set('learner_contracts.business_calendar.timezone', 'Africa/Cairo');
        app()->setLocale('ar');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-01T10:00:00+03:00'));

        self::assertSame('أمس', BusinessClock::relative('2026-08-31T20:30:00Z'));
        self::assertSame('منذ دقيقتين', BusinessClock::relative('2026-09-01T06:58:00Z'));
    }

    public function test_relative_labels_keep_calendar_days_and_localized_units(): void
    {
        config()->set('learner_contracts.business_calendar.timezone', 'Africa/Cairo');
        app()->setLocale('ar');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-09T10:00:00+03:00'));

        self::assertSame('منذ ١٣ دقيقة', BusinessClock::relative('2026-09-09T09:47:00+03:00'));
        self::assertSame('منذ ساعتين', BusinessClock::relative('2026-09-09T08:00:00+03:00'));
        self::assertSame('1 hour ago', BusinessClock::relative('2026-09-09T09:00:00+03:00', 'en'));
        self::assertSame('2 days ago', BusinessClock::relative('2026-09-07T23:59:00+03:00', 'en'));
        self::assertSame('منذ ٦ أيام', BusinessClock::relative('2026-09-03T20:00:00+03:00'));
        self::assertSame('٢٠٢٦-٠٩-٠٢ ٢٠:٠٠', BusinessClock::relative('2026-09-02T20:00:00+03:00'));
        self::assertSame('الآن', BusinessClock::relative('2026-09-09T10:05:00+03:00'));
    }
}
