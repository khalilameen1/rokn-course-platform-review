<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

final class SettlementRejected extends DomainException
{
    public function __construct(public readonly SettlementRefusal $reason)
    {
        parent::__construct($reason->value);
    }
}
