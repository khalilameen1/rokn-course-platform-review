<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NewOrder
{
    use Dispatchable, SerializesModels;

    /** @return void */
    public $order;

    public function __construct($order)
    {
        $this->order = $order;
    }
}
