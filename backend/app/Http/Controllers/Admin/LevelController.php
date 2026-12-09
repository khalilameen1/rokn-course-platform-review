<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\LevelResource;
use App\Http\Controllers\Controller;
use App\Models\Level;
use Illuminate\Http\RedirectResponse;

/** LevelResource owns the Filament screens reached through these dashboard routes. */
class LevelController extends Controller
{
    /** @return RedirectResponse */
    public function index()
    {
        return redirect(LevelResource::getUrl());
    }

    /** @return RedirectResponse */
    public function create()
    {
        return redirect(LevelResource::getUrl('create'));
    }

    /** @return RedirectResponse */
    public function edit(Level $level)
    {
        return redirect(LevelResource::getUrl('edit', ['record' => $level->id]));
    }
}
