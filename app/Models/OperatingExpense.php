<?php

namespace App\Models;

use App\Traits\Multitenantable;
use App\Traits\Uuids;
use Illuminate\Database\Eloquent\Model;

class OperatingExpense extends Model
{
    use Uuids, Multitenantable;

    protected $fillable = ['organization_id','category_id','store_id','inventory_id','supplier','beneficiary','description','reference','currency','document_date','due_date','subtotal','tax','total','paid_amount','status','notes','user_id','cancelled_at','allocations'];
    protected $casts = ['document_date'=>'date','due_date'=>'date','cancelled_at'=>'datetime','subtotal'=>'decimal:2','tax'=>'decimal:2','total'=>'decimal:2','paid_amount'=>'decimal:2','allocations'=>'array'];
    public function category(){ return $this->belongsTo(ExpenseCategory::class, 'category_id'); }
    public function store(){ return $this->belongsTo(Store::class); }
    public function payments(){ return $this->hasMany(OperatingExpensePayment::class, 'expense_id')->orderBy('payment_date'); }
}
