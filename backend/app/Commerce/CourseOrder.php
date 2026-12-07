<?php

declare(strict_types=1);

namespace App\Commerce;

use Lunar\Models\Order;
use Spatie\Activitylog\LogOptions;

final class CourseOrder extends Order
{
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        // Invoices, enrolments and Kashier already reference this primary key.
        $this->setTable('orders');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['status'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    public function shouldBeSearchable(): bool
    {
        return false;
    }
}
