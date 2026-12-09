<?php

declare(strict_types=1);

namespace App\Models;

use App\Exceptions\PortfolioOperationException;
use Illuminate\Database\Eloquent\Model;

final class PortfolioDeletedUpload extends Model
{
    public $timestamps = false;

    protected $fillable = ['portfolio_item_id', 'client_request_id'];

    public static function recordDeletion(int $itemId, string $requestId): void
    {
        self::query()->firstOrCreate(self::identity($itemId, $requestId));
    }

    public static function assertNotDeleted(int $itemId, string $requestId): void
    {
        if (self::query()->where(self::identity($itemId, $requestId))->exists()) {
            throw new PortfolioOperationException(PortfolioOperationException::MEDIA_DELETED);
        }
    }

    /** @return array{portfolio_item_id:int,client_request_id:string} */
    private static function identity(int $itemId, string $requestId): array
    {
        return ['portfolio_item_id' => $itemId, 'client_request_id' => strtolower($requestId)];
    }
}
