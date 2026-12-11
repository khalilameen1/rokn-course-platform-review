<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\PublicContent;
use App\Http\Controllers\Controller;
use App\Support\ManagedContentPage;
use Illuminate\Http\RedirectResponse;

class AboutsController extends Controller
{
    public function privacy(): RedirectResponse
    {
        return redirect(PublicContent::getUrl(['tab' => ManagedContentPage::Privacy->tab()]));
    }

    public function policy(): RedirectResponse
    {
        return redirect(PublicContent::getUrl(['tab' => ManagedContentPage::Terms->tab()]));
    }

    public function about(): RedirectResponse
    {
        return redirect(PublicContent::getUrl(['tab' => ManagedContentPage::About->tab()]));
    }
}
