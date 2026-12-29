<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

use App\Traits\Uuids;
use App\Traits\Multitenantable;

class ExpenseCategory extends Model
{
    use HasFactory;
    use Uuids;
    use Multitenantable;

    public function cashTransactions()
    {
        return $this->hasMany(CashTransaction::class);
    }

    protected $fillable = [
        'name',
        'organization_id',
        'is_active',
    ];
}
