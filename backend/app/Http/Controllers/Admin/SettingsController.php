<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Auth\EditStaffProfile;
use App\Filament\Pages\AppSettings;
use App\Filament\Resources\BunnyCleanupResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        if ($request->has('cleanup_filter')) {
            return redirect(BunnyCleanupResource::getUrl('index', ['filters' => ['review' => ['value' => $request->query('cleanup_filter') === 'all' ? '' : $request->query('cleanup_filter')]]]));
        }

        return redirect(AppSettings::getUrl());
    }

    public function adminData(): RedirectResponse
    {
        return redirect(EditStaffProfile::getUrl());
    }
}
