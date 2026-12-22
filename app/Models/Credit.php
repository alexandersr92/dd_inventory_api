<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use App\Traits\Uuids;
use App\Traits\Multitenantable;

class Credit extends Model
{
    use HasFactory;
    use Uuids;
    use Multitenantable;

    protected $fillable = [
        'user_id',
        'organization_id',
        'store_id',
        'client_id',
        'invoice_id',
        'total',
        'debt',
        'current',
        'credit_status',
        'credit_number',
    ];

    protected static function booted()
    {
        static::creating(function ($credit) {
            $count = static::where('organization_id', $credit->organization_id)->count() + 1;
            $credit->credit_number = 'CR-' . str_pad($count, 6, '0', STR_PAD_LEFT);
        });
    }


    public function scopeNotCanceled(Builder $query): Builder
    {
        return $query->where('credit_status', '!=', 'canceled')
            ->whereHas('invoice', fn ($invoice) => $invoice->where('invoice_status', '!=', 'canceled'));
    }

    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->notCanceled()->where('credit_status', 'active')->where('debt', '>', 0);
    }

    public function scopeSettled(Builder $query): Builder
    {
        return $query->notCanceled()->where('credit_status', 'paid')->where('debt', 0);
    }

    public function effectiveStatus(): string
    {
        return $this->invoice?->invoice_status === 'canceled' ? 'canceled' : $this->credit_status;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creditDetails()
    {
        return $this->hasMany(CreditDetail::class);
    }

    public function seller()
    {
        return $this->belongsTo(Seller::class);
    }
}

