<?php

namespace App\Models;

use App\Traits\Uuids;
use Illuminate\Database\Eloquent\Model;

class ProductLocationPrice extends Model
{
    use Uuids;

    protected $fillable = ['organization_id','product_id','scope','location_key','store_id','inventory_id','price','cost','updated_by'];
}
