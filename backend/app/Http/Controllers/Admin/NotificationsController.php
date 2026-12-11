<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\NotificationCampaignResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NotificationCreateContextRequest;
use Illuminate\Http\RedirectResponse;

final class NotificationsController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->to(NotificationCampaignResource::getUrl());
    }

    public function create(NotificationCreateContextRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        return redirect()->to(isset($validated['user_id'])
            ? NotificationCampaignResource::getUrl('create-for-student', ['student' => $validated['user_id']])
            : NotificationCampaignResource::getUrl('create'));
    }
}
