<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        return $request->user()?->canAccessPanel(filament()->getPanel('operations'))
            ? redirect()->route('admin.dashboard')
            : redirect()->route('landing');
    }
}
