<?php

declare(strict_types=1);

namespace Tests\Feature;

use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PublicDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTES = [
        'about' => '/about',
        'privacy' => '/privacy-policy',
        'terms' => '/terms',
        'returns' => '/returns-policy',
    ];

    public function test_arabic_app_snapshot_and_public_pages_match_the_authoritative_documents(): void
    {
        // The mobile app ships an offline copy of the same documents.
        $snapshot = json_decode(
            (string) file_get_contents(base_path('../mobile/src/content/publicPages.ar.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach (self::ROUTES as $page => $url) {
            $document = trans($page, [], 'ar');
            self::assertIsArray($document, $page);
            self::assertSame($document, $snapshot[$page], 'Regenerate the mobile public-content snapshot');

            $html = HTMLDocument::createFromString($this->page($url)->getContent(), LIBXML_NOERROR, 'UTF-8');
            self::assertSame($document['heading'], $html->querySelector('h1')?->textContent, $page);

            $expected = [];
            if (! empty($document['last_updated'])) {
                $expected[] = $document['last_updated'];
            }
            $expected[] = $document['intro_title'];
            $expected[] = $document['intro_text'];
            foreach ($document['sections'] as $section) {
                $expected[] = $section['title'];
                array_push($expected, ...$section['body']);
            }
            $expected[] = $document['closing'];

            $article = $html->querySelector('article');
            self::assertNotNull($article, $page);
            self::assertSame(implode(' ', array_filter($expected, static fn (string $text): bool => $text !== '')), preg_replace('/\s+/u', ' ', trim($article->textContent)), $page);
        }
    }

    public function test_legacy_markup_is_converted_once_and_plain_text_survives_web_and_api(): void
    {
        $plain = 'Score 2 < 5 and 7 > 3 &copy;';
        DB::table('abouts')->update(['about_en' => '<p>R&amp;D &copy;</p><p>Next<br>line</p>', 'privacy_en' => $plain]);
        $migration = require database_path('migrations/2026_11_27_000001_normalize_legacy_public_document_markup.php');
        $migration->up();
        self::assertSame("R&D ©\nNext\nline", DB::table('abouts')->value('about_en'));
        $this->getJson('/api/v1/content/pages/privacy', ['locale' => 'en'])
            ->assertOk()->assertJsonPath('data.managed_body', $plain);
        $this->get('/privacy-policy?lang=en')->assertOk()->assertSee($plain);
    }

    public function test_seed_prompts_do_not_hide_documents_but_dashboard_edits_are_preserved(): void
    {
        // The migration seeds one row of prompts; the dashboard edits that row.
        self::assertSame(1, DB::table('abouts')->count());
        DB::table('abouts')->update([
            'privacy_ar' => 'راجع سياسة الخصوصية المنشورة داخل التطبيق.',
            'policy_ar' => 'راجع شروط الاستخدام المنشورة داخل التطبيق.',
            'about_ar' => "نص حفظه الأدمن\n<script>unsafe</script>",
        ]);

        // Seed prompts are ignored, so the authoritative documents render.
        foreach (['privacy', 'terms'] as $page) {
            $html = $this->page(self::ROUTES[$page])->getContent();
            self::assertStringContainsString(e(trans($page.'.intro_text', [], 'ar')), $html, $page);
            self::assertStringNotContainsString('المنشورة داخل التطبيق', $html, $page);
        }

        // A genuine dashboard edit replaces the default about text, escaped.
        $about = $this->page(self::ROUTES['about'])->getContent();
        self::assertStringContainsString('نص حفظه الأدمن', $about);
        self::assertStringNotContainsString('<script>unsafe</script>', $about);
        self::assertStringNotContainsString(e(trans('about.intro_text', [], 'ar')), $about);
    }

    public function test_account_deletion_follows_the_english_privacy_page_and_keeps_its_locale_on_submit(): void
    {
        $this->get('/privacy-policy?lang=en')->assertOk()
            ->assertSee(route('account-deletion.show'))
            ->assertSee('Delete account');
        $this->get('/account-deletion')->assertOk()
            ->assertHeader('Content-Language', 'en')
            ->assertSee('lang="en" dir="ltr"', false)
            ->assertSee('Request account deletion');

        $this->from('/account-deletion')->post('/account-deletion', [
            'name' => 'Example learner', 'email' => 'invalid', 'confirm' => '1',
        ])->assertSessionHasErrors(['email' => 'Enter a valid email address']);

        $this->post('/account-deletion', [
            'name' => 'Example learner', 'email' => 'learner@example.test', 'confirm' => '1',
        ])->assertRedirect(route('account-deletion.show'))
            ->assertSessionHas('deletion_reference');
        $this->get('/account-deletion')->assertOk()
            ->assertHeader('Content-Language', 'en')
            ->assertSee('We received your request');

        $this->get('/account-deletion?lang=ar')->assertOk()
            ->assertHeader('Content-Language', 'ar')
            ->assertSee('lang="ar" dir="rtl"', false)
            ->assertSee('طلب حذف حسابك');
    }

    private function page(string $url): TestResponse
    {
        $this->flushSession();

        return $this->get($url.'?lang=ar')->assertOk();
    }
}
