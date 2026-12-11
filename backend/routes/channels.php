<?php

use App\Auth\AdminPermissionMatrix;
use Illuminate\Support\Facades\Broadcast;

foreach (['feedback', 'notifications'] as $list) {
    Broadcast::channel('dashboard.'.$list, static fn ($staff): bool =>
        (bool) $staff->active && app(AdminPermissionMatrix::class)->allows($staff, 'admin.'.$list.'.index', 'GET'),
        ['guards' => ['web']]);
}
