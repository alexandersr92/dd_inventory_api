<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $view=Permission::firstOrCreate(['name'=>'product.cost.view','guard_name'=>'web'],['uuid'=>(string)\Illuminate\Support\Str::uuid(),'display_name'=>'Ver costos de productos']);
        $update=Permission::firstOrCreate(['name'=>'product.cost.update','guard_name'=>'web'],['uuid'=>(string)\Illuminate\Support\Str::uuid(),'display_name'=>'Editar costos de productos']);
        foreach (Role::whereIn('name',['Owner','Manager'])->get() as $role) $role->givePermissionTo($view);
        foreach (Role::where('name','Owner')->get() as $role) $role->givePermissionTo($update);
    }

    public function down(): void
    {
        $view=Permission::where('name','product.cost.view')->where('guard_name','web')->first();
        $update=Permission::where('name','product.cost.update')->where('guard_name','web')->first();
        foreach ([$view,$update] as $permission) if ($permission) DB::table('role_has_permissions')->where('permission_id',$permission->id)->delete();
        Permission::whereIn('name',['product.cost.view','product.cost.update'])->where('guard_name','web')->delete();
    }
};
