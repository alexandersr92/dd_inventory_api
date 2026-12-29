<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ExpenseCategoryController extends Controller
{
    private function authorizePermission(string $permission): void
    {
        $user=Auth::user(); $isOwner=$user && $user->organization && $user->id===$user->organization->owner_id;
        if(!$isOwner){$exists=\Spatie\Permission\Models\Permission::where('name',$permission)->where('guard_name','web')->exists(); if(!$user || !$exists || !$user->hasPermissionTo($permission)) abort(403,'No autorizado.');}
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $this->authorizePermission('expense.index');
        $orgId = Auth::user()->organization_id;
        $categories = ExpenseCategory::where('organization_id', $orgId)->orderBy('name')->get();

        return response()->json($categories);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->authorizePermission('expense.create');
        $request->validate([
            'name' => 'required|string|max:255',
            'is_active' => 'sometimes|boolean',
        ]);

        $orgId = Auth::user()->organization_id;

        // Check if category exists for this org
        $exists = ExpenseCategory::where('organization_id', $orgId)
            ->where('name', $request->name)
            ->first();

        if ($exists) {
            return response()->json([
                'message' => 'La categoría ya existe.'
            ], Response::HTTP_BAD_REQUEST);
        }

        $category = ExpenseCategory::create([
            'name' => $request->name,
            'organization_id' => $orgId,
        ]);

        return response()->json($category, Response::HTTP_CREATED);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $this->authorizePermission('expense.update');
        $request->validate([
            'name' => 'required|string|max:255',
            'is_active' => 'sometimes|boolean',
        ]);

        $orgId = Auth::user()->organization_id;
        
        $category = ExpenseCategory::where('organization_id', $orgId)->findOrFail($id);

        $exists = ExpenseCategory::where('organization_id', $orgId)
            ->where('name', $request->name)
            ->where('id', '!=', $id)
            ->first();

        if ($exists) {
            return response()->json([
                'message' => 'Ya existe otra categoría con ese nombre.'
            ], Response::HTTP_BAD_REQUEST);
        }

        $category->update([
            'name' => $request->name,
            'is_active' => $request->boolean('is_active', true),
        ]);

        return response()->json($category);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $this->authorizePermission('expense.cancel');
        $orgId = Auth::user()->organization_id;
        $category = ExpenseCategory::where('organization_id', $orgId)->findOrFail($id);

        // Keep historical expense and cash-report references intact.
        if ($category->cashTransactions()->exists() || \App\Models\OperatingExpense::where('category_id', $category->id)->exists()) {
            $category->update(['is_active' => false]);
            return response()->json(['message' => 'La categoría tiene movimientos históricos y fue desactivada.', 'category' => $category]);
        }
        $category->delete();

        return response()->json(['message' => 'Categoría eliminada con éxito.']);
    }
}
