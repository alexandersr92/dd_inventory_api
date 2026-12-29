<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\ModuleController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\LoginController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\ProductBulkController;
use App\Http\Controllers\Api\V1\ProductSkuSettingController;
use App\Http\Controllers\Api\V1\ProductSkuRegenerationController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\CreditController;
use App\Http\Controllers\Api\V1\PurchasesController;
use App\Http\Controllers\Api\V1\CashSessionController;
use App\Http\Controllers\Api\V1\SellerController;
use App\Http\Controllers\Api\V1\SettingController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\MovementController;
use App\Http\Controllers\Api\V1\WooCommerceIntegrationController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\LandingPublicController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\SocialAuthController;
use App\Http\Controllers\Api\V1\TerminalActivationController;
use App\Http\Controllers\Api\V1\ProductReleaseController;

Route::prefix('v1')->group(function () {
    // TODO: Crear endpoint dedicado para upload de archivos
    // Route::post('/upload/{type}', [FileUploadController::class, 'upload']);
    
    Route::get('/test',
        function (Request $request) {
            return response()->json([
                'message' => 'Its working good',
                'url' => $request->url(),
                'env' => config('app.env'),
                'time' => date('Y-m-d H:i:s')
            ]);
        }
    );

    // Ping liviano sin auth para detección de conectividad del POS offline
    Route::get('/ping', function () {
        return response()->json(['ok' => true, 'ts' => now()->timestamp]);
    });

    // SEGURIDAD: throttle en los endpoints públicos de auth (fuerza bruta / abuso).
    // Con trustProxies pineado, el límite es por IP real del cliente.
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/register', [LoginController::class, 'registerOwner'])->middleware('throttle:10,1');
    Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware('throttle:6,1');
    Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:6,1');
    Route::post('/auth/google', [SocialAuthController::class, 'handleGoogle'])->middleware('throttle:10,1');
    Route::post('/terminals/claim-link', [TerminalActivationController::class, 'claimLink'])->middleware('throttle:10,1');

    // Reenviar el correo de verificación. Autenticado pero SIN tenant.switch:
    // un usuario recién registrado aún no tiene organización.
    Route::post('/email/verification-notification', [LoginController::class, 'resendVerificationEmail'])
        ->middleware(['auth:sanctum', 'throttle:6,1']);

    // Public Landing Page Routes
    Route::get('/landing/content', [LandingPublicController::class, 'getPublicContent']);
    Route::get('/landing/plans', [LandingPublicController::class, 'getPublicPlans']);

    Route::middleware(['auth:sanctum', 'tenant.switch'])->group(function () {
            //Excel Reports
            Route::get('invoices/export', [InvoiceController::class, 'exportInvoices']);
            Route::get('inventories/export', [InventoryController::class, 'exportInventory']);


        Route::post('/logout', [LoginController::class, 'logout']);
        Route::get('/validateToken', [LoginController::class, 'validationToken']);
        Route::get('/releases', [ProductReleaseController::class, 'index']);
        Route::get('/dashboard/metrics', [DashboardController::class, 'metrics']);
        Route::get('/dashboard/chart', [DashboardController::class, 'chart']);
        Route::get('/sellerValidateToken', [LoginController::class, 'sellerValidateToken']);
        Route::put('/user/password', [LoginController::class, 'updatePassword']);
        Route::post('/user/google/link', [SocialAuthController::class, 'linkGoogle']);
        Route::post('/user/google/unlink', [SocialAuthController::class, 'unlinkGoogle']);


        Route::apiResource('organizations', OrganizationController::class, ['except' => ['destroy']]);
        Route::apiResource('users', UserController::class);
        Route::post('users/{id}/roles', [UserController::class, 'assignRole']);
        Route::post('users/{id}/stores', [UserController::class, 'assignStores']);
        Route::get('roles/permissions', [RoleController::class, 'premmisionIndex']);
        Route::apiResource('roles', RoleController::class);

        // Module: settings
        Route::middleware('module:settings')->group(function () {
            Route::apiResource('stores', StoreController::class);
            Route::patch('stores/{store}', [StoreController::class, 'updatePrintJson']);
            Route::delete('stores/{store}/removeImage', [StoreController::class, 'removeImage']);
            Route::post('stores/{store}/addImageToStore', [StoreController::class, 'addImageToStore']);
            Route::get('stores/{store}/printLogo', [StoreController::class, 'printLogo']);

            Route::apiResource('clients', ClientController::class);
            Route::apiResource('suppliers', SupplierController::class);
            Route::get('suppliers/{supplier}/contacts', [SupplierController::class, 'contactIndex']);
            Route::post('suppliers/{supplier}/contacts', [SupplierController::class, 'contactStore']);
            Route::put('suppliers/{supplier}/contacts/{contact}', [SupplierController::class, 'contactUpdate']);
            Route::delete('suppliers/{supplier}/contacts/{contact}', [SupplierController::class, 'contactDestroy']);

            Route::apiResource('settings', SettingController::class)->only(['index', 'store', 'update', 'destroy']);
            
            // Notification Settings
            Route::get('notifications/settings', [\App\Http\Controllers\Api\V1\TenantNotificationSettingsController::class, 'index']);
            Route::put('notifications/settings/{key}', [\App\Http\Controllers\Api\V1\TenantNotificationSettingsController::class, 'update']);
        });


        // Module: products
        Route::middleware('module:products')->group(function () {
            Route::get('prices', [\App\Http\Controllers\Api\V1\PriceManagementController::class, 'index']);
            Route::post('prices/bulk/preview', [\App\Http\Controllers\Api\V1\BulkProductPriceController::class, 'preview']);
            Route::post('prices/bulk/apply', [\App\Http\Controllers\Api\V1\BulkProductPriceController::class, 'apply']);
            Route::get('prices/{product}/history', [\App\Http\Controllers\Api\V1\BulkProductPriceController::class, 'history']);
            Route::put('prices/{product}/location', [\App\Http\Controllers\Api\V1\PriceManagementController::class, 'updateLocation']);
            Route::apiResource('wholesale-tiers', \App\Http\Controllers\Api\V1\WholesaleTierController::class)->except(['show']);
            Route::get('wholesale-tiers/{tier}/rules', [\App\Http\Controllers\Api\V1\WholesaleTierController::class, 'rules']);
            Route::put('wholesale-tiers/{tier}/rules/{product}', [\App\Http\Controllers\Api\V1\WholesaleTierController::class, 'saveRule']);
            Route::patch('clients/{client}/wholesale-tier', [\App\Http\Controllers\Api\V1\WholesaleTierController::class, 'assign']);
            Route::apiResource('promotions', \App\Http\Controllers\Api\V1\PromotionController::class)->except(['create', 'edit']);
            Route::apiResource('tags', TagController::class)->except(['show']);
            Route::get('categories/tree', [CategoryController::class, 'tree']);
            Route::apiResource('categories', CategoryController::class);
            Route::apiResource('brands', BrandController::class);
            Route::get('products/bulk/template', [ProductBulkController::class, 'template']);
            Route::post('products/bulk/preview', [ProductBulkController::class, 'preview']);
            Route::post('products/bulk/update', [ProductBulkController::class, 'update']);
            Route::get('settings/sku', [ProductSkuSettingController::class, 'show']);
            Route::post('settings/sku', [ProductSkuSettingController::class, 'update']);
            Route::post('products/sku/preview-regeneration', [ProductSkuRegenerationController::class, 'preview']);
            Route::post('products/sku/regenerate', [ProductSkuRegenerationController::class, 'confirm']);
            Route::get('products/sku/regeneration-log/{id}/download', [ProductSkuRegenerationController::class, 'exportLog']);
            Route::apiResource('products', ProductController::class);
            Route::delete('products/{product}/removeImage', [ProductController::class, 'removeImage']);
            Route::post('products/{product}/addImageToProduct', [ProductController::class, 'addImageToProduct']);
        });

        // Module: inventories
        Route::middleware('module:inventories')->group(function () {
            // Physical inventory verification, isolated from inventory mutations.
            Route::get('inventory-audits/available', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'available']);
            Route::post('inventory-audits/admin/authorize', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'authorizeAdmin'])->middleware('throttle:5,1');
            Route::post('inventory-audits/seller/authorize', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'authorizeSeller'])->middleware('throttle:10,1');
            Route::get('inventory-audits/seller/session', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'sellerCurrent']);
            Route::get('inventory-audits/seller/search', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'search']);
            Route::post('inventory-audits/seller/records', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'record']);
            Route::post('inventory-audits/seller/finish', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'finish']);
            Route::get('inventory-audits/admin/sessions', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'index']);
            Route::post('inventory-audits/admin/sessions', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'create']);
            Route::get('inventory-audits/admin/sessions/{id}', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'show']);
            Route::post('inventory-audits/admin/sessions/{id}/apply', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'apply']);
            Route::post('inventory-audits/admin/sessions/{id}/cancel', [\App\Http\Controllers\Api\V1\InventoryAuditController::class,'cancel']);
            Route::apiResource('inventories', InventoryController::class);
            Route::get('inventories/{inventory}/products', [InventoryController::class, 'showProducts']);
            Route::post('inventories/{inventory}/addProducts', [InventoryController::class, 'addProducts']);
            Route::post('inventories/{inventory}/removeProducts', [InventoryController::class, 'removeProducts']);
            Route::get('inventories/stores/{store}', [InventoryController::class, 'getProductByStore']);

            // Movimientos de inventario
            Route::get('inventories/{inventory}/movements', [MovementController::class, 'index']);
            Route::post('inventories/movements', [MovementController::class, 'store']);
            Route::post('inventories/transfer', [MovementController::class, 'transfer']);
            Route::get('inventories/movements/{movement}', [MovementController::class, 'show']);
            Route::delete('inventories/movements/{movement}', [MovementController::class, 'destroy']);
        });

        // Cash Session Control
        Route::get('cash-sessions', [CashSessionController::class, 'index']);
        Route::get('cash-sessions/active', [CashSessionController::class, 'active']);
        Route::get('cash-sessions/{id}', [CashSessionController::class, 'show']);
        Route::post('cash-sessions/open', [CashSessionController::class, 'open']);
        Route::post('cash-sessions/close', [CashSessionController::class, 'close']);
        Route::post('cash-sessions/transactions', [CashSessionController::class, 'addTransaction']);
        Route::put('cash-sessions/{id}', [CashSessionController::class, 'update']);
        Route::put('cash-sessions/transactions/{id}', [CashSessionController::class, 'updateTransaction']);
        Route::delete('cash-sessions/transactions/{id}', [CashSessionController::class, 'destroyTransaction']);

        // Expense Categories
        Route::apiResource('expense-categories', \App\Http\Controllers\Api\V1\ExpenseCategoryController::class)->except(['show']);
        Route::apiResource('expenses', \App\Http\Controllers\Api\V1\OperatingExpenseController::class)->except(['create','edit']);
        Route::post('expenses/{expense}/payments', [\App\Http\Controllers\Api\V1\OperatingExpenseController::class, 'payment']);
        Route::post('expenses/{expense}/cancel', [\App\Http\Controllers\Api\V1\OperatingExpenseController::class, 'cancel']);
        Route::get('financial-reports', [\App\Http\Controllers\Api\V1\OperatingExpenseController::class, 'report']);

        // Planes y uso (sin módulo: disponible para toda organización autenticada)
        Route::get('plans', [\App\Http\Controllers\Api\V1\PlanController::class, 'index']);
        Route::get('plans/current', [\App\Http\Controllers\Api\V1\PlanController::class, 'current']);

        // Pagos: métodos activos + comprobantes de renovación
        Route::get('payments/providers', [\App\Http\Controllers\Api\V1\PaymentController::class, 'providers']);
        // Throttle contra spam de archivos de 5MB y de correos a root (6/min).
        Route::post('payments/submit', [\App\Http\Controllers\Api\V1\PaymentController::class, 'submit'])
            ->middleware('throttle:6,1');
        Route::get('payments/my-submissions', [\App\Http\Controllers\Api\V1\PaymentController::class, 'mySubmissions']);
        Route::get('payments/{id}/receipt', [\App\Http\Controllers\Api\V1\PaymentController::class, 'downloadReceipt']);

        // Facturas de suscripción emitidas por DipleBill al cliente (descargables).
        Route::get('subscription-invoices', [\App\Http\Controllers\Api\V1\SubscriptionInvoiceController::class, 'index']);
        Route::get('subscription-invoices/{id}/download', [\App\Http\Controllers\Api\V1\SubscriptionInvoiceController::class, 'download']);

        // Reporte de errores desde la app del negocio (llega al panel root).
        Route::post('error-reports', [\App\Http\Controllers\Api\V1\ErrorReportController::class, 'store']);

        // Module: invoices
        Route::middleware('module:invoices')->group(function () {
            Route::post('invoices/quote', [\App\Http\Controllers\Api\V1\PromotionController::class, 'quote']);
            // Invoice Drafts (Borradores de facturas)
            Route::get('invoices/drafts', [\App\Http\Controllers\Api\V1\InvoiceDraftController::class, 'index']);
            Route::post('invoices/drafts', [\App\Http\Controllers\Api\V1\InvoiceDraftController::class, 'store']);
            Route::get('invoices/drafts/{id}', [\App\Http\Controllers\Api\V1\InvoiceDraftController::class, 'show']);
            Route::put('invoices/drafts/{id}', [\App\Http\Controllers\Api\V1\InvoiceDraftController::class, 'update']);
            Route::delete('invoices/drafts/{id}', [\App\Http\Controllers\Api\V1\InvoiceDraftController::class, 'destroy']);
            Route::post('invoices/drafts/{id}/convert', [\App\Http\Controllers\Api\V1\InvoiceDraftController::class, 'convert']);

            // Alias endpoints: invoice-drafts
            Route::apiResource('invoice-drafts', \App\Http\Controllers\Api\V1\InvoiceDraftController::class);
            Route::post('invoice-drafts/{id}/convert', [\App\Http\Controllers\Api\V1\InvoiceDraftController::class, 'convert']);

            Route::apiResource('invoices', InvoiceController::class)->except(['destroy', 'update']);
            Route::delete('invoices/{invoice}', [InvoiceController::class, 'cancel']);
            Route::post('invoices/{invoice}/replace', [InvoiceController::class, 'replace']);
        });

        // Module: credits
        Route::middleware('module:credits')->group(function () {
            Route::get('credits/search-active', [CreditController::class, 'searchActive']);
            Route::post('credits/payment', [CreditController::class, 'payment']);
            Route::post('credits/payment/{id}/void', [CreditController::class, 'voidPayment']);
            Route::apiResource('credits', CreditController::class)->except(['store', 'update', 'destroy']);
            Route::get('credits-by-client', [CreditController::class, 'indexByClient']);
            Route::get('credits-by-client/{client_id}', [CreditController::class, 'indexByClientID']);
        });

        // Module: purchases
        Route::middleware('module:purchases')->group(function () {
            Route::get('purchases/template', [PurchasesController::class, 'template']);
            Route::post('purchases/upload', [PurchasesController::class, 'upload']);
            Route::apiResource('purchases', PurchasesController::class);
        });

        // Module: sellers
        Route::middleware('module:sellers')->group(function () {
            Route::apiResource('sellers', SellerController::class);
            Route::post('/sellers/{seller}/assign-stores', [SellerController::class, 'assignStores']);
            Route::delete('/sellers/{seller}/remove-stores', [SellerController::class, 'removeStores']);
            Route::post('/sellers/seller-login', [SellerController::class, 'sellerLogin']);
            Route::post('/sellers/generate-owner', [SellerController::class, 'generateOwnerSeller']);
            Route::post('/terminals/magic-links', [TerminalActivationController::class, 'generateLink']);
        });

        // Module: reports
        Route::middleware('module:reports')->group(function () {
            Route::get('reports/types', [ReportController::class, 'types']);
            Route::apiResource('reports', ReportController::class)->only(['index', 'store', 'destroy']);
            Route::get('reports/{report}/download', [ReportController::class, 'download']);
        });

        // WooCommerce Integration Settings
        Route::get('woocommerce/integration', [WooCommerceIntegrationController::class, 'index']);
        Route::post('woocommerce/integration', [WooCommerceIntegrationController::class, 'store']);
        Route::post('woocommerce/integration/test', [WooCommerceIntegrationController::class, 'testConnection']);

        // Landing Page Admin: ELIMINADAS. Estas rutas quedaban bajo auth:sanctum
        // (cualquier dueño de tenant autenticado) y sin ninguna autorización, así
        // que un cliente cualquiera podía editar la landing GLOBAL. La edición de
        // la landing vive en el panel root (guard 'admin', AdminLandingController,
        // ver routes/web.php). Ningún frontend consumía estos endpoints.

        // Notifications Module
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::put('notifications/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::put('notifications/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::delete('notifications/{id}', [NotificationController::class, 'destroy']);
    });
});
