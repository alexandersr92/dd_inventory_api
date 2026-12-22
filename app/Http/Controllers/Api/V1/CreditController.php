<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Credit;
use App\Models\CreditDetail;
use Illuminate\Http\Request;
use App\Http\Resources\CreditCollection;
use App\Http\Resources\CreditByClientCollection;
use App\Http\Resources\CreditResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
class CreditController extends Controller
{
    use \Illuminate\Foundation\Auth\Access\AuthorizesRequests;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) 
    {
        $this->authorize('viewAny', Credit::class);
        $orgId = Auth::user()->organization_id;
        $per_page = $request->query('per_page', 20);
        $credits = Credit::where('organization_id', $orgId)->with(['client', 'invoice'])->paginate($per_page);
        return new CreditCollection($credits);
    }

    public function searchActive(Request $request)
    {
        $this->authorize('viewAny', Credit::class);

        $orgId = Auth::user()->organization_id;
        $search = $request->query('search');

        // Solo créditos activos
        $query = Credit::where('organization_id', $orgId)
            ->outstanding();

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('client', function ($qc) use ($search) {
                    $qc->where('name', 'like', '%' . $search . '%');
                })
                ->orWhereHas('invoice', function ($qi) use ($search) {
                    $qi->where('invoice_number', 'like', '%' . $search . '%');
                })
                ->orWhere('credit_number', 'like', '%' . $search . '%');
            });
        }

        $credits = $query->with(['client', 'invoice'])->limit(20)->get();

        $simplified = $credits->map(function ($credit) {
            return [
                'id' => $credit->id,
                'credit_number' => $credit->credit_number ?? 'CR-PENDIENTE',
                'client_name' => $credit->client->name ?? 'Cliente Desconocido',
                'invoice_number' => $credit->invoice->invoice_number ?? 'N/A',
                'total' => $credit->total,
                'debt' => $credit->debt,
                'created_at' => $credit->created_at ? $credit->created_at->toDateString() : '',
            ];
        });

        return response()->json($simplified, 200);
    }

    public function indexByClient(Request $request)
    {
        $this->authorize('viewAny', Credit::class);

        $orgId = Auth::user()->organization_id;
        $sort = $request->query('sort_by', 'created_at');
        $storeId = $request->query('store_id');
        $clientId = $request->query('client_id');
        $order = $request->query('order', 'asc');
        $creditStatus = $request->query('credit_status', 'all');
        $search = $request->query('search');

        // Base query
        $query = Credit::where('organization_id', $orgId);

        if ($storeId) {
            $query->where('store_id', $storeId);
        }

        if ($clientId) {
            $query->where('client_id', $clientId);
        }

        if ($creditStatus === 'active') {
            $query->outstanding();
        } elseif ($creditStatus === 'paid') {
            $query->settled();
        } elseif ($creditStatus !== 'all') {
            $query->where('credit_status', $creditStatus);
        }

        if ($search) {
            $query->whereHas('client', function ($q) use ($search) {
                $q->where('name', 'like', '%' . $search . '%');
            });
        }

        // Cargar relaciones necesarias
        $credits = $query->with(['client', 'invoice:id,invoice_status'])->get();

        // Agrupar por cliente
        $groupedCredits = $credits->groupBy('client_id')->map(function ($clientCredits) {
            $firstCredit = $clientCredits->first();
            $pending = $clientCredits->filter(fn ($c) => $c->effectiveStatus() === 'active' && $c->debt > 0);
            $paid = $clientCredits->filter(fn ($c) => $c->effectiveStatus() === 'paid' && $c->debt == 0);
            return (object) [
                'client_id'     => $firstCredit->client->id,
                'client_name'   => $firstCredit->client->name,
                'invoices_qty'  => $clientCredits->count(),
                'total_debt'    => $pending->sum('debt'),
                'total_paid'    => $paid->count(),
                'total_unpaid'  => $pending->count(),
                'created_at'    => $firstCredit->created_at,
                'updated_at'    => $firstCredit->updated_at,
            ];
        })->values();

        // Ordenar
        $groupedCredits = $groupedCredits->sortBy($sort, SORT_REGULAR, $order === 'desc')->values();

        return new CreditByClientCollection($groupedCredits);
    }

    public function indexByClientID($client_id)
    {
        $this->authorize('viewAny', Credit::class);

        $orgId = Auth::user()->organization_id;
        $show = request()->query('show', 'all');
        $per_page = request()->query('per_page', 20);
        $sort = request()->query('sort', 'created_at');
        $order = request()->query('order', 'asc');
    
        $credits = Credit::where('organization_id', $orgId)
            ->where('client_id', $client_id)
            ->when(request()->query('store_id'), fn ($q, $storeId) => $q->where('store_id', $storeId))
            ->when($show, function ($query) use ($show) {
                if ($show === 'all') {
                    return $query;
                } elseif ($show === 'active') {
                    return $query->outstanding();
                } elseif ($show === 'paid') {
                    return $query->settled();
                }
            })
            ->with(['client', 'invoice'])
            ->orderBy($sort, $order)
            ->orderBy('id')
            ->paginate($per_page);   // Paginación
    
        return new CreditCollection($credits);
    }

    /**
     * Display the specified resource.
     */
    public function show(Credit $credit)
    {
        $this->authorize('view', $credit);

        return new CreditResource($credit);
    }

    /**
     * payment the specified resource in storage.
     */
    public function payment(Request $request)
    {
        $this->authorize('payment', Credit::class);

        $orgID = Auth::user()->organization_id;
        $ids = $request->credits_id;
        if (is_string($ids)) {
            $ids = json_decode($ids);
        }
        if (!is_array($ids) || !$ids || array_filter($ids, 'is_string') !== $ids
            || count(array_unique($ids)) !== count($ids)) {
            return response()->json(['message' => 'Selecciona créditos válidos sin repetir.'], 400);
        }

        $amount = is_numeric($request->amount) ? (int) round($request->amount * 100) : 0;
        if ($amount <= 0) {
            return response()->json(['message' => 'El monto debe ser positivo.'], 400);
        }

        return DB::transaction(function () use ($ids, $orgID, $amount, $request) {
            // Bloquear en orden estable y validar el lote completo antes del primer abono.
            $credits = Credit::where('organization_id', $orgID)->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if (count($credits) !== count($ids) || array_diff($ids, $credits->keys()->all())) {
                return response()->json(['message' => 'Crédito no encontrado.'], 404);
            }

            $credits->load('invoice');
            $balances = [];
            foreach ($credits as $credit) {
                $balances[$credit->id] = (int) round($credit->debt * 100);
                if (!$credit->invoice || $credit->effectiveStatus() !== 'active' || $balances[$credit->id] <= 0) {
                    return response()->json(['message' => 'Solo se puede abonar a créditos activos con saldo pendiente.'], 409);
                }
            }

            if ($amount > array_sum($balances)) {
                return response()->json(['message' => 'El monto de pago excede el saldo pendiente total de los créditos seleccionados.'], 400);
            }

            // Distribuir en el orden indicado por el usuario, en centavos.
            foreach ($ids as $id) {
                if ($amount === 0) {
                    break;
                }
                $credit = $credits[$id];
                $applied = min($amount, $balances[$id]);
                $amount -= $applied;
                $credit->debt = ($balances[$id] - $applied) / 100;
                if ($applied === $balances[$id]) {
                    $credit->credit_status = 'paid';
                }
                $credit->save();
                $credit->creditDetails()->create([
                    'amount' => $applied / 100,
                    'date' => now()->toDateString(),
                    'note' => $request->notes ?? $request->note,
                    'seller_id' => $request->seller_id,
                    'payment_method' => $request->payment_method ?? 'CASH',
                    'payment_metadata' => $request->payment_metadata,
                    'cash_session_id' => $request->cash_session_id,
                ]);
            }

            return response()->json(array_map(fn ($id) => new CreditResource($credits[$id]), $ids));
        });
    }

    /**
     * Anula un abono (pago de crédito). Anulación suave y auditable: NO borra el
     * registro, marca voided_at y restaura la deuda del crédito. El abono anulado
     * deja de contar en el arqueo de caja de sesiones ABIERTAS; las cajas ya
     * cerradas no se recalculan (su arqueo queda congelado).
     */
    public function voidPayment(Request $request, $id)
    {
        $this->authorize('payment', Credit::class);

        $orgID = Auth::user()->organization_id;

        // SEGURIDAD (TOCTOU): antes voided_at se chequeaba FUERA de la transacción
        // y solo se bloqueaba la fila credit -> dos anulaciones concurrentes
        // restauraban la deuda dos veces. Ahora el detalle se bloquea
        // (lockForUpdate) y se re-chequea voided_at DENTRO de la transacción.
        $result = DB::transaction(function () use ($id, $orgID, $request) {
            $detail = CreditDetail::whereHas('credit', function ($q) use ($orgID) {
                $q->where('organization_id', $orgID);
            })->lockForUpdate()->find($id);

            if (!$detail) {
                return ['status' => Response::HTTP_NOT_FOUND, 'message' => 'Abono no encontrado.', 'credit_id' => null];
            }

            if ($detail->voided_at) {
                return ['status' => Response::HTTP_CONFLICT, 'message' => 'Este abono ya fue anulado.', 'credit_id' => $detail->credit_id];
            }

            $credit = Credit::where('id', $detail->credit_id)
                ->where('organization_id', $orgID)
                ->lockForUpdate()
                ->first();

            if (!$credit || $credit->effectiveStatus() === 'canceled') {
                return ['status' => Response::HTTP_CONFLICT, 'message' => 'No se puede restaurar deuda de una factura anulada.', 'credit_id' => $detail->credit_id];
            }

            // Restaurar la deuda sin exceder el total del crédito. Si estaba
            // saldado, vuelve a estar activo porque ahora debe de nuevo.
            $credit->debt = min((float) $credit->total, (float) $credit->debt + (float) $detail->amount);
            if ($credit->credit_status === 'paid' && $credit->debt > 0) {
                $credit->credit_status = 'active';
            }
            $credit->save();

            $detail->voided_at = now();
            $detail->voided_by = Auth::id();
            $detail->void_reason = $request->input('reason');
            $detail->save();

            return ['status' => Response::HTTP_OK, 'message' => null, 'credit_id' => $detail->credit_id];
        });

        if ($result['status'] !== Response::HTTP_OK) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        $credit = Credit::where('id', $result['credit_id'])->where('organization_id', $orgID)->first();

        return response()->json([
            'message' => 'Abono anulado. La deuda del crédito fue restaurada.',
            'credit' => $credit ? new CreditResource($credit) : null,
        ], Response::HTTP_OK);
    }

}
