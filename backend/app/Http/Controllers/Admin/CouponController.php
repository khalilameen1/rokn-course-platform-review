<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\CouponResource;
use App\Http\Controllers\Controller;
use App\Models\Coupon;

class CouponController extends Controller
{
    public function index()
    {
        return redirect(CouponResource::getUrl());
    }

    public function create()
    {
        return redirect(CouponResource::getUrl('create'));
    }

    public function edit(Coupon $coupon)
    {
        return redirect(CouponResource::getUrl('edit', ['record' => $coupon->id]));
    }
}
