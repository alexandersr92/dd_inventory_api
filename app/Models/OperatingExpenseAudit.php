<?php

namespace App\Models;

use App\Traits\Multitenantable;
use App\Traits\Uuids;
use Illuminate\Database\Eloquent\Model;

class OperatingExpenseAudit extends Model
{
    use Uuids, Multitenantable;
    protected $fillable=['organization_id','expense_id','user_id','action','before','after'];
    protected $casts=['before'=>'array','after'=>'array'];
}
