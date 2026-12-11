<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\ClassificationResource;
use App\Http\Controllers\Controller;
use App\Models\Classification;
use Illuminate\Http\RedirectResponse;

class ClassificationController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(ClassificationResource::getUrl());
    }

    public function create(): RedirectResponse
    {
        return redirect(ClassificationResource::getUrl('create'));
    }

    public function edit(Classification $classification): RedirectResponse
    {
        return redirect(ClassificationResource::getUrl('edit', ['record' => $classification->id]));
    }
}
