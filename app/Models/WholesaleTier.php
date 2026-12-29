<?php

namespace App\Models;

use App\Traits\Uuids;
use App\Traits\Multitenantable;
use Illuminate\Database\Eloquent\Model;

class WholesaleTier extends Model
{
    use Uuids, Multitenantable;
    protected $fillable = ['organization_id','name','code','is_active'];
    protected $casts = ['is_active' => 'boolean'];
    public function rules() { return $this->hasMany(WholesalePriceRule::class); }
}
