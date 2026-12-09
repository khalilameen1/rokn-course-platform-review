<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\ProductOperations;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class ProductOperationsController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(ProductOperations::getUrl());
    }
}
