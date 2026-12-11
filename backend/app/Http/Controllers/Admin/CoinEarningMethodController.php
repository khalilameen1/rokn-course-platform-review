<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\CoinEarningMethodResource;
use App\Http\Controllers\Controller;
use App\Models\CoinEarningMethod;
use Illuminate\Http\RedirectResponse;

class CoinEarningMethodController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(CoinEarningMethodResource::getUrl());
    }

    public function create(): RedirectResponse
    {
        return redirect(CoinEarningMethodResource::getUrl('create'));
    }

    public function edit(CoinEarningMethod $coinEarningMethod): RedirectResponse
    {
        return redirect(CoinEarningMethodResource::getUrl('edit', ['record' => $coinEarningMethod->id]));
    }
}
