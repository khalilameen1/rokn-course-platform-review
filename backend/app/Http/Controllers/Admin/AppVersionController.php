<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\AppVersionResource;
use App\Http\Controllers\Controller;
use App\Models\AppVersion;
use Illuminate\Http\RedirectResponse;

/** AppVersionResource owns the Filament screens reached through these dashboard routes. */
class AppVersionController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(AppVersionResource::getUrl());
    }

    public function create(): RedirectResponse
    {
        return redirect(AppVersionResource::getUrl('create'));
    }

    public function edit(int $id): RedirectResponse
    {
        $version = AppVersion::findOrFail($id);
        if ($version->distribution_channel === null) {
            return redirect()->route('admin.app-versions.index')->with(
                'error',
                'هذا سجل قديم بلا قناة محددة ويمكن إيقافه فقط. أنشئ إصدارًا جديدًا للقناة الصحيحة.'
            );
        }

        return redirect(AppVersionResource::getUrl('edit', ['record' => $version->id]));
    }
}
