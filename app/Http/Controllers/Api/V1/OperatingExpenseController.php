<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashSession;
use App\Models\CashTransaction;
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
        $data = $request->validate(['date_from'=>'nullable|date','date_to'=>'nullable|date|after_or_equal:date_from','store_id'=>'nullable|uuid','category_id'=>'nullable|uuid','status'=>'nullable|in:draft,pending,partial,paid,cancelled','search'=>'nullable|string|max:120','pageSize'=>'nullable|integer|min:1|max:100']);
        $q = OperatingExpense::with(['category','payments'])->where('organization_id',$this->orgId());
        foreach (['store_id','category_id','status'] as $field) if (!empty($data[$field])) $q->where($field,$data[$field]);
        if (!empty($data['date_from'])) $q->whereDate('document_date','>=',$data['date_from']);
        if (!empty($data['date_to'])) $q->whereDate('document_date','<=',$data['date_to']);
        if (!empty($data['search'])) $q->where(function($s) use($data){$s->where('description','like','%'.$data['search'].'%')->orWhere('supplier','like','%'.$data['search'].'%')->orWhere('reference','like','%'.$data['search'].'%');});
        return response()->json($q->orderByDesc('document_date')->paginate($data['pageSize'] ?? 25));
    }

    public function store(Request $request)
    {
        $data=$request->validate(['category_id'=>'nullable|uuid','store_id'=>'nullable|uuid','inventory_id'=>'nullable|uuid','supplier'=>'nullable|string|max:255','beneficiary'=>'nullable|string|max:255','description'=>'required|string|max:500','reference'=>'nullable|string|max:120','currency'=>'nullable|in:NIO,USD','document_date'=>'required|date','due_date'=>'nullable|date|after_or_equal:document_date','subtotal'=>'required|numeric|min:0','tax'=>'nullable|numeric|min:0','total'=>'required|numeric|min:0','notes'=>'nullable|string|max:5000']);
        $this->validateScope($data);
        $subtotal=round((float)$data['subtotal'],2); $tax=round((float)($data['tax']??0),2); $total=round((float)$data['total'],2);
        if (abs(($subtotal+$tax)-$total)>0.01) throw ValidationException::withMessages(['total'=>'El total debe coincidir con subtotal más impuestos.']);
        $expense=OperatingExpense::create($data+['organization_id'=>$this->orgId(),'user_id'=>Auth::id(),'currency'=>$data['currency']??'NIO','tax'=>$tax,'paid_amount'=>0,'status'=>'pending']);
        $this->audit($expense,'created',null,$expense->toArray());
        return response()->json($expense->load(['category','payments']),201);
    }

    public function show(string $id)
    { return response()->json($this->find($id)->load(['category','payments'])); }

    public function update(Request $request,string $id)
    {
        $expense=$this->find($id); if($expense->status==='cancelled') return response()->json(['message'=>'No se puede editar un gasto anulado.'],422);
        if((float)$expense->paid_amount>0) return response()->json(['message'=>'No se puede modificar el documento después de registrar pagos.'],409);
        $before=$expense->toArray();
        $data=$request->validate(['category_id'=>'sometimes|nullable|uuid','store_id'=>'sometimes|nullable|uuid','inventory_id'=>'sometimes|nullable|uuid','supplier'=>'sometimes|nullable|string|max:255','beneficiary'=>'sometimes|nullable|string|max:255','description'=>'sometimes|required|string|max:500','reference'=>'sometimes|nullable|string|max:120','currency'=>'sometimes|in:NIO,USD','document_date'=>'sometimes|required|date','due_date'=>'sometimes|nullable|date','subtotal'=>'sometimes|required|numeric|min:0','tax'=>'sometimes|numeric|min:0','total'=>'sometimes|required|numeric|min:0','notes'=>'sometimes|nullable|string|max:5000']);
        $this->validateScope($data); $merged=array_merge($expense->only(['subtotal','tax','total']),$data); if(isset($data['subtotal'])||isset($data['tax'])||isset($data['total'])) if(abs(round((float)$merged['subtotal'],2)+round((float)$merged['tax'],2)-round((float)$merged['total'],2))>0.01) throw ValidationException::withMessages(['total'=>'El total debe coincidir con subtotal más impuestos.']);
        $expense->update($data); $this->audit($expense,'updated',$before,$expense->fresh()->toArray()); return response()->json($expense->fresh(['category','payments']));
    }

    public function destroy(string $id){return $this->cancel($id);}

    public function cancel(string $id)
    {
        $expense=$this->find($id); if((float)$expense->paid_amount>0) return response()->json(['message'=>'Un gasto con pagos no se puede anular sin conciliar primero esos pagos.'],409);
        $before=$expense->toArray(); $expense->status='cancelled'; $expense->cancelled_at=now(); $expense->save(); $this->audit($expense,'cancelled',$before,$expense->toArray()); return response()->json($expense);
    }

    public function payment(Request $request,string $id)
    {
        $data=$request->validate(['amount'=>'required|numeric|min:0.01','payment_date'=>'required|date','method'=>'required|string|in:cash,transfer,card,other','reference'=>'nullable|string|max:120','cash_session_id'=>'nullable|uuid']);
        return DB::transaction(function() use($data,$id){
            $expense=OperatingExpense::where('organization_id',$this->orgId())->lockForUpdate()->findOrFail($id);
            if($expense->status==='cancelled') throw ValidationException::withMessages(['expense'=>'El gasto está anulado.']);
            if($expense->currency!=='NIO' && !empty($data['cash_session_id'])) throw ValidationException::withMessages(['cash_session_id'=>'No se puede registrar en caja NIO un gasto en otra moneda.']);
            if(round((float)$expense->paid_amount+(float)$data['amount'],2)>round((float)$expense->total,2)+0.001) throw ValidationException::withMessages(['amount'=>'El pago supera el saldo pendiente.']);
            $cashTx=null;
            if(!empty($data['cash_session_id'])) {
                $session=CashSession::whereHas('store',fn($q)=>$q->where('organization_id',$this->orgId()))->where('status','open')->lockForUpdate()->findOrFail($data['cash_session_id']);
                if($session->user_id!==Auth::id()) abort(403,'La sesión de caja pertenece a otro usuario.');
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
        $data=$request->validate(['date_from'=>'required|date','date_to'=>'required|date|after_or_equal:date_from','store_id'=>'nullable|uuid']);
        if(!empty($data['store_id']) && !Store::where('organization_id',$this->orgId())->whereKey($data['store_id'])->exists()) abort(404);
        $invoices=Invoice::where('organization_id',$this->orgId())->whereIn('invoice_status',['completed','credit'])->whereNotIn('invoice_type',['draft','proforma'])->whereDate('invoice_date','>=',$data['date_from'])->whereDate('invoice_date','<=',$data['date_to']);
        if(!empty($data['store_id'])) $invoices->where('store_id',$data['store_id']);
        $rows=(clone $invoices)->with('invoiceDetails')->get(); $gross=(float)$rows->sum('total'); $discounts=(float)$rows->sum('discount'); $net=(float)$rows->sum('grand_total');
        $cogs=0.0; foreach($rows as $invoice) foreach($invoice->invoiceDetails as $line) $cogs+=(float)($line->cost??0)*(float)$line->quantity;
        $expenseQuery=OperatingExpense::where('organization_id',$this->orgId())->whereNotIn('status',['draft','cancelled'])->whereDate('document_date','>=',$data['date_from'])->whereDate('document_date','<=',$data['date_to']);
        if(!empty($data['store_id'])) $expenseQuery->where('store_id',$data['store_id']);
        $expenseTotal=(float)(clone $expenseQuery)->sum('total'); $cashExpenses=(float)(clone $expenseQuery)->sum('paid_amount');
        $cashCollected=0.0; foreach($rows as $invoice){$cashCollected+=(float)$invoice->paid_in_nio+(float)$invoice->paid_in_usd*(float)($invoice->exchange_rate?:1); if(!$invoice->paid_in_nio && !$invoice->paid_in_usd && $invoice->invoice_status==='completed') $cashCollected+=(float)$invoice->grand_total;}
        return response()->json(['date_from'=>$data['date_from'],'date_to'=>$data['date_to'],'store_id'=>$data['store_id']??null,'sales_gross'=>round($gross,2),'discounts'=>round($discounts,2),'net_sales'=>round($net,2),'cogs'=>round($cogs,2),'gross_profit'=>round($net-$cogs,2),'expenses'=>round($expenseTotal,2),'operating_result'=>round($net-$cogs-$expenseTotal,2),'cash_collected'=>round($cashCollected,2),'cash_expenses'=>round($cashExpenses,2),'net_cash'=>round($cashCollected-$cashExpenses,2),'credit_outstanding'=>round(max(0,$net-$cashCollected),2),'cost_basis'=>'invoice_line_cost_snapshot']);
    }

    private function audit(OperatingExpense $expense,string $action,?array $before,?array $after): void
    { OperatingExpenseAudit::create(['organization_id'=>$this->orgId(),'expense_id'=>$expense->id,'user_id'=>Auth::id(),'action'=>$action,'before'=>$before,'after'=>$after]); }

    private function find(string $id): OperatingExpense {return OperatingExpense::where('organization_id',$this->orgId())->findOrFail($id);}
    private function validateScope(array $data): void
    {
        if(!empty($data['category_id']) && !ExpenseCategory::where('organization_id',$this->orgId())->whereKey($data['category_id'])->exists()) throw ValidationException::withMessages(['category_id'=>'Categoría no válida para esta organización.']);
        if(!empty($data['store_id']) && !Store::where('organization_id',$this->orgId())->whereKey($data['store_id'])->exists()) throw ValidationException::withMessages(['store_id'=>'Tienda no válida para esta organización.']);
        if(!empty($data['inventory_id']) && !\App\Models\Inventory::where('organization_id',$this->orgId())->whereKey($data['inventory_id'])->exists()) throw ValidationException::withMessages(['inventory_id'=>'Almacén no válido para esta organización.']);
    }
}
