<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\NotificationCampaignResource;
use App\Filament\Resources\NotificationTemplateResource;
use App\Http\Controllers\Controller;
use App\Models\AdminNotification;
use Illuminate\Http\RedirectResponse;

class AdminNotificationsController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->to(NotificationTemplateResource::getUrl());
    }

    public function create(): RedirectResponse
    {
        return redirect()->to(NotificationCampaignResource::getUrl('create'));
    }

    public function edit(AdminNotification $admin_notification): RedirectResponse
    {
        return redirect()->to(NotificationTemplateResource::getUrl('edit', ['record' => $admin_notification->id]));
    }
}
