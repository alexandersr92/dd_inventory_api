<?php

namespace App\Models;

use App\Traits\Multitenantable;
use App\Traits\Uuids;
use Illuminate\Database\Eloquent\Model;

class OperatingExpensePayment extends Model
{
    use Uuids, Multitenantable;
    protected $fillable=['organization_id','expense_id','amount','payment_date','method','reference','user_id','cash_transaction_id'];
    protected $casts=['amount'=>'decimal:2','payment_date'=>'date'];
    public function expense(){return $this->belongsTo(OperatingExpense::class,'expense_id');}
}
