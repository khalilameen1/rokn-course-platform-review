<?php

namespace App\Http\Resources;

use App\Models\CoinEarningMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CoinEarningMethod */
class CoinEarningMethodResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'title_ar' => $this->learnerTitleAr(),
            'title_en' => $this->learnerTitleEn(),
            'coins_amount' => $this->coins_amount,
            'action_key' => $this->action_key,
            'action_url' => $this->resolvedActionUrl(),
            'requires_external_visit' => (bool) $this->requires_external_visit,
            'is_consumed' => (bool) ($this->is_consumed ?? false),
            'claim_wait_seconds' => (int) $this->claim_wait_seconds,
            'task_state' => $this->task_state ?? (($this->is_consumed ?? false) ? 'claimed' : 'available'),
        ];
    }
}
