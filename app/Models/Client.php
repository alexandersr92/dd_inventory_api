<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Uuids;
use App\Traits\Multitenantable;

class Client extends Model
{
    use Uuids;
    use HasFactory;
    use Multitenantable;

    protected $fillable = [
        'organization_id',
        'name',
        'cedula_ruc',
        'email',
        'phone',
        'address',
        'city',
        'state',
        'country',
        'notes',
        'wholesaler',
        'wholesale_tier_id',
        'status',
        'notes'
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function wholesaleTier()
    {
        return $this->belongsTo(WholesaleTier::class, 'wholesale_tier_id');
    }

    public function stores()
    {
        return $this->belongsToMany(Store::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function credits()
    {
        return $this->hasMany(Credit::class);
    }

    
}
