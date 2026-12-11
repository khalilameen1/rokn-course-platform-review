<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\PackageResource;
use App\Http\Controllers\Controller;
use App\Models\Package;
use Illuminate\Http\RedirectResponse;

class PackageController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(PackageResource::getUrl());
    }

    public function create(): RedirectResponse
    {
        return redirect(PackageResource::getUrl('create'));
    }

    public function show(Package $package): RedirectResponse
    {
        return redirect(PackageResource::getUrl('view', ['record' => $package->id]));
    }

    public function edit(Package $package): RedirectResponse
    {
        return redirect(PackageResource::getUrl('edit', ['record' => $package->id]));
    }
}
