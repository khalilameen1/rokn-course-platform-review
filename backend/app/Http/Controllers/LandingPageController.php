<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\DesignSetting;
use App\Settings\SiteSettings;
use App\Services\AppReleaseChannelService;
use App\Services\PublicAppSettingsService;
use App\Services\WelcomeRewardOfferService;
use App\Support\RoknLocale;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LandingPageController extends Controller
{
    public function index(
        Request $request,
        AppReleaseChannelService $releases,
        PublicAppSettingsService $settingsService,
        WelcomeRewardOfferService $welcomeOffer
    ): View {
        $locale = RoknLocale::applyPublicPageLanguage($request);

        $setting = new SiteSettings;
        $designSetting = DesignSetting::getDefaultSettings();
        $publicSettings = $settingsService->snapshot($locale);
        // This public page promotes store distribution only. Direct release
        // records and their API/download routes remain available independently.
        $downloadChannels = array_intersect_key($releases->urls(), array_flip(['play', 'appstore']));
        $welcomeCoins = $welcomeOffer->amountForProvider();
        $howPlatformWorksVideoUrl = $settingsService->embedVideoUrl(
            $designSetting->how_platform_works_video_link
        );

        return view('landing.index', compact(
            'setting',
            'designSetting',
            'locale',
            'downloadChannels',
            'welcomeCoins',
            'howPlatformWorksVideoUrl',
            'publicSettings'
        ));
    }
}
