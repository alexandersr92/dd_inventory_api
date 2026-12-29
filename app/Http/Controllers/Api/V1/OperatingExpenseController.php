<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashSession;
use App\Models\CashTransaction;
use App\Models\Credit;
use App\Models\CreditDetail;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\OperatingExpense;
use App\Models\OperatingExpensePayment;
use App\Models\OperatingExpenseAudit;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperatingExpenseController extends Controller
{
    private function orgId(): string { return (string) Auth::user()->organization_id; }

    public function index(Request $request)
    {
        $this->authorizePermission('expense.index');
        $data = $request->validate(['date_from'=>'nullable|date','date_to'=>'nullable|date|after_or_equal:date_from','store_id'=>'nullable|uuid','category_id'=>'nullable|uuid','status'=>'nullable|in:draft,pending,partial,paid,cancelled','search'=>'nullable|string|max:120','pageSize'=>'nullable|integer|min:1|max:100']);
        $q = OperatingExpense::with(['category','payments'])->where('organization_id',$this->orgId());
        $allowed=Auth::user()->allowedStoreIds(); if($allowed!==null) $q->whereIn('store_id',$allowed);
        foreach (['store_id','category_id','status'] as $field) if (!empty($data[$field])) $q->where($field,$data[$field]);
        if (!empty($data['date_from'])) $q->whereDate('document_date','>=',$data['date_from']);
        if (!empty($data['date_to'])) $q->whereDate('document_date','<=',$data['date_to']);
        if (!empty($data['search'])) $q->where(function($s) use($data){$s->where('description','like','%'.$data['search'].'%')->orWhere('supplier','like','%'.$data['search'].'%')->orWhere('reference','like','%'.$data['search'].'%');});
        return response()->json($q->orderByDesc('document_date')->paginate($data['pageSize'] ?? 25));
    }

    public function store(Request $request)
    {
        $this->authorizePermission('expense.create');
        $data=$request->validate(['category_id'=>'nullable|uuid','store_id'=>'nullable|uuid','inventory_id'=>'nullable|uuid','supplier'=>'nullable|string|max:255','beneficiary'=>'nullable|string|max:255','description'=>'required|string|max:500','reference'=>'nullable|string|max:120','currency'=>'nullable|in:NIO,USD','document_date'=>'required|date','due_date'=>'nullable|date|after_or_equal:document_date','subtotal'=>'required|numeric|min:0','tax'=>'nullable|numeric|min:0','total'=>'required|numeric|min:0','notes'=>'nullable|string|max:5000','allocations'=>'nullable|array|min:1','allocations.*.store_id'=>'required_with:allocations|uuid','allocations.*.amount'=>'required_with:allocations|numeric|min:0']);
        $this->validateScope($data);
        if(!empty($data['category_id']) && !ExpenseCategory::where('organization_id',$this->orgId())->where('is_active',true)->whereKey($data['category_id'])->exists()) throw ValidationException::withMessages(['category_id'=>'La categoría está inactiva.']);
        $subtotal=round((float)$data['subtotal'],2); $tax=round((float)($data['tax']??0),2); $total=round((float)$data['total'],2);
        if(!empty($data['allocations'])) $this->validateAllocations($data['allocations'],$total);
        if (abs(($subtotal+$tax)-$total)>0.01) throw ValidationException::withMessages(['total'=>'El total debe coincidir con subtotal más impuestos.']);
        if(!empty($data['reference']) && OperatingExpense::where('organization_id',$this->orgId())->when(!empty($data['supplier']),fn($q)=>$q->where('supplier',$data['supplier']),fn($q)=>$q->whereNull('supplier'))->where('reference',$data['reference'])->whereNotIn('status',['cancelled'])->exists()) throw ValidationException::withMessages(['reference'=>'Ya existe un gasto con esa referencia para este proveedor.']);
        $expense=OperatingExpense::create($data+['organization_id'=>$this->orgId(),'user_id'=>Auth::id(),'currency'=>$data['currency']??'NIO','tax'=>$tax,'paid_amount'=>0,'status'=>'pending']);
        $this->audit($expense,'created',null,$expense->toArray());
        return response()->json($expense->load(['category','payments']),201);
    }

    public function show(string $id)
    { $this->authorizePermission('expense.index'); return response()->json($this->find($id)->load(['category','payments'])); }

    public function update(Request $request,string $id)
    {
        $this->authorizePermission('expense.update');
        $expense=$this->find($id); if($expense->status==='cancelled') return response()->json(['message'=>'No se puede editar un gasto anulado.'],422);
        if((float)$expense->paid_amount>0) return response()->json(['message'=>'No se puede modificar el documento después de registrar pagos.'],409);
        $before=$expense->toArray();
        $data=$request->validate(['category_id'=>'sometimes|nullable|uuid','store_id'=>'sometimes|nullable|uuid','inventory_id'=>'sometimes|nullable|uuid','supplier'=>'sometimes|nullable|string|max:255','beneficiary'=>'sometimes|nullable|string|max:255','description'=>'sometimes|required|string|max:500','reference'=>'sometimes|nullable|string|max:120','currency'=>'sometimes|in:NIO,USD','document_date'=>'sometimes|required|date','due_date'=>'sometimes|nullable|date','subtotal'=>'sometimes|required|numeric|min:0','tax'=>'sometimes|numeric|min:0','total'=>'sometimes|required|numeric|min:0','notes'=>'sometimes|nullable|string|max:5000','allocations'=>'sometimes|nullable|array|min:1','allocations.*.store_id'=>'required_with:allocations|uuid','allocations.*.amount'=>'required_with:allocations|numeric|min:0']);
        $this->validateScope(array_merge($expense->only(['store_id','inventory_id']),$data));
        if(array_key_exists('allocations',$data) && !empty($data['allocations'])) $this->validateAllocations($data['allocations'],(float)($data['total']??$expense->total));
        if(array_key_exists('category_id',$data) && !empty($data['category_id']) && !ExpenseCategory::where('organization_id',$this->orgId())->where('is_active',true)->whereKey($data['category_id'])->exists()) throw ValidationException::withMessages(['category_id'=>'Categoría no válida para esta organización.']);
        $merged=array_merge($expense->only(['subtotal','tax','total']),$data); if(isset($data['subtotal'])||isset($data['tax'])||isset($data['total'])) if(abs(round((float)$merged['subtotal'],2)+round((float)$merged['tax'],2)-round((float)$merged['total'],2))>0.01) throw ValidationException::withMessages(['total'=>'El total debe coincidir con subtotal más impuestos.']);
        $expense->update($data); $this->audit($expense,'updated',$before,$expense->fresh()->toArray()); return response()->json($expense->fresh(['category','payments']));
    }

    public function destroy(string $id){return $this->cancel($id);}

    public function cancel(string $id)
    {
        $this->authorizePermission('expense.cancel');
        $expense=$this->find($id); if((float)$expense->paid_amount>0) return response()->json(['message'=>'Un gasto con pagos no se puede anular sin conciliar primero esos pagos.'],409);
        $before=$expense->toArray(); $expense->status='cancelled'; $expense->cancelled_at=now(); $expense->save(); $this->audit($expense,'cancelled',$before,$expense->toArray()); return response()->json($expense);
    }

    public function payment(Request $request,string $id)
    {
        $this->authorizePermission('expense.payment');
        $data=$request->validate(['amount'=>'required|numeric|min:0.01','payment_date'=>'required|date','method'=>'required|string|in:cash,transfer,card,other','reference'=>'nullable|string|max:120','cash_session_id'=>'nullable|uuid']);
        return DB::transaction(function() use($data,$id){
            $expense=OperatingExpense::where('organization_id',$this->orgId())->lockForUpdate()->findOrFail($id);
            if($expense->status==='cancelled') throw ValidationException::withMessages(['expense'=>'El gasto está anulado.']);
            if(!empty($data['cash_session_id']) && $data['method']!=='cash') throw ValidationException::withMessages(['method'=>'Solo los pagos en efectivo se vinculan a una sesión de caja.']);
            if($expense->currency!=='NIO' && !empty($data['cash_session_id'])) throw ValidationException::withMessages(['cash_session_id'=>'No se puede registrar en caja NIO un gasto en otra moneda.']);
            if(round((float)$expense->paid_amount+(float)$data['amount'],2)>round((float)$expense->total,2)+0.001) throw ValidationException::withMessages(['amount'=>'El pago supera el saldo pendiente.']);
            $cashTx=null;
            if(!empty($data['cash_session_id'])) {
                $session=CashSession::whereHas('store',fn($q)=>$q->where('organization_id',$this->orgId()))->where('status','open')->lockForUpdate()->findOrFail($data['cash_session_id']);
                if($session->user_id!==Auth::id()) abort(403,'La sesión de caja pertenece a otro usuario.');
                if($expense->store_id && $expense->store_id!==$session->store_id) throw ValidationException::withMessages(['cash_session_id'=>'La caja debe pertenecer a la misma tienda del gasto.']);

                $cashTx=CashTransaction::create(['organization_id'=>$this->orgId(),'cash_session_id'=>$session->id,'type'=>'out','amount'=>$data['amount'],'currency'=>$expense->currency,'expense_category_id'=>$expense->category_id,'reference_id'=>$expense->id,'user_id'=>Auth::id(),'description'=>'Pago de gasto: '.$expense->description]);
                $txTotals=CashTransaction::where('cash_session_id',$session->id)->selectRaw("COALESCE(SUM(CASE WHEN type = 'in' THEN amount ELSE 0 END),0) as cash_in, COALESCE(SUM(CASE WHEN type = 'out' THEN amount ELSE 0 END),0) as cash_out")->first();
                $session->expected_balance=round((float)$session->opening_balance+(float)$txTotals->cash_in-(float)$txTotals->cash_out,2); $session->save();
            }
            $payment=OperatingExpensePayment::create(['organization_id'=>$this->orgId(),'expense_id'=>$expense->id,'amount'=>$data['amount'],'payment_date'=>$data['payment_date'],'method'=>$data['method'],'reference'=>$data['reference']??null,'user_id'=>Auth::id(),'cash_transaction_id'=>$cashTx?->id]);
            $before=$expense->toArray(); $expense->paid_amount=round((float)$expense->paid_amount+(float)$data['amount'],2); $expense->status=((float)$expense->paid_amount+0.001 >= (float)$expense->total)?'paid':'partial'; $expense->save();
            $this->audit($expense,'payment_recorded',$before,$expense->fresh()->toArray());
            return response()->json(['expense'=>$expense->fresh(['category','payments']),'payment'=>$payment],201);
        });
    }

    public function report(Request $request)
    {
        $this->authorizePermission('financial-report.index');
        $data=$request->validate(['date_from'=>'required|date','date_to'=>'required|date|after_or_equal:date_from','store_id'=>'nullable|uuid','currency'=>'nullable|in:NIO,USD']);
        $currency=$data['currency']??'NIO';
        $allowed=Auth::user()->allowedStoreIds();
        if(!empty($data['store_id']) && (!Store::where('organization_id',$this->orgId())->whereKey($data['store_id'])->exists() || ($allowed!==null && !in_array($data['store_id'],$allowed,true)))) abort(404);
        $invoices=Invoice::where('organization_id',$this->orgId())->whereIn('invoice_status',['completed','credit'])->whereNotIn('invoice_type',['draft','proforma'])->whereDate('invoice_date','>=',$data['date_from'])->whereDate('invoice_date','<=',$data['date_to']);
        if(!empty($data['store_id'])) $invoices->where('store_id',$data['store_id']); elseif($allowed!==null) $invoices->whereIn('store_id',$allowed);
        $invoices->whereHas('store',function($q)use($currency){if($currency==='NIO') $q->where(fn($store)=>$store->whereIn('store_currency',['NIO','C$'])->orWhereNull('store_currency')); else $q->where('store_currency',$currency);});
        $rows=(clone $invoices)->with(['invoiceDetails','store'])->get(); $gross=(float)$rows->sum('total'); $discounts=(float)$rows->sum('discount'); $net=(float)$rows->sum('grand_total')-(float)$rows->sum('tax');
        $cogs=0.0; foreach($rows as $invoice) foreach($invoice->invoiceDetails as $line) $cogs+=(float)($line->cost??0)*(float)$line->quantity;
        $expenseQuery=OperatingExpense::where('organization_id',$this->orgId())->whereNotIn('status',['draft','cancelled'])->where('currency',$currency)->whereDate('document_date','>=',$data['date_from'])->whereDate('document_date','<=',$data['date_to']);
        if(!empty($data['store_id'])) $expenseQuery->where(function($q)use($data){$q->where('store_id',$data['store_id'])->orWhereNotNull('allocations');}); elseif($allowed!==null) $expenseQuery->where(function($q)use($allowed){$q->whereIn('store_id',$allowed)->orWhereNotNull('allocations');});
        $expenseRows=(clone $expenseQuery)->with('category')->get(); $expenseTotal=0.0; $expensesByCategory=[]; foreach($expenseRows as $expenseRow){$share=0.0;if(!empty($data['store_id'])) {if($expenseRow->store_id===$data['store_id']) $share=(float)$expenseRow->total; else foreach(($expenseRow->allocations??[]) as $allocation) if(($allocation['store_id']??null)===$data['store_id']) $share+=(float)$allocation['amount'];} elseif($expenseRow->store_id && ($allowed===null || in_array($expenseRow->store_id,$allowed,true))) $share=(float)$expenseRow->total; elseif(empty($expenseRow->store_id)){if($allowed===null) $share=(float)$expenseRow->total; else foreach(($expenseRow->allocations??[]) as $allocation) if(in_array($allocation['store_id']??null,$allowed,true)) $share+=(float)$allocation['amount'];} $expenseTotal+=$share; $categoryLabel=$expenseRow->category?->name??'Sin categoría'; $expensesByCategory[$categoryLabel]=($expensesByCategory[$categoryLabel]??0)+$share;}
        $cashCollected=0.0; foreach($rows as $invoice){if($invoice->invoice_status==='credit') continue; $rate=(float)($invoice->exchange_rate?:1); $paidNio=(float)$invoice->paid_in_nio; $paidUsd=(float)$invoice->paid_in_usd; $change=(float)data_get($invoice->payment_metadata,'change_nio',0); if($invoice->payment_method==='CASH') $paidNio-=$change; if($currency==='USD') $cashCollected+=$paidUsd+($paidNio/$rate); else $cashCollected+=$paidNio+($paidUsd*$rate); if(!$invoice->paid_in_nio && !$invoice->paid_in_usd && $invoice->invoice_status==='completed') $cashCollected+=(float)$invoice->grand_total;}
        $creditPayments=CreditDetail::whereNull('voided_at')->whereHas('credit',function($q)use($data,$allowed,$currency){$q->where('organization_id',$this->orgId())->whereHas('invoice',function($invoice)use($data,$allowed,$currency){$invoice->where('invoice_status','!=','canceled')->whereHas('store',function($store)use($currency){if($currency==='NIO') $store->where(fn($q)=>$q->whereIn('store_currency',['NIO','C$'])->orWhereNull('store_currency')); else $store->where('store_currency',$currency);}); if(!empty($data['store_id'])) $invoice->where('store_id',$data['store_id']); elseif($allowed!==null) $invoice->whereIn('store_id',$allowed);});})->whereDate('date','>=',$data['date_from'])->whereDate('date','<=',$data['date_to'])->sum('amount');
        $cashCollected+=(float)$creditPayments;
        $paymentQuery=OperatingExpensePayment::with('expense')->where('organization_id',$this->orgId())->whereDate('payment_date','>=',$data['date_from'])->whereDate('payment_date','<=',$data['date_to'])->whereHas('expense',function($q)use($data,$allowed,$currency){$q->where('status','!=','cancelled')->where('currency',$currency); if(!empty($data['store_id'])) $q->where(function($where)use($data){$where->where('store_id',$data['store_id'])->orWhereNotNull('allocations');}); elseif($allowed!==null) $q->where(function($where)use($allowed){$where->whereIn('store_id',$allowed)->orWhereNotNull('allocations');});});
        $cashExpenses=0.0; foreach($paymentQuery->get() as $payment){$linked=$payment->expense; if(!$linked) continue; if(empty($data['store_id'])){if($allowed===null || ($linked->store_id && in_array($linked->store_id,$allowed,true))) $cashExpenses+=(float)$payment->amount; else foreach(($linked->allocations??[]) as $allocation) if(in_array($allocation['store_id']??null,$allowed??[],true)) $cashExpenses+=(float)$payment->amount*((float)$allocation['amount']/(float)$linked->total);} elseif($linked->store_id===$data['store_id']) $cashExpenses+=(float)$payment->amount; else foreach(($linked->allocations??[]) as $allocation) if(($allocation['store_id']??null)===$data['store_id']) $cashExpenses+=(float)$payment->amount*((float)$allocation['amount']/(float)$linked->total);}
        $creditQuery=Credit::where('organization_id',$this->orgId())->where('credit_status','active')->where('debt','>',0)->whereHas('invoice',function($q)use($data,$allowed,$currency){$q->where('invoice_status','!=','canceled')->whereHas('store',function($store)use($currency){if($currency==='NIO') $store->where(fn($q)=>$q->whereIn('store_currency',['NIO','C$'])->orWhereNull('store_currency')); else $store->where('store_currency',$currency);})->whereDate('invoice_date','>=',$data['date_from'])->whereDate('invoice_date','<=',$data['date_to']); if(!empty($data['store_id'])) $q->where('store_id',$data['store_id']); elseif($allowed!==null) $q->whereIn('store_id',$allowed);});
        $creditOutstanding=(float)$creditQuery->sum('debt');
        return response()->json(['date_from'=>$data['date_from'],'date_to'=>$data['date_to'],'store_id'=>$data['store_id']??null,'currency'=>$currency,'sales_gross'=>round($gross,2),'discounts'=>round($discounts,2),'net_sales'=>round($net,2),'cogs'=>round($cogs,2),'gross_profit'=>round($net-$cogs,2),'expenses'=>round($expenseTotal,2),'expenses_by_category'=>collect($expensesByCategory)->map(fn($amount)=>round($amount,2))->all(),'operating_result'=>round($net-$cogs-$expenseTotal,2),'cash_collected'=>round($cashCollected,2),'cash_expenses'=>round($cashExpenses,2),'net_cash'=>round($cashCollected-$cashExpenses,2),'credit_outstanding'=>round($creditOutstanding,2),'cost_basis'=>'invoice_line_cost_snapshot']);
    }

    private function authorizePermission(string $permission): void
    { $user=Auth::user(); $isOwner=$user && $user->organization && $user->id===$user->organization->owner_id; if(!$isOwner){$exists=\Spatie\Permission\Models\Permission::where('name',$permission)->where('guard_name','web')->exists(); if(!$user || !$exists || !$user->hasPermissionTo($permission)) abort(403,'No autorizado.');} }

    private function validateAllocations(array $allocations,float $total): void
    {
        $sum=0.0; $seen=[]; $allowed=Auth::user()->allowedStoreIds();
        foreach($allocations as $row){$storeId=$row['store_id']??null; if(!$storeId || in_array($storeId,$seen,true)) throw ValidationException::withMessages(['allocations'=>'Las tiendas asignadas deben ser válidas y únicas.']); $seen[]=$storeId; if(!Store::where('organization_id',$this->orgId())->whereKey($storeId)->exists() || ($allowed!==null && !in_array($storeId,$allowed,true))) throw ValidationException::withMessages(['allocations'=>'Una tienda asignada no está disponible para esta organización o usuario.']); $sum+=(float)($row['amount']??0);}
        if(abs(round($sum,2)-round($total,2))>0.01) throw ValidationException::withMessages(['allocations'=>'La suma de las asignaciones debe coincidir con el total del gasto.']);
    }

    private function audit(OperatingExpense $expense,string $action,?array $before,?array $after): void
    { OperatingExpenseAudit::create(['organization_id'=>$this->orgId(),'expense_id'=>$expense->id,'user_id'=>Auth::id(),'action'=>$action,'before'=>$before,'after'=>$after]); }

    private function find(string $id): OperatingExpense {return OperatingExpense::where('organization_id',$this->orgId())->findOrFail($id);}
    private function validateScope(array $data): void
    {
        if(!empty($data['category_id']) && !ExpenseCategory::where('organization_id',$this->orgId())->whereKey($data['category_id'])->exists()) throw ValidationException::withMessages(['category_id'=>'Categoría no válida para esta organización.']);
        $allowed=Auth::user()->allowedStoreIds();
        if(!empty($data['store_id']) && (!Store::where('organization_id',$this->orgId())->whereKey($data['store_id'])->exists() || ($allowed!==null && !in_array($data['store_id'],$allowed,true)))) throw ValidationException::withMessages(['store_id'=>'Tienda no válida para esta organización o usuario.']);
        if(empty($data['store_id']) && $allowed!==null) throw ValidationException::withMessages(['store_id'=>'Este usuario debe asignar el gasto a una tienda autorizada.']);
        if(!empty($data['inventory_id'])) { $inventory=\App\Models\Inventory::where('organization_id',$this->orgId())->whereKey($data['inventory_id'])->first(); if(!$inventory) throw ValidationException::withMessages(['inventory_id'=>'Almacén no válido para esta organización.']); if(!empty($data['store_id']) && $inventory->store_id && $inventory->store_id!==$data['store_id']) throw ValidationException::withMessages(['inventory_id'=>'El almacén no pertenece a la tienda seleccionada.']); }
    }
}
