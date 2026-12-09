<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\ArtworkSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

final class DesignSettingController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->to(ArtworkSettings::getUrl());
    }
}
