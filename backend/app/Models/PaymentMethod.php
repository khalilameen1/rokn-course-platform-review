<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaymentMethod extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'account_details',
        'description',
        'is_active',
        'is_default',
    ];

    /** @var array */
    protected $casts = [
        'is_active' => 'boolean',
        'is_default' => 'boolean',
    ];
}
