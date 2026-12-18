<?php

use App\Http\Controllers\Api\ManualJournalController;
use App\Http\Controllers\Api\V1\ActivityLogController;
use App\Http\Controllers\Api\V1\AssetCategoryController;
use App\Http\Controllers\Api\V1\AssetController;
use App\Http\Controllers\Api\V1\AssetPenyusutanController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\CashAccountController;
use App\Http\Controllers\Api\V1\CashDrawerController;
// Auth Routes (V1)
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CentralReportController;
use App\Http\Controllers\Api\V1\ChartOfAccountController;
use App\Http\Controllers\Api\V1\CoaCounterpartMappingController;
use App\Http\Controllers\Api\V1\CoaMappingController;
use App\Http\Controllers\Api\V1\ConsignmentController;
use App\Http\Controllers\Api\V1\ExpenseCategoryController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\LedgerController;
use App\Http\Controllers\Api\V1\LicenseController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\ParentCategoryController;
use App\Http\Controllers\Api\V1\PriceRecommendationController;
use App\Http\Controllers\Api\V1\PricingCostMappingController;
use App\Http\Controllers\Api\V1\BomComponentTypeController;
use App\Http\Controllers\Api\V1\ProductBomController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\ProductStoreController;
use App\Http\Controllers\Api\V1\PublicCatalogController;
use App\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Http\Controllers\Api\V1\PurchaseReturnController;
use App\Http\Controllers\Api\V1\ProductionController;
use App\Http\Controllers\Api\V1\QzTrayController;
use App\Http\Controllers\Api\V1\ReceivingPaymentController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RequestTransferController;
use App\Http\Controllers\Api\V1\RolePermissionController;
use App\Http\Controllers\Api\V1\SettingController;
use App\Http\Controllers\Api\V1\StockAdjustmentController;
use App\Http\Controllers\Api\V1\StockMovementController;
use App\Http\Controllers\Api\V1\StockOpnameController;
use App\Http\Controllers\Api\V1\StockReceivingController;
use App\Http\Controllers\Api\V1\StockTransferController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\StoreRemittanceController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\SupplierSalesController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

// Public Routes
Route::prefix('v1/public')->middleware('throttle:60,1')->group(function () {
    Route::get('items', [PublicCatalogController::class, 'items']);
    Route::get('categories', [PublicCatalogController::class, 'categories']);
});

