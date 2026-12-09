<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\PaymentFindingResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PaymentFindingIndexRequest;
use Illuminate\Http\RedirectResponse;

class PaymentReconciliationFindingController extends Controller
{
    public function index(PaymentFindingIndexRequest $request): RedirectResponse
    {
        return redirect()->to(PaymentFindingResource::listUrl($request->validated()));
    }
}
