<?php

declare(strict_types=1);

namespace App\Commerce;

use Lunar\Models\Order;
use Spatie\Activitylog\LogOptions;

/** Lunar's view of the payment row used by its line, capture and activity relations. */
final class CourseOrder extends Order
{
    public static function forPayment(\App\Models\Order $payment): self
    {
        return (new self)->newFromBuilder($payment->getAttributes(), $payment->getConnectionName());
    }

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
