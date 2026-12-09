<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\PlaybackOperations;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class PlaybackOperationsController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(PlaybackOperations::getUrl());
    }
}
