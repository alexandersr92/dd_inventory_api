<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Uuids;
use App\Traits\Multitenantable;

class Store extends Model
{
    use HasFactory;
    use Uuids;
    use Multitenantable;

    protected $fillable = [
        'name',
        'description',
        'email',
        'phone',
        'address',
        'city',
        'state',
        'country',
        'zip',
        'status',
        'store_currency',
        'organization_id',
        'ruc',
        'print_logo',
        'print_header',
        'print_footer',
        'print_note',
        'print_width',
        'invoice_number',
        'proforma_number',
        'invoice_prefix',
        'print_json',
    ];

    protected function casts(): array
    {
        return [
            'print_json' => 'array',
        ];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

  public function sellers()
    {
        return $this->belongsToMany(Seller::class, 'seller_store')
            ->withPivot(['status', 'assigned_at', 'revoked_at'])
            ->withTimestamps();
    }

    public function clients()
    {
        return $this->belongsToMany(Client::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'user_store')->using(UserStore::class);
    }

    public function inventories()
    {
        return $this->belongsToMany(Inventory::class, 'inventory_store')->withTimestamps();
    }
}
