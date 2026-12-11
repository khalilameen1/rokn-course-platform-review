<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Auth\AdminSessionIdentity;
use App\Filament\Auth\EditStaffProfile;
use App\Services\StaffEmailChange;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class StaffEmailChangeController
{
    public function __invoke(Request $request, StaffEmailChange $changes, AdminSessionIdentity $identity): Response|RedirectResponse
    {
        abort_unless((string) $request->user()->getKey() === $request->query('staff'), 403);
        $confirm = $request->query('action') === 'confirm';
        if (! $request->isMethod('POST')) {
            return response()->view('auth.staff-email-change', ['confirm' => $confirm])
                ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }

        $staff = $changes->resolve((int) $request->user()->getKey(), (string) $request->query('token'), $confirm);
        auth('web')->setUser($staff);
        $request->session()->put(AdminSessionIdentity::SESSION_KEY, $identity->fingerprint($staff));

        Notification::make()->success()->title($confirm ? 'تم تأكيد البريد الجديد' : 'تم إلغاء تغيير البريد')->send();

        return redirect(EditStaffProfile::getUrl());
    }
}
