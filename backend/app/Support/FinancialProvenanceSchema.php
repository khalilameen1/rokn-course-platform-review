<?php

declare(strict_types=1);

namespace App\Support;

/** Shared readiness check for provenance writes and entitlement-hold reads. */
final class FinancialProvenanceSchema
{
    public const TABLES = [
        'wallet_credit_lots',
        'wallet_debit_allocations',
        'financial_entitlement_holds',
    ];

    public static function available(): bool
    {
        foreach (self::TABLES as $table) {
            if (! DatabaseCapabilities::hasTable($table)) {
                return false;
            }
        }

        return true;
    }
}