// API Routes V1
Route::prefix('v1')->group(function () {

    // Public health check for client connectivity heartbeat (no auth, no DB query).
    Route::get('health', fn () => response()->json(['status' => 'ok']));

    // License Management
    Route::prefix('license')->group(function () {
        Route::get('status', [LicenseController::class, 'status']);
        Route::get('catalog', [LicenseController::class, 'catalog']);

        Route::middleware(['auth:sanctum'])->group(function () {
            Route::post('activate', [LicenseController::class, 'activate']);
            Route::post('sync', [LicenseController::class, 'sync']);
            Route::post('coupons/check', [LicenseController::class, 'checkCoupon']);
            Route::post('prorate/calculate', [LicenseController::class, 'calculateProrate']);
            Route::post('orders', [LicenseController::class, 'orders']);
            Route::get('invoices', [LicenseController::class, 'invoices']);
            Route::get('invoices/{invoiceNumber}/pdf', [LicenseController::class, 'invoicePdf'])->where('invoiceNumber', '.*');
        });
    });

    // Auth Routes
    Route::prefix('auth')->group(function () {
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');

        Route::middleware('auth:sanctum')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
        });
    });

    // User Management & Activity Logs
    Route::middleware(['auth:sanctum', 'store.context'])->group(function () {
        // Read Users
        Route::middleware(['permission:view_users|manage_users'])->group(function () {
            Route::get('users', [UserController::class, 'index']);
            Route::get('users/{user_uid}', [UserController::class, 'show']);
        });

        // Write/Modify Users
        Route::middleware(['permission:manage_users'])->group(function () {
            Route::post('users', [UserController::class, 'store']);
            Route::put('users/{user_uid}', [UserController::class, 'update']);
            Route::patch('users/{user_uid}', [UserController::class, 'update']);
            Route::delete('users/{user_uid}', [UserController::class, 'destroy']);
        });

        // Activity Logs
        Route::middleware(['permission:view_audit_logs'])->group(function () {
            Route::get('activity-logs', [ActivityLogController::class, 'index']);
        });
    });

    // Settings (store.context resolves active store even for unauthenticated requests,
    // so login page can read per-store branding via X-Store-UID header or central default)
    Route::middleware(['store.context'])->group(function () {
        Route::get('settings/{key}', [SettingController::class, 'show']);
    });

    Route::middleware(['auth:sanctum', 'store.context'])->group(function () {
        Route::get('settings', [SettingController::class, 'index']);
        Route::match(['patch', 'post'], 'settings/{key}', [SettingController::class, 'update']);
    });

    // Role & Permission Management (Only Admin)
    Route::middleware(['auth:sanctum', 'role:admin'])->group(function () {
        Route::get('roles', [RolePermissionController::class, 'indexRoles']);
        Route::get('permissions', [RolePermissionController::class, 'indexPermissions']);
        Route::post('roles/{role}/permissions', [RolePermissionController::class, 'assignPermission']);
        Route::delete('roles/{role}/permissions/{permission}', [RolePermissionController::class, 'revokePermission']);
    });

    // Product, Category, and Brand V1 Routes
    Route::middleware(['auth:sanctum', 'store.context'])->group(function () {
        // Read Products
        Route::middleware(['permission:view_products|manage_products'])->group(function () {
            Route::get('products', [ProductController::class, 'index']);
            Route::get('products/catalog', [ProductController::class, 'catalog']);
            Route::get('products/sync', [ProductController::class, 'sync']);
            Route::get('products/catalog/match', [ProductController::class, 'matchCatalog']);
            Route::get('products/barcode/{barcode}', [ProductController::class, 'showByBarcode']);
            Route::get('products/price-logs', [ProductController::class, 'allPriceLogs']);
            Route::get('products/{product_uid}/price-logs', [ProductController::class, 'itemPriceLogs']);
            Route::get('products/{product_uid}/boms', [ProductBomController::class, 'index']);
            Route::get('products/{product_uid}', [ProductController::class, 'show']);
            Route::get('products/{product_uid}/print-barcode', [ProductController::class, 'printBarcode']);
            Route::match(['get', 'post'], 'products/print-barcodes', [ProductController::class, 'printBarcodesBulk']);

            Route::get('categories', [CategoryController::class, 'index']);
            Route::get('categories/{category_uid}', [CategoryController::class, 'show']);

            Route::get('parent-categories', [ParentCategoryController::class, 'index']);
            Route::get('parent-categories/{parent_category_uid}', [ParentCategoryController::class, 'show']);

            Route::get('brands', [BrandController::class, 'index']);
            Route::get('brands/{brand_uid}', [BrandController::class, 'show']);

            Route::get('units', [UnitController::class, 'index']);
            Route::get('units/{unit_uid}', [UnitController::class, 'show']);

            Route::get('bom-component-types', [BomComponentTypeController::class, 'index']);
            Route::get('bom-component-types/{component_type_uid}', [BomComponentTypeController::class, 'show']);
        });

        // Manage Products
        Route::middleware(['permission:manage_products'])->group(function () {
            Route::post('products', [ProductController::class, 'store']);
            Route::post('products/{product_uid}/boms', [ProductBomController::class, 'store']);
            Route::delete('products/{product_uid}/boms/{bom_uid}', [ProductBomController::class, 'destroy']);
            Route::post('products/{product_uid}/boms/copy', [ProductBomController::class, 'copy']);
            // Download Template Master Product & Import Master
            Route::get('template-product/export', [ProductController::class, 'exportDataProduct']);
            Route::get('template-product/download', [ProductController::class, 'templateDataProduct']);
            Route::post('template-product/import', [ProductController::class, 'importTemplate']);
            Route::get('template-product/import/progress/{import}', [ProductController::class, 'progress'])->name('products.import.progress');

            // Allow both PUT and POST for update to support multipart/form-data natively
            Route::match(['put', 'post'], 'products/{product_uid}', [ProductController::class, 'update']);
            Route::delete('products/{product_uid}', [ProductController::class, 'destroy']);
            Route::post('products/{product_uid}/unarchive', [ProductController::class, 'unarchive']);
            Route::patch('products/{product_uid}/status', [ProductController::class, 'changeStatus']);

            Route::post('categories', [CategoryController::class, 'store']);
            Route::put('categories/{category_uid}', [CategoryController::class, 'update']);
            Route::delete('categories/{category_uid}', [CategoryController::class, 'destroy']);

            Route::post('parent-categories', [ParentCategoryController::class, 'store']);
            Route::put('parent-categories/{parent_category_uid}', [ParentCategoryController::class, 'update']);
            Route::delete('parent-categories/{parent_category_uid}', [ParentCategoryController::class, 'destroy']);
            Route::post('parent-categories/{parent_category_uid}/assign', [ParentCategoryController::class, 'assign']);

            Route::post('brands', [BrandController::class, 'store']);
            Route::put('brands/{brand_uid}', [BrandController::class, 'update']);
            Route::delete('brands/{brand_uid}', [BrandController::class, 'destroy']);

            Route::post('units', [UnitController::class, 'store']);
            Route::put('units/{unit_uid}', [UnitController::class, 'update']);
            Route::delete('units/{unit_uid}', [UnitController::class, 'destroy']);

            Route::post('bom-component-types', [BomComponentTypeController::class, 'store']);
            Route::put('bom-component-types/{component_type_uid}', [BomComponentTypeController::class, 'update']);
            Route::delete('bom-component-types/{component_type_uid}', [BomComponentTypeController::class, 'destroy']);
        });

        // Product <-> Store assignment (read)
        Route::middleware(['permission:view_products|manage_products'])->group(function () {
            Route::get('products/{product_uid}/stores', [ProductStoreController::class, 'index']);
        });

        // Product <-> Store assignment (manage)
        Route::middleware(['permission:manage_products'])->group(function () {
            Route::post('products/{product_uid}/stores', [ProductStoreController::class, 'assign']);
            Route::post('products/{product_uid}/stores/bulk', [ProductStoreController::class, 'assignBulk']);
            Route::patch('products/{product_uid}/stores/{store_uid}', [ProductStoreController::class, 'update']);
            Route::delete('products/{product_uid}/stores/{store_uid}', [ProductStoreController::class, 'detach']);
        });

        // Store management
        Route::middleware(['permission:view_stores|manage_stores'])->group(function () {
            Route::get('stores', [StoreController::class, 'index']);
            Route::get('stores/{store_uid}', [StoreController::class, 'show']);
            Route::get('stores/{store_uid}/users', [StoreController::class, 'users']);

            Route::middleware(['permission:manage_stores'])->group(function () {
                Route::post('stores', [StoreController::class, 'store']);
                Route::patch('stores/{store_uid}', [StoreController::class, 'update']);
                Route::post('stores/{store_uid}/users', [StoreController::class, 'assignUsers']);
                Route::delete('stores/{store_uid}/users/{user_uid}', [StoreController::class, 'detachUser']);
            });
        });
    });

    // Member Management Routes (Requires members addon)
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:members'])->group(function () {
        // Members Read-Only
        Route::middleware(['permission:view_members|manage_members'])->group(function () {
            Route::get('members/all', [MemberController::class, 'all']);
            Route::get('members/payments', [MemberController::class, 'paymentsList']);
            Route::get('members', [MemberController::class, 'index']);
            Route::get('members/{member_uid}', [MemberController::class, 'show']);
        });

        // Members Write/Modify
        Route::middleware(['permission:manage_members'])->group(function () {
            Route::post('members', [MemberController::class, 'store']);
            Route::put('members/{member_uid}', [MemberController::class, 'update']);
            Route::patch('members/{member_uid}/status', [MemberController::class, 'changeStatus']);
            Route::patch('members/{member_uid}/points', [MemberController::class, 'updatePoints']);
            Route::delete('members/{member_uid}', [MemberController::class, 'destroy']);
        });

        // Member Debts (Requires debts addon)
        Route::middleware(['license.addon:debts'])->group(function () {
            Route::middleware(['permission:view_members|manage_members'])->group(function () {
                Route::get('members/debts', [MemberController::class, 'debtList']);
            });

            Route::middleware(['permission:create_sales|manage_members'])->group(function () {
                Route::patch('members/pay-debt/{member_uid}', [MemberController::class, 'payDebt']);
                Route::post('members/{member_uid}/debt/{payment_uid}/void', [MemberController::class, 'voidDebtPayment']);
                Route::get('members/debt-history/{member_uid}', [MemberController::class, 'debtHistory']);
            });
        });
    });

    // Centralized multi-store reporting (HQ). Aggregates data across ALL branches,
    // so it deliberately skips store.context — no X-Store-UID header required.
    Route::middleware(['auth:sanctum', 'permission:view_reports', 'license.addon:multi_store'])->prefix('reports/central')->group(function () {
        Route::get('overview', [CentralReportController::class, 'overview']);
        Route::get('stores', [CentralReportController::class, 'stores']);
        Route::get('sales-trend', [CentralReportController::class, 'salesTrend']);
        Route::get('inventory', [CentralReportController::class, 'inventory']);
        Route::get('products', [CentralReportController::class, 'products']);
        Route::get('print/stores', [CentralReportController::class, 'printStores']);
        Route::get('print/products', [CentralReportController::class, 'printProducts']);
    });

    // Transaction & Report Management Routes (V1)
    Route::middleware(['auth:sanctum', 'store.context'])->group(function () {
        Route::get('cash-accounts', [CashAccountController::class, 'index']);

        Route::middleware(['permission:manage_cash_accounts'])->group(function () {
            Route::post('cash-accounts', [CashAccountController::class, 'store']);
            Route::get('cash-accounts/{cash_account_uid}', [CashAccountController::class, 'show']);
            Route::put('cash-accounts/{cash_account_uid}', [CashAccountController::class, 'update']);
            Route::delete('cash-accounts/{cash_account_uid}', [CashAccountController::class, 'destroy']);
            Route::get('cash-flow', [CashAccountController::class, 'cashFlow']);
            Route::get('cash-accounts/{cash_account_uid}/cashflow', [CashAccountController::class, 'accountCashFlow']);
            Route::post('cash-accounts/transfer', [CashAccountController::class, 'transfer']);
            Route::post('cash-accounts/{cash_account_uid}/debit', [CashAccountController::class, 'debit']);
            Route::post('cash-accounts/{cash_account_uid}/credit', [CashAccountController::class, 'credit']);
        });

        // Cash Drawer Operations
        Route::prefix('cash-drawer')->group(function () {
            Route::middleware(['permission:view_cash_drawer'])->group(function () {
                Route::get('sessions', [CashDrawerController::class, 'index']);
            });

            Route::middleware(['permission:operate_cash_drawer|manage_cash_drawer'])->group(function () {
                Route::get('current', [CashDrawerController::class, 'current']);
                Route::post('open', [CashDrawerController::class, 'open']);
                Route::post('sessions/{session_uid}/cash-in', [CashDrawerController::class, 'cashIn']);
                Route::post('sessions/{session_uid}/cash-out', [CashDrawerController::class, 'cashOut']);
                Route::post('sessions/{session_uid}/close', [CashDrawerController::class, 'close']);
                Route::get('sessions/{session_uid}/struk-setoran', [CashDrawerController::class, 'printStrukSetoranKasir']);
            });

            Route::middleware(['permission:operate_cash_drawer|view_cash_drawer'])->group(function () {
                Route::get('sessions/{session_uid}', [CashDrawerController::class, 'show']);
            });
        });

        // Read Transactions (Supervisor+ & Cashier)
        Route::middleware(['permission:view_sales|create_sales'])->group(function () {
            Route::get('transactions', [TransactionController::class, 'index']); // Paginated history
            Route::get('transactions/{sale_uid}', [TransactionController::class, 'show']);
            Route::get('transactions-print/{sale_uid}', [ReportController::class, 'printStrukKasir']);
        });

        // Cashier Operations (create_sales)
        Route::middleware(['permission:create_sales'])->group(function () {
            Route::post('transactions', [TransactionController::class, 'store']); // Bulk Checkout
        });

        Route::middleware(['permission:manage_sales'])->group(function () {
            Route::post('transactions/{id}/void', [TransactionController::class, 'void']);
        });

        // Reports (view_reports, requires reports addon)
        Route::middleware(['permission:view_reports', 'license.addon:reports'])->prefix('reports')->group(function () {
            Route::get('summary', [ReportController::class, 'summary']);
            Route::get('balance-sheet', [ReportController::class, 'balanceSheet']);
            Route::get('general-ledger', [ReportController::class, 'generalLedger']);
            Route::get('general-ledger/unbalanced', [ReportController::class, 'generalLedgerUnbalanced']);
            Route::post('general-ledger/balance-entry', [LedgerController::class, 'balanceEntry']);
            Route::get('sales/daily', [ReportController::class, 'daily']);
            Route::get('sales/by-category', [ReportController::class, 'salesByCategory']);
            Route::get('chart-histories', [ReportController::class, 'chartHistories']);
            Route::get('sales/jasa-vs-product', [ReportController::class, 'salesJasaVsProduct']);

            // JSON Data endpoints
            Route::get('laba-rugi', [ReportController::class, 'labaRugi']);
            Route::get('pengeluaran', [ReportController::class, 'pengeluaran']);
            Route::get('pembelian', [ReportController::class, 'pembelian']);
            Route::get('penjualan', [ReportController::class, 'penjualan']);

            // Print layouts
            Route::get('print/laba-rugi', [ReportController::class, 'printLabaRugi']);
            Route::get('print/balance-sheet', [ReportController::class, 'printBalanceSheet']);
            Route::get('print/pengeluaran', [ReportController::class, 'printPengeluaran']);
            Route::get('print/pembelian', [ReportController::class, 'printPembelian']);
            Route::get('print/penjualan', [ReportController::class, 'printPenjualan']);
        });
    });

    // Inventory Management Routes
    Route::middleware(['auth:sanctum', 'store.context'])->prefix('inventory')->group(function () {
        // Inventory Read-Only (Supervisor+)
        Route::middleware(['permission:view_inventory|manage_inventory'])->group(function () {
            Route::get('movements', [StockMovementController::class, 'index']);
            Route::get('movements/{product_uid}', [StockMovementController::class, 'showByProduct']);
        });

        // Inventory Operations (Manager+)
        Route::middleware(['permission:manage_inventory'])->group(function () {
            Route::post('adjustment', [StockAdjustmentController::class, 'store']);
        });

        // Stock Opname (Requires stock_opname addon)
        Route::middleware(['license.addon:stock_opname'])->group(function () {
            // Read-Only
            Route::middleware(['permission:view_inventory|manage_inventory'])->group(function () {
                Route::get('opname', [StockOpnameController::class, 'index']);
                Route::get('opname/sheet/pdf', [StockOpnameController::class, 'downloadSheetPdf']);
                Route::get('opname/sheet/xlsx', [StockOpnameController::class, 'downloadSheetXlsx']);
                Route::get('opname/{opname_uid}', [StockOpnameController::class, 'show']);
                Route::get('opname/{opname_uid}/items/all', [StockOpnameController::class, 'showAllItems']);
                Route::get('opname/{opname_uid}/items', [StockOpnameController::class, 'showItems']);
                Route::get('opname/{opname_uid}/progress', [StockOpnameController::class, 'progress']);
            });

            // Operations
            Route::middleware(['permission:manage_inventory'])->group(function () {
                Route::post('opname', [StockOpnameController::class, 'store']);
                Route::post('opname/import', [StockOpnameController::class, 'import']);
                Route::post('opname/import/{opname_uid}', [StockOpnameController::class, 'importItems']);
                Route::post('opname/{opname_uid}/scan', [StockOpnameController::class, 'scanItem']);
                Route::put('opname/{opname_uid}', [StockOpnameController::class, 'update']);
                Route::put('opname/{opname_uid}/items', [StockOpnameController::class, 'updateItems']);
                Route::patch('opname/{opname_uid}/items/{item_uid}', [StockOpnameController::class, 'updateSingleItem']);
                Route::delete('opname/{opname_uid}/items/{item_uid}', [StockOpnameController::class, 'destroySingleItem']);
                Route::delete('opname/{opname_uid}/items', [StockOpnameController::class, 'clearItems']);
                Route::post('opname/{opname_uid}/finalize', [StockOpnameController::class, 'finalize']);
                Route::delete('opname/{opname_uid}', [StockOpnameController::class, 'destroy']);
            });
        });

        // Stock Transfers (Requires multi_store addon)
        Route::middleware(['license.addon:multi_store'])->group(function () {
            // Stock Transfers Read-Only
            Route::middleware(['permission:view_stock_transfers|manage_stock_transfers'])->group(function () {
                Route::get('stock-transfers', [StockTransferController::class, 'index']);
                Route::get('stock-transfers/outgoing', [StockTransferController::class, 'outgoing']);
                Route::get('stock-transfers/incoming', [StockTransferController::class, 'incoming']);
                Route::get('stock-transfers/validations', [StockTransferController::class, 'validations']);
                Route::get('stock-transfers/{stock_transfer}', [StockTransferController::class, 'show']);
                Route::get('stock-transfers/{stock_transfer}/print-surat-jalan', [StockTransferController::class, 'printSuratJalan']);
            });

            // Stock Transfers Write/Modify
            Route::middleware(['permission:manage_stock_transfers'])->group(function () {
                Route::post('stock-transfers', [StockTransferController::class, 'store']);
                Route::patch('stock-transfers/{stock_transfer}', [StockTransferController::class, 'update']);
                Route::post('stock-transfers/{stock_transfer}/finalize', [StockTransferController::class, 'finalize']);
                Route::post('stock-transfers/{stock_transfer}/items/{item}/receive', [StockTransferController::class, 'receiveItem']);
                Route::post('stock-transfers/{stock_transfer}/items/{item}/validate', [StockTransferController::class, 'validateItem']);
                Route::post('stock-transfers/{stock_transfer}/cancel', [StockTransferController::class, 'cancel']);
            });
        });

        // Suppliers Read-Only
        Route::middleware(['permission:view_suppliers|manage_suppliers'])->group(function () {
            Route::get('suppliers/all', [SupplierController::class, 'all']);
            Route::get('suppliers', [SupplierController::class, 'index']);
            Route::get('suppliers/{supplier_uid}', [SupplierController::class, 'show']);
        });

        // Suppliers Write/Modify
        Route::middleware(['permission:manage_suppliers'])->group(function () {
            Route::post('suppliers', [SupplierController::class, 'store']);
            Route::put('suppliers/{supplier_uid}', [SupplierController::class, 'update']);
            Route::delete('suppliers/{supplier_uid}', [SupplierController::class, 'destroy']);
        });
    });

    // Purchase Menu (Pemesanan, Penerimaan, Pembayaran, Retur - Requires purchasing addon)
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:purchasing'])->prefix('purchase')->group(function () {
        // 1. Purchase Orders (Pemesanan)
        Route::middleware(['permission:view_purchase|manage_purchase'])->group(function () {
            Route::get('order/outstanding', [PurchaseOrderController::class, 'outstanding']);
            // Route::get('orders/outstanding', [PurchaseOrderController::class, 'outstanding']);
            Route::get('order/{purchase_order_uid}/receivings', [PurchaseOrderController::class, 'receivings']);
            // Route::get('orders/{id}/receivings', [PurchaseOrderController::class, 'receivings']);
            Route::get('order', [PurchaseOrderController::class, 'index']);
            // Route::get('orders', [PurchaseOrderController::class, 'index']);
            Route::get('order/{purchase_order_uid}', [PurchaseOrderController::class, 'show']);
            // Route::get('orders/{id}', [PurchaseOrderController::class, 'show']);
        });
        Route::middleware(['permission:manage_purchase'])->group(function () {
            Route::post('order/bulk', [PurchaseOrderController::class, 'bulkStore']);
            Route::post('order', [PurchaseOrderController::class, 'store']);
            // Route::post('orders', [PurchaseOrderController::class, 'store']);
            Route::put('order/{purchase_order_uid}', [PurchaseOrderController::class, 'update']);
            // Route::put('orders/{id}', [PurchaseOrderController::class, 'update']);
            Route::delete('order/{purchase_order_uid}', [PurchaseOrderController::class, 'destroy']);
            // Route::delete('orders/{id}', [PurchaseOrderController::class, 'destroy']);
            Route::post('order/{purchase_order_uid}/finalize', [PurchaseOrderController::class, 'finalize']);
            // Route::post('orders/{id}/finalize', [PurchaseOrderController::class, 'finalize']);
            Route::post('order/{purchase_order_uid}/cancel', [PurchaseOrderController::class, 'cancel']);
            // Route::post('orders/{id}/cancel', [PurchaseOrderController::class, 'cancel']);
            Route::put('order/{purchase_order_uid}/items', [PurchaseOrderController::class, 'updateItems']);
            // Route::put('orders/{id}/items', [PurchaseOrderController::class, 'updateItems']);
        });

        // 2. Receivings (Penerimaan)
        Route::middleware(['permission:view_purchase|manage_purchase'])->group(function () {
            Route::get('receiving', [StockReceivingController::class, 'index']);
            // Route::get('receivings', [StockReceivingController::class, 'index']);
            Route::get('receiving/{stock_receiving_uid}', [StockReceivingController::class, 'show']);
            // Route::get('receivings/{id}', [StockReceivingController::class, 'show']);
        });

        // Supplier Debts under Receivings (Requires debts addon)
        Route::middleware(['license.addon:debts', 'permission:view_purchase|manage_purchase'])->group(function () {
            Route::get('receiving/debts', [StockReceivingController::class, 'debtIndex']);
            Route::get('receiving/debts/summary', [StockReceivingController::class, 'debtSummary']);
        });

        Route::middleware(['permission:manage_purchase'])->group(function () {
            Route::post('receiving/bulk', [StockReceivingController::class, 'bulkStore']);
            Route::post('receiving', [StockReceivingController::class, 'store']);
            // Route::post('receivings', [StockReceivingController::class, 'store']);
            Route::put('receiving/{stock_receiving_uid}', [StockReceivingController::class, 'update']);
            // Route::put('receivings/{id}', [StockReceivingController::class, 'update']);
            Route::delete('receiving/{stock_receiving_uid}', [StockReceivingController::class, 'destroy']);
            // Route::delete('receivings/{id}', [StockReceivingController::class, 'destroy']);
            Route::patch('receiving/{stock_receiving_uid}/payment-status', [StockReceivingController::class, 'updatePaymentStatus']);
            // Route::patch('receivings/{id}/payment-status', [StockReceivingController::class, 'updatePaymentStatus']);
            Route::post('receiving/{stock_receiving_uid}/complete', [StockReceivingController::class, 'complete']);
            // Route::post('receivings/{id}/complete', [StockReceivingController::class, 'complete']);
            Route::post('receiving/{stock_receiving_uid}/void', [StockReceivingController::class, 'void']);
            Route::post('receiving/compare-prices', [StockReceivingController::class, 'comparePrices']);
            // Route::post('receivings/compare-prices', [StockReceivingController::class, 'comparePrices']);
            Route::post('receiving/scan', [StockReceivingController::class, 'scan']);
            // Route::post('receivings/scan', [StockReceivingController::class, 'scan']);
            Route::put('receiving/{stock_receiving_uid}/items', [StockReceivingController::class, 'updateItems']);
            // Route::put('receivings/{id}/items', [StockReceivingController::class, 'updateItems']);
        });

        // 3. Payments (Pembayaran)
        Route::middleware(['permission:view_purchase|manage_purchase'])->group(function () {
            Route::get('payment/outstanding', [ReceivingPaymentController::class, 'outstanding']);
            // Route::get('payments/outstanding', [ReceivingPaymentController::class, 'outstanding']);
            Route::get('payment/summary', [ReceivingPaymentController::class, 'paymentSummary']);
            // Route::get('payments/summary', [ReceivingPaymentController::class, 'paymentSummary']);
            Route::get('payment', [ReceivingPaymentController::class, 'index']);
            // Route::get('payments', [ReceivingPaymentController::class, 'index']);
            Route::get('payment/{supplier_payment_uid}', [ReceivingPaymentController::class, 'show']);
            // Route::get('payments/{id}', [ReceivingPaymentController::class, 'show']);
        });
        Route::middleware(['permission:manage_purchase'])->group(function () {
            Route::post('payment/bulk', [ReceivingPaymentController::class, 'bulkStore']);
            Route::post('payment', [ReceivingPaymentController::class, 'store']);
            // Route::post('payments', [ReceivingPaymentController::class, 'store']);
            Route::put('payment/{supplier_payment_uid}', [ReceivingPaymentController::class, 'update']);
            // Route::put('payments/{id}', [ReceivingPaymentController::class, 'update']);
            Route::delete('payment/{supplier_payment_uid}', [ReceivingPaymentController::class, 'destroy']);
            // Route::delete('payments/{id}', [ReceivingPaymentController::class, 'destroy']);
        });

        // 4. Returns (Return)
        Route::middleware(['permission:view_purchase|manage_purchase'])->group(function () {
            Route::get('receiving/{stock_receiving_uid}/returnable-items', [PurchaseReturnController::class, 'returnableItems']);
            // Route::get('receivings/{id}/returnable-items', [PurchaseReturnController::class, 'returnableItems']);
            Route::get('return', [PurchaseReturnController::class, 'index']);
            // Route::get('returns', [PurchaseReturnController::class, 'index']);
            Route::get('return/{purchase_return_uid}', [PurchaseReturnController::class, 'show']);
            // Route::get('returns/{id}', [PurchaseReturnController::class, 'show']);
        });
        Route::middleware(['permission:manage_purchase'])->group(function () {
            Route::post('return', [PurchaseReturnController::class, 'store']);
            Route::post('return/bulk', [PurchaseReturnController::class, 'bulkStore']);
            // Route::post('returns', [PurchaseReturnController::class, 'store']);
            Route::put('return/{purchase_return_uid}', [PurchaseReturnController::class, 'update']);
            // Route::put('returns/{id}', [PurchaseReturnController::class, 'update']);
            Route::put('return/{purchase_return_uid}/items', [PurchaseReturnController::class, 'updateItems']);
            // Route::put('returns/{id}/items', [PurchaseReturnController::class, 'updateItems']);
            Route::delete('return/{purchase_return_uid}', [PurchaseReturnController::class, 'destroy']);
            // Route::delete('returns/{id}', [PurchaseReturnController::class, 'destroy']);
            Route::post('return/{purchase_return_uid}/finalize', [PurchaseReturnController::class, 'finalize']);
            // Route::post('returns/{id}/finalize', [PurchaseReturnController::class, 'finalize']);
            Route::post('return/scan', [PurchaseReturnController::class, 'scan']);
            // Route::post('returns/scan', [PurchaseReturnController::class, 'scan']);
        });
    });

    // 4b. Consignment (Konsinyasi)
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:consignment'])->prefix('consignment')->group(function () {
        Route::middleware(['permission:view_consignment|manage_consignment'])->group(function () {
            Route::get('receiving', [ConsignmentController::class, 'index']);
            Route::get('receiving/{consignment_receiving_uid}', [ConsignmentController::class, 'show']);
            Route::get('receiving/{consignment_receiving_uid}/returnable-items', [ConsignmentController::class, 'returnableItems']);
            Route::get('payment', [ConsignmentController::class, 'paymentIndex']);
        });
        Route::middleware(['permission:manage_consignment'])->group(function () {
            Route::post('receiving', [ConsignmentController::class, 'store']);
            Route::post('receiving/bulk', [ConsignmentController::class, 'storeAndComplete']);
            Route::put('receiving/{consignment_receiving_uid}', [ConsignmentController::class, 'update']);
            Route::delete('receiving/{consignment_receiving_uid}', [ConsignmentController::class, 'destroy']);
            Route::post('receiving/{consignment_receiving_uid}/complete', [ConsignmentController::class, 'complete']);
            Route::post('receiving/{consignment_receiving_uid}/void', [ConsignmentController::class, 'void']);
            Route::post('receiving/{consignment_receiving_uid}/payment', [ConsignmentController::class, 'payment']);
            Route::post('receiving/compare-prices', [ConsignmentController::class, 'comparePrices']);
            Route::post('receiving/scan', [ConsignmentController::class, 'scan']);
        });
    });

    // 4c. Supplier Sales (katalog)
    Route::middleware(['auth:sanctum', 'store.context'])->prefix('supplier-sales')->group(function () {
        Route::middleware(['permission:view_request_transfers|manage_request_transfers'])->group(function () {
            Route::get('/', [SupplierSalesController::class, 'index']);
            Route::get('all', [SupplierSalesController::class, 'all']);
            Route::get('{supplier_sales_uid}', [SupplierSalesController::class, 'show']);
        });
        Route::middleware(['permission:manage_request_transfers'])->group(function () {
            Route::post('/', [SupplierSalesController::class, 'store']);
            Route::put('{supplier_sales_uid}', [SupplierSalesController::class, 'update']);
            Route::delete('{supplier_sales_uid}', [SupplierSalesController::class, 'destroy']);
            Route::post('{supplier_sales_uid}/items', [SupplierSalesController::class, 'addItem']);
            Route::put('{supplier_sales_uid}/items/{product_uid}', [SupplierSalesController::class, 'updateItem']);
            Route::delete('{supplier_sales_uid}/items/{product_uid}', [SupplierSalesController::class, 'removeItem']);
        });
    });

    // 4d. Production (produksi harian konveksi/manufaktur)
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:production', 'business.type:confectionery,retail'])->prefix('productions')->group(function () {
        Route::middleware(['permission:view_production|manage_production'])->group(function () {
            Route::get('/', [ProductionController::class, 'index']);
            Route::get('{production_uid}', [ProductionController::class, 'show']);
        });
        Route::middleware(['permission:manage_production'])->group(function () {
            Route::post('calculate-bom', [ProductionController::class, 'calculateBom']);
            Route::post('calculate-preview', [ProductionController::class, 'calculatePreview']);
            Route::post('/', [ProductionController::class, 'store']);
            Route::put('{production_uid}', [ProductionController::class, 'update']);
            Route::post('{production_uid}/finalize', [ProductionController::class, 'finalize']);
            Route::delete('{production_uid}', [ProductionController::class, 'destroy']);
            Route::post('{production_uid}/void', [ProductionController::class, 'void']);
        });
    });

    // 4e. Price Recommendations & Cost Component Mapping (30-Day Rolling Full Cost Pricing)
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:production', 'business.type:confectionery,retail'])->group(function () {
        Route::middleware(['permission:view_products|manage_products|view_production|manage_production'])->group(function () {
            Route::get('price-recommendations/cost-mappings', [PricingCostMappingController::class, 'index']);
            Route::get('price-recommendations/summary', [PriceRecommendationController::class, 'summary']);
            Route::get('price-recommendations', [PriceRecommendationController::class, 'index']);
            Route::get('products/{product_uid}/price-recommendation', [PriceRecommendationController::class, 'show']);
            Route::get('products/{product_uid}/price-recommendations/history', [PriceRecommendationController::class, 'history']);
        });

        Route::middleware(['permission:manage_production|manage_expenses|manage_products'])->group(function () {
            Route::put('price-recommendations/cost-mappings', [PricingCostMappingController::class, 'sync']);
        });

        Route::middleware(['permission:manage_products|manage_production'])->group(function () {
            Route::post('price-recommendations/calculate-bulk', [PriceRecommendationController::class, 'calculateBulk']);
            Route::post('products/{product_uid}/price-recommendation/calculate', [PriceRecommendationController::class, 'calculate']);
        });

        Route::middleware(['permission:manage_products'])->group(function () {
            Route::post('products/{product_uid}/price-recommendation/apply', [PriceRecommendationController::class, 'apply']);
        });
    });

    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:multi_store'])->prefix('request-transfer')->group(function () {
        Route::middleware(['permission:view_request_transfers|manage_request_transfers'])->group(function () {
            Route::get('incoming', [RequestTransferController::class, 'incoming']);
            Route::get('outgoing', [RequestTransferController::class, 'outgoing']);
            Route::get('summary/{summary_uid}', [RequestTransferController::class, 'show']);
        });
        Route::middleware(['permission:manage_request_transfers'])->group(function () {
            Route::post('/', [RequestTransferController::class, 'store']);
            Route::post('summary/{summary_uid}/reject', [RequestTransferController::class, 'reject']);
            Route::post('summary/{summary_uid}/order', [RequestTransferController::class, 'order']);
            Route::post('summary/{summary_uid}/send', [RequestTransferController::class, 'send']);
        });
    });

    // Store Remittances (Requires multi_store addon)
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:multi_store'])->prefix('store-remittances')->group(function () {
        Route::middleware(['permission:view_remittances|create_remittances|verify_remittances'])->group(function () {
            Route::get('unsettled', [StoreRemittanceController::class, 'unsettled']);
            Route::get('unsettled-items', [StoreRemittanceController::class, 'unsettledItems']);
            Route::get('unsettle-items', [StoreRemittanceController::class, 'unsettledItems']);
            Route::get('consignment-stock', [StoreRemittanceController::class, 'consignmentStock']);
            Route::get('/', [StoreRemittanceController::class, 'index']);
            Route::get('{uid}', [StoreRemittanceController::class, 'show'])->whereUuid('uid');
        });

        Route::middleware(['permission:create_remittances'])->group(function () {
            Route::post('/', [StoreRemittanceController::class, 'store']);
        });

        Route::middleware(['permission:verify_remittances'])->group(function () {
            Route::post('{remittance}/verify', [StoreRemittanceController::class, 'verify'])->whereUuid('remittance');
            Route::post('{remittance}/reject', [StoreRemittanceController::class, 'reject'])->whereUuid('remittance');
        });
    });

    // 5. Expenses (Requires expenses addon)
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:expenses'])->group(function () {
        Route::middleware(['permission:view_expenses'])->group(function () {
            Route::get('expense-categories', [ExpenseCategoryController::class, 'index']);
            Route::get('expense-categories/{expense_category_uid}', [ExpenseCategoryController::class, 'show']);
            Route::get('expenses', [ExpenseController::class, 'index']);
            Route::get('expenses/upcoming-dues', [ExpenseController::class, 'upcomingDues']);
            Route::get('expenses/{expense_uid}', [ExpenseController::class, 'show']);
        });

        Route::middleware(['permission:manage_expenses'])->group(function () {
            Route::post('expense-categories', [ExpenseCategoryController::class, 'store']);
            Route::put('expense-categories/{expense_category_uid}', [ExpenseCategoryController::class, 'update']);
            Route::delete('expense-categories/{expense_category_uid}', [ExpenseCategoryController::class, 'destroy']);

            Route::post('expenses', [ExpenseController::class, 'store']);
            Route::put('expenses/{expense_uid}', [ExpenseController::class, 'update']);
            Route::delete('expenses/{expense_uid}', [ExpenseController::class, 'destroy']);
        });
    });

    // 5b. Asset Management & Depreciation
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:assets'])->group(function () {
        Route::middleware(['permission:view_assets|manage_assets'])->group(function () {
            Route::get('asset-categories', [AssetCategoryController::class, 'index']);
            Route::get('asset-categories/{uid}', [AssetCategoryController::class, 'show']);

            Route::get('assets', [AssetController::class, 'index']);
            Route::get('assets/summary', [AssetController::class, 'summary']);
            Route::get('assets/{uid}', [AssetController::class, 'show']);

            Route::get('assets/{asset_uid}/penyusutan', [AssetPenyusutanController::class, 'index']);
        });

        Route::middleware(['permission:manage_assets'])->group(function () {
            Route::post('asset-categories', [AssetCategoryController::class, 'store']);
            Route::put('asset-categories/{uid}', [AssetCategoryController::class, 'update']);
            Route::delete('asset-categories/{uid}', [AssetCategoryController::class, 'destroy']);

            Route::post('assets', [AssetController::class, 'store']);
            Route::post('assets/{uid}/sell', [AssetController::class, 'sell']);
            Route::put('assets/{uid}', [AssetController::class, 'update']);
            Route::delete('assets/{uid}', [AssetController::class, 'destroy']);

            Route::post('assets/{asset_uid}/penyusutan', [AssetPenyusutanController::class, 'store']);
            Route::post('assets/penyusutan/bulk', [AssetPenyusutanController::class, 'bulkStore']);
            Route::delete('assets/penyusutan/{penyusutan_uid}', [AssetPenyusutanController::class, 'destroy']);
        });
    });

    // 6. Chart of Accounts
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:accounting'])->group(function () {
        Route::middleware(['permission:view_chart_of_accounts'])->group(function () {
            Route::get('chart-of-accounts', [ChartOfAccountController::class, 'index']);
            Route::get('chart-of-accounts/flat', [ChartOfAccountController::class, 'flat']);
            Route::get('chart-of-accounts/type/{tipe}', [ChartOfAccountController::class, 'byType']);
            Route::get('chart-of-accounts/{chart_of_account_uid}', [ChartOfAccountController::class, 'show']);
        });

        Route::middleware(['permission:manage_chart_of_accounts'])->group(function () {
            Route::post('chart-of-accounts', [ChartOfAccountController::class, 'store']);
            Route::put('chart-of-accounts/{chart_of_account_uid}', [ChartOfAccountController::class, 'update']);
            Route::delete('chart-of-accounts/{chart_of_account_uid}', [ChartOfAccountController::class, 'destroy']);
            Route::get('coa-mappings', [CoaMappingController::class, 'index']);
            Route::put('coa-mappings', [CoaMappingController::class, 'update']);
            Route::get('coa-counterpart-mappings', [CoaCounterpartMappingController::class, 'index']);
            Route::get('coa-counterpart-mappings/{uid}', [CoaCounterpartMappingController::class, 'getByUid']);
            Route::post('coa-counterpart-mappings', [CoaCounterpartMappingController::class, 'store']);
            Route::put('coa-counterpart-mappings/{uid}', [CoaCounterpartMappingController::class, 'update']);
            Route::delete('coa-counterpart-mappings/{uid}', [CoaCounterpartMappingController::class, 'destroy']);
            Route::post('ledger/backfill', [LedgerController::class, 'backfill']);
            Route::get('ledger/backfill/status', [LedgerController::class, 'backfillStatus']);
        });
    });

    // Manual Journals
    Route::middleware(['auth:sanctum', 'store.context', 'license.addon:accounting'])->group(function () {
        Route::middleware(['permission:view_manual_journals|manage_manual_journals'])->group(function () {
            Route::get('manual-journals', [ManualJournalController::class, 'index']);
            Route::get('manual-journals/{id}', [ManualJournalController::class, 'show']);
        });

        Route::middleware(['permission:manage_manual_journals'])->group(function () {
            Route::post('manual-journals', [ManualJournalController::class, 'store']);
            Route::put('manual-journals/{id}', [ManualJournalController::class, 'update']);
            Route::delete('manual-journals/{id}', [ManualJournalController::class, 'destroy']);
        });
    });

    // QZ
    Route::prefix('qz')->group(function () {
        Route::get('/certificate', [QzTrayController::class, 'certificate']);
        Route::post('/sign', [QzTrayController::class, 'sign']);
    });
});
