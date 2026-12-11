<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\DesignSetting;
use App\Settings\SiteSettings;
use App\Services\ManagedPublicContentService;
use App\Services\PublicAppSettingsService;
use App\Support\RoknLocale;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StaticPageController extends Controller
{
    public function __construct(
        private readonly ManagedPublicContentService $managedContent,
        private readonly PublicAppSettingsService $publicSettings
    ) {}

    public function about(Request $request): View
    {
        return $this->renderPage($request, 'static.about', 'about');
    }

    public function contact(Request $request): View
    {
        return $this->renderPage($request, 'static.contact');
    }

    public function privacy(Request $request): View
    {
        return $this->renderPage($request, 'static.privacy', 'privacy');
    }

    public function terms(Request $request): View
    {
        return $this->renderPage($request, 'static.terms', 'terms');
    }

    public function returnsPolicy(Request $request): View
    {
        return $this->renderPage($request, 'static.returns');
    }

    private function renderPage(Request $request, string $view, ?string $managedPage = null): View
    {
        $locale = RoknLocale::applyPublicPageLanguage($request);

        $setting = new SiteSettings;
        $designSetting = DesignSetting::getDefaultSettings();
        $publicSettings = $this->publicSettings->snapshot($locale);
        $managedBody = $managedPage === null
            ? null
            : $this->managedContent->body($managedPage, $locale);

        $managedHtml = $this->managedContent->html($managedBody);

        return view($view, compact(
            'setting', 'designSetting', 'publicSettings', 'locale', 'managedHtml'
        ));
    }
}
