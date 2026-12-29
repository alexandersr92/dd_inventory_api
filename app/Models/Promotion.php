<?php

namespace App\Models;

use App\Traits\Multitenantable;
use App\Traits\Uuids;
use Illuminate\Database\Eloquent\Model;

class Promotion extends Model
{
    use Uuids;
    use Multitenantable;

    protected $fillable = [
        'organization_id', 'name', 'type', 'is_active', 'priority', 'starts_at', 'ends_at',
        'value', 'buy_quantity', 'buy_product_id', 'reward_quantity', 'reward_product_id', 'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'value' => 'decimal:2',
        'buy_quantity' => 'decimal:3',
        'reward_quantity' => 'decimal:3',
    ];

    public function buyProduct() { return $this->belongsTo(Product::class, 'buy_product_id'); }
    public function rewardProduct() { return $this->belongsTo(Product::class, 'reward_product_id'); }
}
