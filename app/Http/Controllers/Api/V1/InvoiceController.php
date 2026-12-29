<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\InventoryDetail;
use App\Models\CreditDetail;
use App\Models\Invoice;
use App\Models\Store;
use App\Models\Setting;
use Illuminate\Http\Request;
use App\Http\Resources\InvoiceCollection;
use App\Http\Resources\InvoiceResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\JsonResponse;
use App\Http\Requests\StoreInvoiceRequest;
use App\Services\InventoryMovementService;

use Maatwebsite\Excel\Facades\Excel;
use App\Exports\InvoiceExport;

class InvoiceController extends Controller
{
    use \Illuminate\Foundation\Auth\Access\AuthorizesRequests;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);
        $orgId = Auth::user()->organization_id;
        $per_page = $request->query('per_page', 20);
        $store_id = $request->query('store_id');
        $date_from = $request->query('date_from') ? $request->query('date_from') . ' 00:00:00' : null;
        $date_to = $request->query('date_to') ? $request->query('date_to') . ' 23:59:59' : null;
        $number_invoice_from = $request->query('number_invoice_from');
        $number_invoice_to = $request->query('number_invoice_to');
        $invoice_status = $request->query('invoice_status');
        $client_name = $request->query('client_name');
        $method = $request->query('method');
        $seller_id = $request->query('seller_id');

        $search = $request->query('search');

        $query = Invoice::where('organization_id', $orgId);

        // SEGURIDAD: restringir a las tiendas asignadas del usuario. null = ve todas
        // (owner o store.index). Antes solo se filtraba por organization_id, así que
        // un usuario de la tienda A veía las ventas de todas las tiendas.
        $allowedStoreIds = Auth::user()->allowedStoreIds();
        if ($allowedStoreIds !== null) {
            if ($store_id !== null && !in_array($store_id, $allowedStoreIds, true)) {
                return response()->json(['message' => 'No autorizado para esta tienda.'], Response::HTTP_FORBIDDEN);
            }
            $query->whereIn('store_id', $allowedStoreIds);
        }

        // Agregar filtro por tienda
        if ($store_id) {
            $query->where('store_id', $store_id);
        }
        
        // Agregar filtro por método de pago
        if ($method === 'TRANSFER') {
            $query->whereIn('payment_method', ['TRANSFER', 'BACS']);
        } elseif ($method) {
            $query->where('payment_method', $method);
        }
        
        // Agregar filtro por rango de fechas
        if ($date_from && $date_to) {
            $query->whereBetween('created_at', [$date_from, $date_to]);
        } elseif ($date_from) {
            $query->where('created_at', '>=', $date_from);
        } elseif ($date_to) {
            $query->where('created_at', '<=', $date_to);
        }
        
        // Agregar filtro por búsqueda
        if (is_string($search) && trim($search) !== '') {
            $search = trim($search);
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', '%' . $search . '%')
                  ->orWhere('client_name', 'like', '%' . $search . '%');
            });
        }
        
        // Agregar filtro por rango de números de factura
        if ($number_invoice_from && $number_invoice_to && $store_id) {
            $prefix = Store::where('id', $store_id)->first()->invoice_prefix;
            $number_invoice_from = $prefix . '-' . str_pad($number_invoice_from, 6, '0', STR_PAD_LEFT);
            $number_invoice_to = $prefix . '-' . str_pad($number_invoice_to, 6, '0', STR_PAD_LEFT);
            $query->whereBetween('invoice_number', [$number_invoice_from, $number_invoice_to]);
        } elseif ($number_invoice_from && $store_id) {
            $prefix = Store::where('id', $store_id)->first()->invoice_prefix;
            $number_invoice_from = $prefix . '-' . str_pad($number_invoice_from, 6, '0', STR_PAD_LEFT);
            $query->where('invoice_number', '>=', $number_invoice_from);
        } elseif ($number_invoice_to && $store_id) {
            $prefix = Store::where('id', $store_id)->first()->invoice_prefix;
            $number_invoice_to = $prefix . '-' . str_pad($number_invoice_to, 6, '0', STR_PAD_LEFT);
            $query->where('invoice_number', '<=', $number_invoice_to);
        }

        if($client_name) {
            $query->where('client_name', 'like', '%' . $client_name . '%');
        }
        
        // Validar si falta el store_id cuando se filtra por número de factura
        if (($number_invoice_from || $number_invoice_to) && !$store_id) {
            return response()->json(['message' => 'Store ID is required when searching by invoice number.'], 400);
        }

        if($invoice_status) {
            $query->where('invoice_status', $invoice_status);
            if ($invoice_status === 'draft') {
                $query->whereNull('converted_invoice_id');
            }
        } else {
            $query->whereNotIn('invoice_status', ['proforma', 'draft']);
        }

     
        if($seller_id) {
            $query->where('seller_id', $seller_id);
        }

        $cash_session_id = $request->query('cash_session_id');
        if ($cash_session_id) {
            $query->where('cash_session_id', $cash_session_id);
        }


    
        // Agregar opción de ordenamiento
        $sort_by = $request->query('sort_by', 'created_at'); // Valor por defecto: created_at
        // Mantener compatibilidad: antes de aceptar `order`, el listado efectivo era ascendente.
        // Los clientes que necesiten recientes primero deben enviar explícitamente `order=desc`.
        $order = $request->query('order', 'asc');
        $allowed_sort_fields = ['grand_total', 'created_at', 'client_name', 'invoice_number'];

        if (!in_array($sort_by, $allowed_sort_fields, true) || !in_array($order, ['asc', 'desc'], true)) {
            return response()->json(['message' => 'Invalid sort field or direction.'], 400);
        }

        $summary = null;
        if ($request->boolean('include_summary') && !in_array($invoice_status, ['proforma', 'draft'], true)) {
            // Compute once over the authorized set, before loading page relationships.
            $totals = (clone $query)->toBase()->selectRaw("
                COUNT(CASE WHEN invoice_status IN ('completed', 'credit') THEN 1 END) AS valid_count,
                COALESCE(SUM(CASE WHEN invoice_status IN ('completed', 'credit') THEN grand_total END), 0) AS valid_amount,
                COUNT(CASE WHEN invoice_status = 'canceled' THEN 1 END) AS canceled_count,
                COALESCE(SUM(CASE WHEN invoice_status = 'canceled' THEN grand_total END), 0) AS canceled_amount
            ")->first();
            $summary = [
                'valid_count' => (int) $totals->valid_count,
                'valid_amount' => $totals->valid_amount,
                'canceled_count' => (int) $totals->canceled_count,
                'canceled_amount' => $totals->canceled_amount,
                'currency' => 'C$',
            ];
        }

        $Invoice = $query->with(['client', 'seller', 'invoiceDetails'])
            ->orderBy($sort_by, $order)->orderBy('id', $order)->paginate($per_page);
        $response = new InvoiceCollection($Invoice);
        return $summary === null ? $response : $response->additional(['summary' => $summary]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreInvoiceRequest $request)
    {
        $this->authorize('create', Invoice::class);

        // Idempotencia para sincronización offline: si la factura ya fue creada
        // con esta referencia, devolver la existente en lugar de duplicarla.
        if ($request->filled('offline_reference')) {
            $existing = Invoice::where('offline_reference', $request->offline_reference)
                ->where('organization_id', Auth::user()->organization_id)
                ->first();

            if ($existing) {
                $existing->load('client');
                return new InvoiceResource($existing);
            }
        }

        // Límite de facturación mensual del plan. Aplica TAMBIÉN a las facturas
        // offline: son ventas reales y cuentan para el cupo. Antes el chequeo se
        // saltaba con is_offline=true — un flag controlado por el cliente —, así
        // que cualquiera podía facturar ilimitado gratis marcando todo como
        // offline. Si un negocio necesita más, actualiza su plan.
        $organization = \App\Models\Organization::find(Auth::user()->organization_id);
        if ($organization && !\App\Services\PlanLimits::for($organization)->canCreateInvoice()) {
            return response()->json([
                'message' => 'Has alcanzado el límite de facturas mensuales de tu plan. Actualiza tu plan para seguir facturando.',
                'error_code' => 'PLAN_LIMIT_INVOICES',
            ], Response::HTTP_FORBIDDEN);
        }

        $lockKey = 'create_invoice_' . Auth::id() . '_' . md5(json_encode($request->all()));
        $lock = Cache::lock($lockKey, 5); // Bloqueo de 5 segundos para evitar doble envío

        if (!$lock->get()) {
            return response()->json(['message' => 'Esta factura ya está siendo procesada o ya fue enviada.'], 422);
        }

        DB::beginTransaction();
        try {
            $result = $this->storeInternal($request);
            if ($result instanceof \Illuminate\Http\JsonResponse) {
                DB::rollBack();
                $lock->release();
                return $result;
            }
            DB::commit();

            // Disparar eventos de notificación después del commit exitoso
            $invoice = $result->resource;
            $invoice->load('credit');
            event(new \App\Events\InvoiceCreated($invoice));

            if ($invoice->credit) {
                event(new \App\Events\CreditCreated($invoice->credit));
            }

            return $result;
        } catch (\Throwable $e) {
            DB::rollBack();
            $lock->release();

            // Carrera residual de idempotencia: otro proceso insertó la misma
            // offline_reference entre el check inicial y el create. Tras el
            // rollback (fuera de la transacción) la fila commiteada ya es visible.
            if (
                $e instanceof \Illuminate\Database\QueryException &&
                $e->getCode() === '23000' &&
                $request->filled('offline_reference')
            ) {
                $existing = Invoice::where('offline_reference', $request->offline_reference)
                    ->where('organization_id', Auth::user()->organization_id)
                    ->first();

                if ($existing) {
                    $existing->load('client');
                    return new InvoiceResource($existing);
                }
            }

            report($e);
            return response()->json(['message' => 'Error al procesar la factura.', 'error' => $e->getMessage()], 500);
        }
    }

    protected function storeInternal(StoreInvoiceRequest $request)
    {
        $isCredit = filter_var($request->isCredit, FILTER_VALIDATE_BOOLEAN)
            || in_array(strtoupper($request->payment_method ?? ''), ['CREDIT', 'CREDITO']);

        if ($isCredit && empty($request->client_id)) {
            return response()->json(['message' => 'Debe seleccionar un cliente registrado para crear una factura a crédito.'], 400);
        }

        if ($request->payment_method === 'MULTIPLE') {
            $metadata = $request->payment_metadata;
            if (!is_array($metadata) || !isset($metadata['payments']) || !is_array($metadata['payments'])) {
                return response()->json(['message' => 'Los metadatos de pago múltiple son requeridos y deben ser válidos.'], 400);
            }

            $totalPayments = 0.0;
            foreach ($metadata['payments'] as $pay) {
                if (!isset($pay['amount']) || !is_numeric($pay['amount']) || $pay['amount'] < 0) {
                    return response()->json(['message' => 'Cada método de pago debe especificar un monto numérico positivo.'], 400);
                }
                $totalPayments += (float) $pay['amount'];

                if (($pay['method'] ?? '') === 'TRANSFER') {
                    if (empty($pay['bank']) || empty($pay['reference'])) {
                        return response()->json(['message' => 'Los pagos por transferencia deben incluir el banco de origen y la referencia.'], 400);
                    }
                }

                if (($pay['method'] ?? '') === 'CARD') {
                    if (empty($pay['card_last_four']) || empty($pay['reference'])) {
                        return response()->json(['message' => 'Los pagos con tarjeta deben incluir los últimos 4 dígitos y la referencia.'], 400);
                    }
                }
            }

            $grandTotal = (float) $request->grand_total;
            if ($totalPayments < $grandTotal - 0.05) {
                return response()->json(['message' => 'La suma de los métodos de pago (C$ ' . number_format($totalPayments, 2) . ') es menor al total de la factura (C$ ' . number_format($grandTotal, 2) . ').'], 400);
            }
        }

        $orgId = Auth::user()->organization_id;
        $userID = Auth::id();

        $isProforma = filter_var($request->is_proforma, FILTER_VALIDATE_BOOLEAN) || $request->invoice_status === 'proforma' || $request->payment_method === 'PROFORMA';
        $isDraft = filter_var($request->is_draft, FILTER_VALIDATE_BOOLEAN) || $request->invoice_status === 'draft';

        if ($isProforma) {
            $allowProformas = filter_var(
                Setting::where('organization_id', $orgId)->where('key', 'allow_proformas')->value('value'),
                FILTER_VALIDATE_BOOLEAN
            );
            if (!$allowProformas) {
                return response()->json([
                    'message' => 'La organización no tiene habilitada la creación de proformas.'
                ], 422);
            }
        }

        if ($isDraft) {
            $allowDrafts = filter_var(
                Setting::where('organization_id', $orgId)->where('key', 'allow_invoice_drafts')->value('value'),
                FILTER_VALIDATE_BOOLEAN
            );
            if (!$allowDrafts) {
                return response()->json([
                    'message' => 'La organización no tiene habilitada la creación de borradores.'
                ], 422);
            }
        }

        $draftToClose = null;
        if ($request->filled('draft_id')) {
            if ($isDraft) {
                return response()->json(['message' => 'El borrador ya existe. Usa la opción de actualizarlo.'], 422);
            }

            $allowedStores = Auth::user()->allowedStoreIds();
            if ($allowedStores !== null && !in_array($request->store_id, $allowedStores, true)) {
                return response()->json(['message' => 'No autorizado para esta tienda.'], 403);
            }

            $draftToClose = Invoice::where('organization_id', $orgId)
                ->where('store_id', $request->store_id)
                ->where('invoice_status', 'draft')
                ->lockForUpdate()
                ->find($request->draft_id);

            if (!$draftToClose || $draftToClose->converted_invoice_id !== null) {
                return response()->json(['message' => 'El borrador ya fue facturado o ya no está disponible.'], 409);
            }

            if ($request->has('draft_version') && $request->draft_version !== data_get($draftToClose->payment_metadata, 'draft.version')) {
                return response()->json(['message' => 'Otro usuario actualizó el borrador. Vuelve a abrirlo antes de facturar.'], 409);
            }
        }

        $store = Store::where('id', $request->store_id)->lockForUpdate()->firstOrFail();
        $allowNegativeStock = true;

        // Resolver ID de inventario por defecto
        $defaultInventoryId = $request->inventory_id;
        if (!$defaultInventoryId) {
            // Intentar buscar de woocommerce_integrations
            $integration = DB::table('woocommerce_integrations')
                ->where('organization_id', $orgId)
                ->where('store_id', $request->store_id)
                ->where('status', true)
                ->first();
            if ($integration) {
                $defaultInventoryId = $integration->inventory_id;
            } else {
                // Intentar buscar de inventory_store
                $invStore = DB::table('inventory_store')
                    ->where('store_id', $request->store_id)
                    ->first();
                if ($invStore) {
                    $defaultInventoryId = $invStore->inventory_id;
                } else {
                    // Intentar buscar primer inventario de la organización
                    $firstInv = DB::table('inventories')
                        ->where('organization_id', $orgId)
                        ->first();
                    if ($firstInv) {
                        $defaultInventoryId = $firstInv->id;
                    }
                }
            }
        }
        $productArray = is_array($request->products)
            ? $request->products
            : json_decode($request->products, true, 512, JSON_THROW_ON_ERROR);

        // Resolve product prices and promotions on the server, never from a submitted price.
        $productArray = app(\App\Services\ProductPricingService::class)->apply(
            $productArray, $orgId, $request->client_id, $request->invoice_date, $defaultInventoryId, $request->store_id
        );

        $hasFreeItems = false;
        foreach ($productArray as $p) {
            if (($p['item_type'] ?? '') === 'free') {
                $hasFreeItems = true;
                break;
            }
        }

        if ($hasFreeItems) {
            $allowFree = filter_var(
                Setting::where('organization_id', $orgId)->where('key', 'allow_free_invoice_items')->value('value'),
                FILTER_VALIDATE_BOOLEAN
            );
            if (!$allowFree) {
                return response()->json([
                    'message' => 'La organización no tiene habilitada la facturación de conceptos libres.'
                ], 422);
            }
        }

        $processedProducts = [];
        foreach ($productArray as $product) {
            $qty = $product['quantity'];
            $price = $product['price'] ?? 0;
            $itemType = $product['item_type'] ?? 'product';

            if ($itemType === 'free') {
                $description = trim($product['description'] ?? $product['name'] ?? '');
                if ($description === '') {
                    return response()->json(['message' => 'La descripción es obligatoria para conceptos libres.'], 422);
                }
                if (!is_numeric($qty) || $qty <= 0) {
                    return response()->json(['message' => 'La cantidad para conceptos libres debe ser mayor a 0.'], 422);
                }
                if (!is_numeric($price) || $price < 0) {
                    return response()->json(['message' => 'El precio para conceptos libres no puede ser negativo.'], 422);
                }
                $cost = isset($product['cost']) && is_numeric($product['cost']) ? (float)$product['cost'] : 0.0;
                if ($cost < 0) {
                    return response()->json(['message' => 'El costo para conceptos libres no puede ser negativo.'], 422);
                }

                $processedProducts[] = [
                    'item_type' => 'free',
                    'description' => $description,
                    'product_id' => null,
                    'inventory_id' => null,
                    'quantity' => (float)$qty,
                    'price' => (float)$price,
                    'cost' => $cost,
                    'total' => $product['total'] ?? ($price * $qty),
                    'discount' => $product['discount'] ?? 0,
                    'tax' => $product['tax'] ?? 0,
                    'grand_total' => $product['grand_total'] ?? ($price * $qty),
                    'price_tier' => $product['price_tier'] ?? 'retail',
                    'wholesale_tier_id' => $product['wholesale_tier_id'] ?? null,
                    'promotion_id' => $product['promotion_id'] ?? null,
                    'pricing_snapshot' => $product['pricing_snapshot'] ?? null,
                ];
                continue;
            }

            $prodId = $product['product_id'] ?? null;
            $invId = $product['inventory_id'] ?? $defaultInventoryId;

            // Si se proporciona SKU en lugar de ID (WooCommerce)
            if (empty($prodId) && !empty($product['sku'])) {
                $sku = $product['sku'];
                $productObj = Product::where('organization_id', $orgId)
                    ->where('sku', $sku)
                    ->first();

                if (!$productObj) {
                    // Crear automáticamente producto comodín/genérico para WooCommerce
                    $productName = $product['name'] ?? 'Producto WooCommerce ' . $sku;
                    $productObj = Product::create([
                        'organization_id' => $orgId,
                        'sku' => $sku,
                        'name' => $productName,
                        'price' => $price,
                        'cost' => 0,
                        'status' => 'active',
                    ]);
                }

                $prodId = $productObj->id;

                // Asegurar que exista el detalle de inventario
                $detailObj = InventoryDetail::where('product_id', $prodId)
                    ->where('inventory_id', $invId)
                    ->first();
                if (!$detailObj) {
                    InventoryDetail::create([
                        'product_id' => $prodId,
                        'inventory_id' => $invId,
                        'quantity' => 0,
                    ]);
                }
            }

            $processedProducts[] = [
                'item_type' => $itemType === 'gift' ? 'gift' : 'product',
                'description' => null,
                'product_id' => $prodId,
                'inventory_id' => $invId,
                'quantity' => $qty,
                'price' => $price,
                'cost' => Product::find($prodId)?->cost ?? 0,
                'total' => $product['total'] ?? ($price * $qty),
                'discount' => $product['discount'] ?? 0,
                'tax' => $product['tax'] ?? 0,
                'grand_total' => $product['grand_total'] ?? ($price * $qty),
                'price_tier' => $product['price_tier'] ?? 'retail',
                    'wholesale_tier_id' => $product['wholesale_tier_id'] ?? null,
                'promotion_id' => $product['promotion_id'] ?? null,
                'pricing_snapshot' => $product['pricing_snapshot'] ?? null,
            ];
        }

        $totalItems = 0;

        // Gifts must come from real stock, including when qualifying and reward rows
        // share a product/inventory (e.g. 2x1). Lock those rows before the sale.
        if (!$isDraft && !$isProforma) {
            $byStock = collect($processedProducts)->filter(fn ($line) => !empty($line['product_id']))
                ->groupBy(fn ($line) => $line['inventory_id'].'|'.$line['product_id']);
            foreach ($byStock as $lines) {
                if (!$lines->contains(fn ($line) => ($line['item_type'] ?? '') === 'gift')) continue;
                $first = $lines->first();
                $stock = InventoryDetail::where('inventory_id', $first['inventory_id'])->where('product_id', $first['product_id'])->lockForUpdate()->first();
                $needed = $lines->sum(fn ($line) => max(0, (float) $line['quantity']));
                if (!$stock || (float) $stock->quantity < $needed) {
                    return response()->json(['message' => 'No hay existencias suficientes para entregar la regalía.'], 422);
                }
            }
        }

        foreach ($processedProducts as $product) {
            $quantity = $product['quantity'];
            $totalItems += abs($quantity); // total de unidades

            if (($product['item_type'] ?? 'product') === 'free') {
                continue;
            }

            $productObj = InventoryDetail::with('product')
                ->where('product_id', $product['product_id'])
                ->where('inventory_id', $product['inventory_id'])
                ->first();

            if (!$productObj) {
                return response()->json(['message' => 'Producto no encontrado en el inventario.'], 404);
            }

            if ($quantity > 0 && $productObj->quantity < $quantity && !$allowNegativeStock) {
                return response()->json([
                    'message' => 'Producto sin stock suficiente.',
                    'product_name' => $productObj->product->name ?? 'N/A',
                    'quantity_available' => $productObj->quantity,
                    'quantity_requested' => $quantity
                ], 400);
            }
        }

        $nextInvoiceNumber = $store->invoice_number + 1;
        $nextProformaNumber = $store->proforma_number + 1;
        $isProforma = $isProforma && !$isDraft;
        $numberToCheck = $isProforma ? $nextProformaNumber : $nextInvoiceNumber;

        do {
            $invoiceNumber = $isProforma
                ? 'PRO-' . str_pad($numberToCheck, 6, '0', STR_PAD_LEFT)
                : ($store->invoice_prefix
                    ? $store->invoice_prefix . '-' . str_pad($numberToCheck, 6, '0', STR_PAD_LEFT)
                    : str_pad($numberToCheck, 6, '0', STR_PAD_LEFT));

            $exists = Invoice::where('store_id', $request->store_id)
                ->where('invoice_number', $invoiceNumber)
                ->exists();

            if ($exists) {
                $numberToCheck++;
            }
        } while ($exists);

        $invoiceData = $request->only([
            'client_id',
            'seller_id',
            'store_id',
            'invoice_date',
            'invoice_note',
            'client_name',
            'discount',
            'tax',
            'grand_total',
            'payment_method',
            'payment_date',
            'payment_metadata',
            'source'
        ]);

        $source = $request->input('source', 'POS');
        $invoiceData['source'] = $source;

        if ($source === 'ECOMMERCE') {
            $invoiceData['seller_id'] = null;
        } else {
            $invoiceData['seller_id'] = $request->seller_id ?? Auth::user()->seller_id;
        }

        $invoiceData['invoice_number'] = $invoiceNumber;
        $invoiceData['total'] = $totalItems;
        $hasServerPricing = collect($processedProducts)->contains(fn ($line) =>
            !empty($line['promotion_id']) || ($line['price_tier'] ?? 'retail') === 'wholesale' || ($line['item_type'] ?? '') === 'gift'
        );
        if ($hasServerPricing || $request->filled('pricing_expected_total')) {
            $calculatedGrandTotal = max(0, round(
                array_sum(array_map(fn ($line) => (float) ($line['grand_total'] ?? 0), $processedProducts))
                + (float) ($request->tax ?? 0) - (float) ($request->discount ?? 0),
                2
            ));
            if ($request->filled('pricing_expected_total') && abs((float)$request->pricing_expected_total - $calculatedGrandTotal) > 0.01) {
                return response()->json(['message' => 'El total cambió. Confirma los precios actualizados antes de facturar.', 'error_code' => 'PRICING_CHANGED'], 409);
            }
            $invoiceData['grand_total'] = $calculatedGrandTotal;
            $request->merge(['grand_total' => $calculatedGrandTotal]);
            if ($request->payment_method === 'MULTIPLE') {
                $payments = collect($request->input('payment_metadata.payments', []))->sum(fn ($payment) => (float) ($payment['amount'] ?? 0));
                if ($payments < $calculatedGrandTotal - 0.05) {
                    return response()->json(['message' => 'Los pagos no cubren el total actualizado de la factura.'], 400);
                }
            }
        }

        if ($isDraft) {
            $invoiceData['invoice_status'] = 'draft';
            $invoiceData['invoice_type'] = 'draft';
            $draftPrefix = 'DFT-' . ($store->invoice_prefix ? $store->invoice_prefix . '-' : '');
            $invoiceData['invoice_number'] = $draftPrefix . date('ymd') . '-' . strtoupper(\Illuminate\Support\Str::random(5));
        } elseif ($isProforma) {
            $invoiceData['invoice_status'] = 'proforma';
            $invoiceData['invoice_type'] = 'proforma';
            $invoiceData['invoice_number'] = $invoiceNumber;
        } else {
            $invoiceData['invoice_status'] = $isCredit ? 'credit' : 'completed';
            $invoiceData['invoice_type'] = $isCredit ? 'credit' : 'cash';
            $invoiceData['invoice_number'] = $invoiceNumber;
        }

        $invoiceData['user_id'] = $userID;
        $invoiceData['organization_id'] = $orgId;
        $invoiceData['cash_session_id'] = ($isProforma || $isDraft) ? null : $request->cash_session_id;

        // Metadatos de venta offline (sincronización desde el POS sin conexión)
        $isOffline = filter_var($request->is_offline, FILTER_VALIDATE_BOOLEAN);
        $invoiceData['offline_reference'] = $request->offline_reference;
        $invoiceData['is_offline'] = $isOffline;
        $invoiceData['offline_number'] = $request->offline_number;

        if ($isOffline && $request->offline_number) {
            $offlineTag = "[OFFLINE {$request->offline_number}]";
            $invoiceData['invoice_note'] = trim($offlineTag . ' ' . ($invoiceData['invoice_note'] ?? ''));
        }

        // Extraer y mapear valores de pago en efectivo directamente a las columnas del modelo
        $paidInNio = 0.0;
        $paidInUsd = 0.0;
        $exchangeRateVal = 0.0;

        if ($request->payment_method === 'CASH' && is_array($request->payment_metadata)) {
            $paidInNio = (float) ($request->payment_metadata['paid_in_nio'] ?? $request->payment_metadata['paid_nio'] ?? 0);
            $paidInUsd = (float) ($request->payment_metadata['paid_in_usd'] ?? $request->payment_metadata['paid_usd'] ?? 0);
            $exchangeRateVal = (float) ($request->payment_metadata['exchange_rate'] ?? 0);
        } elseif ($request->payment_method === 'MULTIPLE' && is_array($request->payment_metadata) && isset($request->payment_metadata['payments'])) {
            foreach ($request->payment_metadata['payments'] as $p) {
                if (($p['method'] ?? '') === 'CASH') {
                    $paidInNio += (float) ($p['paid_in_nio'] ?? $p['paid_nio'] ?? 0);
                    $paidInUsd += (float) ($p['paid_in_usd'] ?? $p['paid_usd'] ?? 0);
                    $exchangeRateVal = (float) ($p['exchange_rate'] ?? $exchangeRateVal);
                }
            }
        }

        $invoiceData['paid_in_nio'] = $paidInNio;
        $invoiceData['paid_in_usd'] = $paidInUsd;
        $invoiceData['exchange_rate'] = $exchangeRateVal;

        $invoice = Invoice::create($invoiceData);

        if (!$invoice) {
            return response()->json(['message' => 'No se pudo crear la factura.'], 400);
        }

        if ($draftToClose) {
            $draftToClose->converted_invoice_id = $invoice->id;
            $draftToClose->converted_at = now();
            $draftToClose->save();
        }

        if ($request->filled('proforma_id') && !$isProforma && !$isDraft) {
            $proforma = Invoice::where('id', $request->proforma_id)
                ->where('organization_id', $orgId)
                ->where('store_id', $request->store_id)
                ->lockForUpdate()
                ->first();

            if (!$proforma || $proforma->invoice_status !== 'proforma') {
                return response()->json(['message' => 'La proforma no existe o ya fue convertida.'], 422);
            }

            if ($proforma->converted_invoice_id) {
                return response()->json(['message' => 'La proforma ya fue convertida.', 'invoice_id' => $proforma->converted_invoice_id], 409);
            }

            $proforma->converted_invoice_id = $invoice->id;
            $proforma->converted_at = now();
            $proforma->save();
        }

        if ($isProforma) {
            $store->proforma_number = $numberToCheck;
            $store->save();
        } elseif (!$isDraft) {
            // Actualizar número de factura al consecutivo utilizado
            $store->invoice_number = $numberToCheck;
            $store->save();
        }

        $movementService = app(InventoryMovementService::class);

        // Detalles y actualización de inventario
        foreach ($processedProducts as $index => $product) {
            $invoice->invoiceDetails()->create([
                'item_type' => $product['item_type'] ?? 'product',
                'description' => $product['description'] ?? null,
                'product_id' => $product['product_id'],
                'inventory_id' => $product['inventory_id'],
                'quantity' => $product['quantity'],
                'price' => $product['price'],
                'cost' => $product['cost'],
                'total' => $product['total'],
                'discount' => $product['discount'] ?? 0,
                'tax' => $product['tax'] ?? 0,
                'grand_total' => $product['grand_total'] ?? $product['total'],
                'sort_order' => $index,
                'price_tier' => $product['price_tier'] ?? 'retail',
                    'wholesale_tier_id' => $product['wholesale_tier_id'] ?? null,
                'promotion_id' => $product['promotion_id'] ?? null,
                'pricing_snapshot' => $product['pricing_snapshot'] ?? null,
            ]);

            // Si es proforma, borrador o concepto libre, no alteramos el inventario
            if (in_array($invoiceData['invoice_status'], ['proforma', 'draft']) || ($product['item_type'] ?? 'product') === 'free') {
                continue;
            }

            $quantity = (float) $product['quantity'];

            $detail = InventoryDetail::where('product_id', $product['product_id'])
                ->where('inventory_id', $product['inventory_id'])
                ->lockForUpdate()
                ->first();

            if ($detail) {
                $movementService->recordMovement([
                    'inventory_detail_id' => $detail->id,
                    'type' => $quantity >= 0 ? 'sale' : 'return',
                    'quantity' => abs($quantity),
                    'reason' => "Venta en Factura N° {$invoice->invoice_number}",
                    'user_id' => $userID,
                    'seller_id' => $invoiceData['seller_id'],
                    'reference_id' => $invoice->id,
                    'reference_type' => Invoice::class,
                ]);
            }
        }

        // Si es crédito y no es proforma ni borrador
        if (!in_array($invoiceData['invoice_status'], ['proforma', 'draft']) && $isCredit && $request->client_id) {
            $credit = $invoice->credit()->create([
                'user_id' => $userID,
                'organization_id' => $orgId,
                'store_id' => $request->store_id,
                'client_id' => $request->client_id,
                'invoice_id' => $invoice->id,
                'total' => $request->grand_total,
                'debt' => $request->grand_total,
                'credit_status' => 'active'
            ]);

            if ($request->init_payment > 0) {
                if ($request->init_payment > $request->grand_total) {
                    return response()->json(['message' => 'El abono inicial no puede ser mayor al total.'], 400);
                }

                $credit->creditDetails()->create([
                    'amount' => $request->init_payment,
                    'date' => $request->payment_date,
                    'note' => 'Pago inicial',
                    'payment_method' => in_array(strtoupper($request->payment_method ?? ''), ['CREDIT', 'CREDITO']) ? 'CASH' : ($request->payment_method ?? 'CASH'),
                    'payment_metadata' => $request->payment_metadata,
                    'cash_session_id' => $request->cash_session_id
                ]);

                $credit->debt = round($credit->total - $request->init_payment, 2);
                $credit->credit_status = $credit->debt > 0 ? 'active' : 'paid';
                $credit->save();
            }
        }

        $invoice->load('client');
        return new InvoiceResource($invoice);
    }

    /**
     * Display the specified resource.
     */
    public function show(Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        $invoice->load('client');
        return new InvoiceResource($invoice);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function cancel(Invoice $invoice)
    {
        $this->authorize('delete', $invoice);

        DB::beginTransaction();
        try {
            $this->cancelInternal($invoice);
            DB::commit();
            return response()->json(['message' => 'Invoice cancelled successfully.']);
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);
            return response()->json(['message' => 'Error canceling invoice.', 'error' => $e->getMessage()], 500);
        }
    }

    protected function cancelInternal(Invoice $invoice)
    {
        $invoice->invoice_status = 'canceled';
        $invoice->save();

            // Si la factura tiene un crédito asociado, lo anulamos también
            if ($invoice->credit) {
                $invoice->credit->credit_status = 'canceled';
                $invoice->credit->debt = 0; // Se elimina la deuda
                $invoice->credit->save();
            }

            $invoiceDetails = $invoice->invoiceDetails;
            $movementService = app(InventoryMovementService::class);

            foreach($invoiceDetails as $invoiceDetail){
                if (($invoiceDetail->item_type ?? 'product') === 'free' || empty($invoiceDetail->product_id)) {
                    continue;
                }

                $detail = InventoryDetail::where('product_id', $invoiceDetail->product_id)
                    ->where('inventory_id', $invoiceDetail->inventory_id)
                    ->lockForUpdate()
                    ->first();
                
                if ($detail) {
                    $qty = (float) $invoiceDetail->quantity;
                    $type = $qty >= 0 ? 'sale_cancel' : 'manual_out';
                    
                    $movementService->recordMovement([
                        'inventory_detail_id' => $detail->id,
                        'type' => $type,
                        'quantity' => abs($qty),
                        'reason' => "Cancelación de Factura N° {$invoice->invoice_number}",
                        'user_id' => Auth::id(),
                        'seller_id' => $invoice->seller_id,
                        'reference_id' => $invoice->id,
                        'reference_type' => Invoice::class,
                    ]);
                }
            }
    }

    public function replace(StoreInvoiceRequest $request, Invoice $invoice)
    {
        $this->authorize('create', Invoice::class);

        $allowedStores = Auth::user()->allowedStoreIds();
        if ($allowedStores !== null && (
            !in_array($invoice->store_id, $allowedStores, true) ||
            !in_array($request->store_id, $allowedStores, true)
        )) {
            return response()->json(['message' => 'No autorizado para esta tienda.'], 403);
        }

        if ($invoice->invoice_status === 'canceled') {
            return response()->json(['message' => 'La factura original ya está anulada.'], 400);
        }

        $lockKey = 'replace_invoice_' . Auth::id() . '_' . $invoice->id . '_' . md5(json_encode($request->all()));
        $lock = Cache::lock($lockKey, 5); // Bloqueo de 5 segundos

        if (!$lock->get()) {
            return response()->json(['message' => 'Esta factura ya está siendo reemplazada.'], 422);
        }

        DB::beginTransaction();

        try {
            // 1. Anular la factura vieja
            $this->cancelInternal($invoice);

            // 2. Crear la nueva factura
            $newInvoiceResponse = $this->storeInternal($request);
            
            if ($newInvoiceResponse instanceof \Illuminate\Http\JsonResponse) {
                DB::rollBack();
                $lock->release();
                return $newInvoiceResponse; // Propagar el error
            }

            $newInvoice = $newInvoiceResponse->resource;

            // 3. Establecer trazabilidad bidireccional
            $invoice->replaced_by_invoice_id = $newInvoice->id;
            $invoice->save();

            $newInvoice->replaces_invoice_id = $invoice->id;
            $newInvoice->save();

            DB::commit();
            $lock->release();

            $newInvoice->load('client');
            return response()->json([
                'message' => 'Factura reemplazada exitosamente.',
                'invoice' => new InvoiceResource($newInvoice)
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            $lock->release();
            report($e);
            return response()->json(['message' => 'Error al reemplazar la factura.', 'error' => $e->getMessage()], 500);
        }
    }

    
    public function exportInvoices(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);

        $orgId = Auth::user()->organization_id;

        // SEGURIDAD: no exportar ventas de una tienda que no es del usuario.
        $allowedStoreIds = Auth::user()->allowedStoreIds();
        if ($allowedStoreIds !== null && $request->store_id !== null
            && !in_array($request->store_id, $allowedStoreIds, true)) {
            return response()->json(['message' => 'No autorizado para esta tienda.'], Response::HTTP_FORBIDDEN);
        }

        $exportQuery = Invoice::where('organization_id', $orgId);
        if ($allowedStoreIds !== null) {
            $exportQuery->whereIn('store_id', $allowedStoreIds);
        }
        if ($request->store_id) {
            $exportQuery->where('store_id', $request->store_id);
        }
        $invoices = $exportQuery->get();

       return Excel::download(new InvoiceExport($invoices), 'reporte_invoices.xlsx');
    }
}
