<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\DeviceSessions;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class UserSessionController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(DeviceSessions::getUrl());
    }
}
