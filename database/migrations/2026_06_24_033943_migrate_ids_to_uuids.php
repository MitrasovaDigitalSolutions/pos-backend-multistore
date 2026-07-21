<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(function () {
            if (DB::getDriverName() === 'pgsql') {
                // Supabase/PostgreSQL can time out on the long table-alter steps in this migration.
                // SET LOCAL keeps the relaxed timeout scoped to this transaction only.
                DB::statement('SET LOCAL statement_timeout = 0');
            }

            // Disable foreign key checks for raw SQL updates
            Schema::disableForeignKeyConstraints();

            // Recreate Spatie tables on SQLite to define model_id as UUID from the start,
            // avoiding column drops and composite primary key alteration errors.
            if (DB::getDriverName() === 'sqlite') {
                Schema::dropIfExists('model_has_permissions');
                Schema::create('model_has_permissions', function (Blueprint $table) {
                    $table->unsignedBigInteger('permission_id');
                    $table->string('model_type');
                    $table->uuid('model_id');
                    $table->index(['model_id', 'model_type'], 'model_has_permissions_model_id_model_type_index');
                    $table->primary(['permission_id', 'model_id', 'model_type'], 'model_has_permissions_permission_model_type_primary');
                    $table->foreign('permission_id')->references('id')->on('permissions')->onDelete('cascade');
                });

                Schema::dropIfExists('model_has_roles');
                Schema::create('model_has_roles', function (Blueprint $table) {
                    $table->unsignedBigInteger('role_id');
                    $table->string('model_type');
                    $table->uuid('model_id');
                    $table->index(['model_id', 'model_type'], 'model_has_roles_model_id_model_type_index');
                    $table->primary(['role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
                    $table->foreign('role_id')->references('id')->on('roles')->onDelete('cascade');
                });
            }

            $tablesWithUid = [
                'users', 'categories', 'brands', 'suppliers', 'members', 'products',
                'activity_logs', 'cash_accounts', 'cash_drawer_sessions', 'cash_drawer_movements',
                'sales', 'sale_items', 'expenses', 'expense_categories', 'cash_ledger',
                'purchase_orders', 'purchase_order_items', 'stock_receivings', 'stock_receiving_items',
                'purchase_returns', 'purchase_return_items', 'purchase_return_settlements',
                'supplier_payments', 'supplier_credits', 'stock_movements', 'stock_opnames',
                'stock_opname_items', 'product_price_logs', 'product_import_jobs'
            ];

            $tablesWithStoreUid = [
                'users', 'categories', 'brands', 'suppliers', 'members', 'sales',
                'cash_drawer_sessions', 'purchase_orders', 'purchase_returns',
                'purchase_return_settlements', 'stock_movements', 'stock_receivings',
                'stock_opnames', 'supplier_payments', 'supplier_credits'
            ];

            // =========================================================================
            // STEP 1: Add new nullable 'uid' columns to all tables
            // =========================================================================
            foreach ($tablesWithUid as $table) {
                Schema::table($table, function (Blueprint $table) {
                    $table->uuid('uid')->nullable();
                });
            }

            // =========================================================================
            // STEP 2: Generate UUIDs for all existing records
            // =========================================================================
            foreach ($tablesWithUid as $table) {
                DB::table($table)->orderBy('id')->chunk(100, function ($rows) use ($table) {
                    foreach ($rows as $row) {
                        DB::table($table)->where('id', $row->id)->update([
                            'uid' => (string) Str::uuid()
                        ]);
                    }
                });
            }

            // =========================================================================
            // STEP 3: Add new nullable foreign key columns
            // =========================================================================
            Schema::table('products', function (Blueprint $table) {
                $table->uuid('category_uid')->nullable();
                $table->uuid('brand_uid')->nullable();
            });
            Schema::table('sessions', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable();
            });
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                $table->uuid('tokenable_uuid')->nullable();
            });
            if (DB::getDriverName() !== 'sqlite') {
                Schema::table('model_has_permissions', function (Blueprint $table) {
                    $table->uuid('model_uuid')->nullable();
                });
                Schema::table('model_has_roles', function (Blueprint $table) {
                    $table->uuid('model_uuid')->nullable();
                });
            }
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable();
                $table->uuid('model_uid')->nullable();
            });
            Schema::table('cash_drawer_sessions', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable();
                $table->uuid('closed_by_uid')->nullable();
            });
            Schema::table('cash_drawer_movements', function (Blueprint $table) {
                $table->uuid('cash_drawer_session_uid')->nullable();
                $table->uuid('user_uid')->nullable();
                $table->uuid('reference_uid')->nullable(); // replaces integer reference_id
            });
            Schema::table('sales', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable();
                $table->uuid('cash_drawer_session_uid')->nullable();
                $table->uuid('void_by_uid')->nullable();
                $table->uuid('member_uid')->nullable();
            });
            Schema::table('product_import_jobs', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable();
            });

            // Add store_uid columns (as nullable string/varchar) to all tables using store_id
            foreach ($tablesWithStoreUid as $table) {
                Schema::table($table, function (Blueprint $table) {
                    $table->string('store_uid')->nullable();
                });
            }
            Schema::table('sale_items', function (Blueprint $table) {
                $table->uuid('sale_uid')->nullable();
                $table->uuid('product_uid')->nullable();
            });
            Schema::table('expenses', function (Blueprint $table) {
                $table->uuid('expense_category_uid')->nullable();
                $table->uuid('cash_account_uid')->nullable();
                $table->uuid('user_uid')->nullable();
            });
            Schema::table('cash_ledger', function (Blueprint $table) {
                $table->uuid('cash_account_uid')->nullable();
                $table->uuid('sale_uid')->nullable();
                $table->uuid('supplier_payment_uid')->nullable();
                $table->uuid('purchase_return_settlement_uid')->nullable();
                $table->uuid('expense_uid')->nullable();
                $table->uuid('cash_drawer_movement_uid')->nullable();
                $table->uuid('stock_receiving_uid')->nullable();
                $table->uuid('cash_drawer_session_uid')->nullable();
            });
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->uuid('supplier_uid')->nullable();
                $table->uuid('user_uid')->nullable();
            });
            Schema::table('purchase_order_items', function (Blueprint $table) {
                $table->uuid('purchase_order_uid')->nullable();
                $table->uuid('product_uid')->nullable();
            });
            Schema::table('stock_receivings', function (Blueprint $table) {
                $table->uuid('purchase_order_uid')->nullable();
                $table->uuid('supplier_uid')->nullable();
                $table->uuid('user_uid')->nullable();
            });
            Schema::table('stock_receiving_items', function (Blueprint $table) {
                $table->uuid('stock_receiving_uid')->nullable();
                $table->uuid('product_uid')->nullable();
            });
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->uuid('supplier_uid')->nullable();
                $table->uuid('user_uid')->nullable();
                $table->uuid('stock_receiving_uid')->nullable();
            });
            Schema::table('purchase_return_items', function (Blueprint $table) {
                $table->uuid('purchase_return_uid')->nullable();
                $table->uuid('product_uid')->nullable();
            });
            Schema::table('purchase_return_settlements', function (Blueprint $table) {
                $table->uuid('purchase_return_uid')->nullable();
                $table->uuid('cash_account_uid')->nullable();
                $table->uuid('target_receiving_uid')->nullable();
            });
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->uuid('stock_receiving_uid')->nullable();
                $table->uuid('user_uid')->nullable();
                $table->uuid('cash_account_uid')->nullable();
                $table->uuid('void_by_uid')->nullable();
            });
            Schema::table('supplier_credits', function (Blueprint $table) {
                $table->uuid('supplier_uid')->nullable();
            });
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->uuid('product_uid')->nullable();
                $table->uuid('user_uid')->nullable();
                $table->uuid('referensi_uid')->nullable();
            });
            Schema::table('stock_opnames', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable();
            });
            Schema::table('stock_opname_items', function (Blueprint $table) {
                $table->uuid('stock_opname_uid')->nullable();
                $table->uuid('product_uid')->nullable();
            });
            Schema::table('product_price_logs', function (Blueprint $table) {
                $table->uuid('product_uid')->nullable();
                $table->uuid('user_uid')->nullable();
                $table->uuid('referensi_uid')->nullable();
            });

            // =========================================================================
            // STEP 4: Populate foreign key UUID relations
            // =========================================================================
            DB::statement("UPDATE products SET category_uid = (SELECT uid FROM categories WHERE categories.id = products.category_id) WHERE category_id IS NOT NULL");
            DB::statement("UPDATE products SET brand_uid = (SELECT uid FROM brands WHERE brands.id = products.brand_id) WHERE brand_id IS NOT NULL");
            DB::statement("UPDATE sessions SET user_uid = (SELECT uid FROM users WHERE users.id = sessions.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE personal_access_tokens SET tokenable_uuid = (SELECT uid FROM users WHERE users.id = personal_access_tokens.tokenable_id) WHERE tokenable_type = 'App\\\\Models\\\\User'");
            DB::statement("DELETE FROM personal_access_tokens WHERE tokenable_uuid IS NULL");
            if (DB::getDriverName() !== 'sqlite') {
                DB::statement("UPDATE model_has_permissions SET model_uuid = (SELECT uid FROM users WHERE users.id = model_has_permissions.model_id) WHERE model_type = 'App\\\\Models\\\\User'");
                DB::statement("UPDATE model_has_roles SET model_uuid = (SELECT uid FROM users WHERE users.id = model_has_roles.model_id) WHERE model_type = 'App\\\\Models\\\\User'");
                DB::statement("DELETE FROM model_has_permissions WHERE model_uuid IS NULL");
                DB::statement("DELETE FROM model_has_roles WHERE model_uuid IS NULL");
            }
            DB::statement("UPDATE activity_logs SET user_uid = (SELECT uid FROM users WHERE users.id = activity_logs.user_id) WHERE user_id IS NOT NULL");
            
            $modelTypes = [
                'App\\Models\\User' => 'users',
                'App\\Models\\Product' => 'products',
                'App\\Models\\Category' => 'categories',
                'App\\Models\\Brand' => 'brands',
                'App\\Models\\Supplier' => 'suppliers',
                'App\\Models\\Member' => 'members',
                'App\\Models\\Sale' => 'sales',
                'App\\Models\\Expense' => 'expenses',
                'App\\Models\\ExpenseCategory' => 'expense_categories',
                'App\\Models\\PurchaseOrder' => 'purchase_orders',
                'App\\Models\\PurchaseReturn' => 'purchase_returns',
                'App\\Models\\StockReceiving' => 'stock_receivings',
                'App\\Models\\StockOpname' => 'stock_opnames',
            ];
            foreach ($modelTypes as $modelClass => $modelTable) {
                DB::statement("UPDATE activity_logs SET model_uid = (SELECT uid FROM {$modelTable} WHERE {$modelTable}.id = activity_logs.model_id) WHERE model_type = '{$modelClass}' AND model_id IS NOT NULL");
            }
            DB::statement("UPDATE cash_drawer_sessions SET user_uid = (SELECT uid FROM users WHERE users.id = cash_drawer_sessions.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE cash_drawer_sessions SET closed_by_uid = (SELECT uid FROM users WHERE users.id = cash_drawer_sessions.closed_by) WHERE closed_by IS NOT NULL");
            DB::statement("UPDATE cash_drawer_movements SET cash_drawer_session_uid = (SELECT uid FROM cash_drawer_sessions WHERE cash_drawer_sessions.id = cash_drawer_movements.cash_drawer_session_id) WHERE cash_drawer_session_id IS NOT NULL");
            DB::statement("UPDATE cash_drawer_movements SET user_uid = (SELECT uid FROM users WHERE users.id = cash_drawer_movements.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE sales SET user_uid = (SELECT uid FROM users WHERE users.id = sales.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE sales SET cash_drawer_session_uid = (SELECT uid FROM cash_drawer_sessions WHERE cash_drawer_sessions.id = sales.cash_drawer_session_id) WHERE cash_drawer_session_id IS NOT NULL");
            DB::statement("UPDATE sales SET void_by_uid = (SELECT uid FROM users WHERE users.id = sales.void_by) WHERE void_by IS NOT NULL");
            // ponytail: sales.member_id already UUID from 2026_06_23 migration, copy directly
            DB::statement("UPDATE sales SET member_uid = member_id WHERE member_id IS NOT NULL");
            DB::statement("UPDATE product_import_jobs SET user_uid = (SELECT uid FROM users WHERE users.id = product_import_jobs.user_id) WHERE user_id IS NOT NULL");

            // Populate store_uid by casting store_id to string
            foreach ($tablesWithStoreUid as $table) {
                DB::statement("UPDATE {$table} SET store_uid = CAST(store_id AS varchar) WHERE store_id IS NOT NULL");
            }
            DB::statement("UPDATE sale_items SET sale_uid = (SELECT uid FROM sales WHERE sales.id = sale_items.sale_id) WHERE sale_id IS NOT NULL");
            DB::statement("UPDATE sale_items SET product_uid = (SELECT uid FROM products WHERE products.id = sale_items.product_id) WHERE product_id IS NOT NULL");
            DB::statement("UPDATE expenses SET expense_category_uid = (SELECT uid FROM expense_categories WHERE expense_categories.id = expenses.expense_category_id) WHERE expense_category_id IS NOT NULL");
            DB::statement("UPDATE expenses SET cash_account_uid = (SELECT uid FROM cash_accounts WHERE cash_accounts.id = expenses.cash_account_id) WHERE cash_account_id IS NOT NULL");
            DB::statement("UPDATE expenses SET user_uid = (SELECT uid FROM users WHERE users.id = expenses.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE cash_ledger SET cash_account_uid = (SELECT uid FROM cash_accounts WHERE cash_accounts.id = cash_ledger.cash_account_id) WHERE cash_account_id IS NOT NULL");
            DB::statement("UPDATE cash_ledger SET sale_uid = (SELECT uid FROM sales WHERE sales.id = cash_ledger.sale_id) WHERE sale_id IS NOT NULL");
            DB::statement("UPDATE cash_ledger SET supplier_payment_uid = (SELECT uid FROM supplier_payments WHERE supplier_payments.id = cash_ledger.supplier_payment_id) WHERE supplier_payment_id IS NOT NULL");
            DB::statement("UPDATE cash_ledger SET purchase_return_settlement_uid = (SELECT uid FROM purchase_return_settlements WHERE purchase_return_settlements.id = cash_ledger.purchase_return_settlement_id) WHERE purchase_return_settlement_id IS NOT NULL");
            DB::statement("UPDATE cash_ledger SET expense_uid = (SELECT uid FROM expenses WHERE expenses.id = cash_ledger.expense_id) WHERE expense_id IS NOT NULL");
            DB::statement("UPDATE cash_ledger SET cash_drawer_movement_uid = (SELECT uid FROM cash_drawer_movements WHERE cash_drawer_movements.id = cash_ledger.cash_drawer_movement_id) WHERE cash_drawer_movement_id IS NOT NULL");
            DB::statement("UPDATE cash_ledger SET stock_receiving_uid = (SELECT uid FROM stock_receivings WHERE stock_receivings.id = cash_ledger.stock_receiving_id) WHERE stock_receiving_id IS NOT NULL");
            DB::statement("UPDATE cash_ledger SET cash_drawer_session_uid = (SELECT uid FROM cash_drawer_sessions WHERE cash_drawer_sessions.id = cash_ledger.cash_drawer_session_id) WHERE cash_drawer_session_id IS NOT NULL");
            DB::statement("UPDATE purchase_orders SET supplier_uid = (SELECT uid FROM suppliers WHERE suppliers.id = purchase_orders.supplier_id) WHERE supplier_id IS NOT NULL");
            DB::statement("UPDATE purchase_orders SET user_uid = (SELECT uid FROM users WHERE users.id = purchase_orders.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE purchase_order_items SET purchase_order_uid = (SELECT uid FROM purchase_orders WHERE purchase_orders.id = purchase_order_items.purchase_order_id) WHERE purchase_order_id IS NOT NULL");
            DB::statement("UPDATE purchase_order_items SET product_uid = (SELECT uid FROM products WHERE products.id = purchase_order_items.product_id) WHERE product_id IS NOT NULL");
            DB::statement("UPDATE stock_receivings SET purchase_order_uid = (SELECT uid FROM purchase_orders WHERE purchase_orders.id = stock_receivings.purchase_order_id) WHERE purchase_order_id IS NOT NULL");
            DB::statement("UPDATE stock_receivings SET supplier_uid = (SELECT uid FROM suppliers WHERE suppliers.id = stock_receivings.supplier_id) WHERE supplier_id IS NOT NULL");
            DB::statement("UPDATE stock_receivings SET user_uid = (SELECT uid FROM users WHERE users.id = stock_receivings.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE stock_receiving_items SET stock_receiving_uid = (SELECT uid FROM stock_receivings WHERE stock_receivings.id = stock_receiving_items.stock_receiving_id) WHERE stock_receiving_id IS NOT NULL");
            DB::statement("UPDATE stock_receiving_items SET product_uid = (SELECT uid FROM products WHERE products.id = stock_receiving_items.product_id) WHERE product_id IS NOT NULL");
            DB::statement("UPDATE purchase_returns SET supplier_uid = (SELECT uid FROM suppliers WHERE suppliers.id = purchase_returns.supplier_id) WHERE supplier_id IS NOT NULL");
            DB::statement("UPDATE purchase_returns SET user_uid = (SELECT uid FROM users WHERE users.id = purchase_returns.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE purchase_returns SET stock_receiving_uid = (SELECT uid FROM stock_receivings WHERE stock_receivings.id = purchase_returns.stock_receiving_id) WHERE stock_receiving_id IS NOT NULL");
            DB::statement("UPDATE purchase_return_items SET purchase_return_uid = (SELECT uid FROM purchase_returns WHERE purchase_returns.id = purchase_return_items.purchase_return_id) WHERE purchase_return_id IS NOT NULL");
            DB::statement("UPDATE purchase_return_items SET product_uid = (SELECT uid FROM products WHERE products.id = purchase_return_items.product_id) WHERE product_id IS NOT NULL");
            DB::statement("UPDATE purchase_return_settlements SET purchase_return_uid = (SELECT uid FROM purchase_returns WHERE purchase_returns.id = purchase_return_settlements.purchase_return_id) WHERE purchase_return_id IS NOT NULL");
            DB::statement("UPDATE purchase_return_settlements SET cash_account_uid = (SELECT uid FROM cash_accounts WHERE cash_accounts.id = purchase_return_settlements.cash_account_id) WHERE cash_account_id IS NOT NULL");
            DB::statement("UPDATE purchase_return_settlements SET target_receiving_uid = (SELECT uid FROM stock_receivings WHERE stock_receivings.id = purchase_return_settlements.target_receiving_id) WHERE target_receiving_id IS NOT NULL");
            DB::statement("UPDATE supplier_payments SET stock_receiving_uid = (SELECT uid FROM stock_receivings WHERE stock_receivings.id = supplier_payments.stock_receiving_id) WHERE stock_receiving_id IS NOT NULL");
            DB::statement("UPDATE supplier_payments SET user_uid = (SELECT uid FROM users WHERE users.id = supplier_payments.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE supplier_payments SET cash_account_uid = (SELECT uid FROM cash_accounts WHERE cash_accounts.id = supplier_payments.cash_account_id) WHERE cash_account_id IS NOT NULL");
            DB::statement("UPDATE supplier_payments SET void_by_uid = (SELECT uid FROM users WHERE users.id = supplier_payments.void_by) WHERE void_by IS NOT NULL");
            DB::statement("UPDATE supplier_credits SET supplier_uid = (SELECT uid FROM suppliers WHERE suppliers.id = supplier_credits.supplier_id) WHERE supplier_id IS NOT NULL");
            DB::statement("UPDATE stock_movements SET product_uid = (SELECT uid FROM products WHERE products.id = stock_movements.product_id) WHERE product_id IS NOT NULL");
            DB::statement("UPDATE stock_movements SET user_uid = (SELECT uid FROM users WHERE users.id = stock_movements.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE stock_movements SET referensi_uid = (SELECT uid FROM sales WHERE sales.id = stock_movements.referensi_id) WHERE referensi_tipe = 'sale' AND referensi_id IS NOT NULL");
            DB::statement("UPDATE stock_movements SET referensi_uid = (SELECT uid FROM stock_receivings WHERE stock_receivings.id = stock_movements.referensi_id) WHERE referensi_tipe = 'receiving' AND referensi_id IS NOT NULL");
            DB::statement("UPDATE stock_movements SET referensi_uid = (SELECT uid FROM stock_opnames WHERE stock_opnames.id = stock_movements.referensi_id) WHERE referensi_tipe = 'opname' AND referensi_id IS NOT NULL");
            DB::statement("UPDATE stock_opnames SET user_uid = (SELECT uid FROM users WHERE users.id = stock_opnames.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE stock_opname_items SET stock_opname_uid = (SELECT uid FROM stock_opnames WHERE stock_opnames.id = stock_opname_items.stock_opname_id) WHERE stock_opname_id IS NOT NULL");
            DB::statement("UPDATE stock_opname_items SET product_uid = (SELECT uid FROM products WHERE products.id = stock_opname_items.product_id) WHERE product_id IS NOT NULL");
            DB::statement("UPDATE product_price_logs SET product_uid = (SELECT uid FROM products WHERE products.id = product_price_logs.product_id) WHERE product_id IS NOT NULL");
            DB::statement("UPDATE product_price_logs SET user_uid = (SELECT uid FROM users WHERE users.id = product_price_logs.user_id) WHERE user_id IS NOT NULL");
            DB::statement("UPDATE product_price_logs SET referensi_uid = (SELECT uid FROM stock_receivings WHERE stock_receivings.id = product_price_logs.referensi_id) WHERE referensi_id IS NOT NULL");

            // =========================================================================
            // STEP 5: Drop old foreign key constraints
            // =========================================================================
            // In PostgreSQL, dropping primary keys requires dropping foreign key constraints first.
            // Let's drop constraint references explicitly using Schema dropForeign where possible,
            // or raw SQL for spatie pivot tables.
            
            // Spatie pivot tables
            if (DB::getDriverName() !== 'sqlite') {
                DB::statement("ALTER TABLE model_has_permissions DROP CONSTRAINT IF EXISTS model_has_permissions_permission_model_type_primary");
                DB::statement("ALTER TABLE model_has_roles DROP CONSTRAINT IF EXISTS model_has_roles_role_model_type_primary");
            }

            Schema::table('products', function (Blueprint $table) {
                $table->dropForeign(['category_id']);
                $table->dropForeign(['brand_id']);
            });
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->dropForeign(['user_id']);
                $table->dropIndex(['model_type', 'model_id']);
            });
            Schema::table('cash_drawer_sessions', function (Blueprint $table) {
                $table->dropForeign(['user_id']);
                $table->dropForeign(['closed_by']);
            });
            Schema::table('cash_drawer_movements', function (Blueprint $table) {
                $table->dropForeign(['cash_drawer_session_id']);
                $table->dropForeign(['user_id']);
            });
            Schema::table('sales', function (Blueprint $table) {
                $table->dropForeign(['user_id']);
                $table->dropForeign(['cash_drawer_session_id']);
                $table->dropForeign(['void_by']);
            });
            // sales.member_id was added as a bare uuid column (no FK), so the
            // constraint may not exist. Drop only if present.
            if (DB::getDriverName() !== 'sqlite') {
                DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_member_id_foreign');
            }
            Schema::table('product_import_jobs', function (Blueprint $table) {
                $table->dropForeign(['user_id']);
            });
            Schema::table('sale_items', function (Blueprint $table) {
                $table->dropForeign(['sale_id']);
                $table->dropForeign(['product_id']);
            });
            Schema::table('expenses', function (Blueprint $table) {
                $table->dropForeign(['expense_category_id']);
                $table->dropForeign(['cash_account_id']);
                $table->dropForeign(['user_id']);
            });
            Schema::table('cash_ledger', function (Blueprint $table) {
                $table->dropForeign(['cash_account_id']);
                $table->dropForeign(['sale_id']);
                $table->dropForeign(['supplier_payment_id']);
                $table->dropForeign(['purchase_return_settlement_id']);
                $table->dropForeign(['expense_id']);
                $table->dropForeign(['cash_drawer_movement_id']);
                $table->dropForeign(['stock_receiving_id']);
                $table->dropForeign(['cash_drawer_session_id']);
            });
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->dropForeign(['supplier_id']);
                $table->dropForeign(['user_id']);
            });
            Schema::table('purchase_order_items', function (Blueprint $table) {
                $table->dropForeign(['purchase_order_id']);
                $table->dropForeign(['product_id']);
            });
            Schema::table('stock_receivings', function (Blueprint $table) {
                $table->dropForeign(['purchase_order_id']);
                $table->dropForeign(['supplier_id']);
                $table->dropForeign(['user_id']);
            });
            Schema::table('stock_receiving_items', function (Blueprint $table) {
                $table->dropForeign(['stock_receiving_id']);
                $table->dropForeign(['product_id']);
            });
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->dropForeign(['supplier_id']);
                $table->dropForeign(['user_id']);
                $table->dropForeign(['stock_receiving_id']);
            });
            Schema::table('purchase_return_items', function (Blueprint $table) {
                $table->dropForeign(['purchase_return_id']);
                $table->dropForeign(['product_id']);
            });
            Schema::table('purchase_return_settlements', function (Blueprint $table) {
                $table->dropForeign(['purchase_return_id']);
                $table->dropForeign(['cash_account_id']);
                $table->dropForeign(['target_receiving_id']);
            });
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->dropForeign(['stock_receiving_id']);
                $table->dropForeign(['user_id']);
                $table->dropForeign(['cash_account_id']);
                $table->dropForeign(['void_by']);
            });
            Schema::table('supplier_credits', function (Blueprint $table) {
                $table->dropForeign(['supplier_id']);
            });
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->dropForeign(['product_id']);
                $table->dropForeign(['user_id']);
            });
            Schema::table('stock_opnames', function (Blueprint $table) {
                $table->dropForeign(['user_id']);
            });
            Schema::table('stock_opname_items', function (Blueprint $table) {
                $table->dropForeign(['stock_opname_id']);
                $table->dropForeign(['product_id']);
            });
            Schema::table('product_price_logs', function (Blueprint $table) {
                $table->dropForeign(['product_id']);
                $table->dropForeign(['user_id']);
            });

            // =========================================================================
            // STEP 6: Drop original integer primary keys (drops constraints on PK columns)
            // =========================================================================
            if (DB::getDriverName() !== 'sqlite') {
                foreach ($tablesWithUid as $table) {
                    Schema::table($table, function (Blueprint $table) {
                        $table->dropPrimary();
                    });
                }
            }

            // =========================================================================
            // STEP 7: Drop old integer columns
            // =========================================================================
            if (DB::getDriverName() === 'sqlite') {
                $indexes = DB::select("SELECT name FROM sqlite_master WHERE type='index' AND name LIKE '%_id%'");
                foreach ($indexes as $index) {
                    try {
                        DB::statement("DROP INDEX IF EXISTS {$index->name}");
                    } catch (\Exception $e) {
                        // Ignore
                    }
                }
            }

            if (DB::getDriverName() !== 'sqlite') {
                foreach ($tablesWithUid as $table) {
                    Schema::table($table, function (Blueprint $table) {
                        $table->dropColumn('id');
                    });
                }
            }

            // On SQLite: make all old integer FK columns nullable (can't drop them, but we don't insert into them)
            if (DB::getDriverName() === 'sqlite') {
                $oldFkColumns = [
                    'products'                      => ['category_id', 'brand_id'],
                    'sessions'                      => ['user_id'],
                    'personal_access_tokens'        => ['tokenable_id'],
                    'activity_logs'                 => ['user_id', 'model_id'],
                    'cash_drawer_sessions'          => ['user_id', 'closed_by'],
                    'cash_drawer_movements'         => ['cash_drawer_session_id', 'user_id', 'reference_id'],
                    'sales'                         => ['user_id', 'cash_drawer_session_id', 'void_by'],
                    'product_import_jobs'           => ['user_id'],
                    'sale_items'                    => ['sale_id', 'product_id'],
                    'expenses'                      => ['expense_category_id', 'cash_account_id', 'user_id'],
                    'cash_ledger'                   => ['cash_account_id', 'sale_id', 'supplier_payment_id',
                                                        'purchase_return_settlement_id', 'expense_id',
                                                        'cash_drawer_movement_id', 'stock_receiving_id',
                                                        'cash_drawer_session_id'],
                    'purchase_orders'               => ['supplier_id', 'user_id'],
                    'purchase_order_items'          => ['purchase_order_id', 'product_id'],
                    'stock_receivings'              => ['purchase_order_id', 'supplier_id', 'user_id'],
                    'stock_receiving_items'         => ['stock_receiving_id', 'product_id'],
                    'purchase_returns'              => ['supplier_id', 'user_id', 'stock_receiving_id'],
                    'purchase_return_items'         => ['purchase_return_id', 'product_id'],
                    'purchase_return_settlements'   => ['purchase_return_id', 'cash_account_id', 'target_receiving_id'],
                    'supplier_payments'             => ['stock_receiving_id', 'user_id', 'cash_account_id', 'void_by'],
                    'supplier_credits'              => ['supplier_id'],
                    'stock_movements'               => ['product_id', 'user_id', 'referensi_id'],
                    'stock_opnames'                 => ['user_id'],
                    'stock_opname_items'            => ['stock_opname_id', 'product_id'],
                    'product_price_logs'            => ['product_id', 'user_id', 'referensi_id'],
                ];
                foreach ($tablesWithStoreUid as $tbl) {
                    if (!isset($oldFkColumns[$tbl])) $oldFkColumns[$tbl] = [];
                    $oldFkColumns[$tbl][] = 'store_id';
                }
                foreach ($oldFkColumns as $tblName => $cols) {
                    foreach ($cols as $col) {
                        try {
                            Schema::table($tblName, function (Blueprint $bp) use ($col) {
                                $bp->integer($col)->nullable()->change();
                            });
                        } catch (\Exception $e) {
                            // Column may not exist or already nullable — skip
                        }
                    }
                }
            }

            // Also drop old integer relations from relationed tables (non-SQLite only)
            if (DB::getDriverName() !== 'sqlite') {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn(['category_id', 'brand_id']);
            });
            Schema::table('sessions', function (Blueprint $table) {
                $table->dropIndex(['user_id']);
                $table->dropColumn('user_id');
            });
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                $table->dropIndex(['tokenable_type', 'tokenable_id']);
                $table->dropColumn('tokenable_id');
            });
            Schema::table('model_has_permissions', function (Blueprint $table) {
                $table->dropColumn('model_id');
            });
            Schema::table('model_has_roles', function (Blueprint $table) {
                $table->dropColumn('model_id');
            });
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->dropColumn(['user_id', 'model_id']);
            });
            Schema::table('cash_drawer_sessions', function (Blueprint $table) {
                $table->dropColumn(['user_id', 'closed_by']);
            });
            Schema::table('cash_drawer_movements', function (Blueprint $table) {
                $table->dropColumn(['cash_drawer_session_id', 'user_id']);
            });
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn(['user_id', 'cash_drawer_session_id', 'void_by', 'member_id']);
            });
            Schema::table('product_import_jobs', function (Blueprint $table) {
                $table->dropColumn('user_id');
            });

            // Drop store_id columns from all tables using store_id
            foreach ($tablesWithStoreUid as $table) {
                Schema::table($table, function (Blueprint $table) {
                    $table->dropColumn('store_id');
                });
            }
            Schema::table('sale_items', function (Blueprint $table) {
                $table->dropColumn(['sale_id', 'product_id']);
            });
            Schema::table('expenses', function (Blueprint $table) {
                $table->dropColumn(['expense_category_id', 'cash_account_id', 'user_id']);
            });
            Schema::table('cash_ledger', function (Blueprint $table) {
                $table->dropColumn([
                    'cash_account_id', 'sale_id', 'supplier_payment_id',
                    'purchase_return_settlement_id', 'expense_id', 'cash_drawer_movement_id',
                    'stock_receiving_id', 'cash_drawer_session_id'
                ]);
            });
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->dropColumn(['supplier_id', 'user_id']);
            });
            Schema::table('purchase_order_items', function (Blueprint $table) {
                $table->dropColumn(['purchase_order_id', 'product_id']);
            });
            Schema::table('stock_receivings', function (Blueprint $table) {
                $table->dropColumn(['purchase_order_id', 'supplier_id', 'user_id']);
            });
            Schema::table('stock_receiving_items', function (Blueprint $table) {
                $table->dropColumn(['stock_receiving_id', 'product_id']);
            });
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->dropColumn(['supplier_id', 'user_id', 'stock_receiving_id']);
            });
            Schema::table('purchase_return_items', function (Blueprint $table) {
                $table->dropColumn(['purchase_return_id', 'product_id']);
            });
            Schema::table('purchase_return_settlements', function (Blueprint $table) {
                $table->dropColumn(['purchase_return_id', 'cash_account_id', 'target_receiving_id']);
            });
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->dropColumn(['stock_receiving_id', 'user_id', 'cash_account_id', 'void_by']);
            });
            Schema::table('supplier_credits', function (Blueprint $table) {
                $table->dropColumn(['supplier_id']);
            });
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->dropColumn(['product_id', 'user_id', 'referensi_id']);
            });
            Schema::table('stock_opnames', function (Blueprint $table) {
                $table->dropColumn('user_id');
            });
            Schema::table('stock_opname_items', function (Blueprint $table) {
                $table->dropColumn(['stock_opname_id', 'product_id']);
            });
            Schema::table('product_price_logs', function (Blueprint $table) {
                $table->dropColumn(['product_id', 'user_id', 'referensi_id']);
            });
            } // end !sqlite

            // =========================================================================
            // STEP 8: Make 'uid' columns primary keys and set them NOT NULL
            // =========================================================================
            if (DB::getDriverName() !== 'sqlite') {
                foreach ($tablesWithUid as $table) {
                    Schema::table($table, function (Blueprint $table) {
                        $table->uuid('uid')->nullable(false)->change();
                        $table->primary('uid');
                    });
                }
            }

            // Rename relation columns to official names and make required ones NOT NULL (non-SQLite only)
            if (DB::getDriverName() !== 'sqlite') {
            Schema::table('products', function (Blueprint $table) {
                // category_uid and brand_uid were created with their final names above.
            });
            Schema::table('sessions', function (Blueprint $table) {
                // user_uid was created with its final name above.
            });
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                $table->renameColumn('tokenable_uuid', 'tokenable_id');
                $table->string('tokenable_id')->nullable(false)->change();
            });
            Schema::table('model_has_permissions', function (Blueprint $table) {
                $table->renameColumn('model_uuid', 'model_id');
                $table->uuid('model_id')->nullable(false)->change();
                $table->primary(['permission_id', 'model_id', 'model_type'], 'model_has_permissions_permission_model_type_primary');
            });
            Schema::table('model_has_roles', function (Blueprint $table) {
                $table->renameColumn('model_uuid', 'model_id');
                $table->uuid('model_id')->nullable(false)->change();
                $table->primary(['role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
            });
            Schema::table('activity_logs', function (Blueprint $table) {
                // user_uid is nullable
            });
            } // end !sqlite for rename block
 
            if (DB::getDriverName() !== 'sqlite') {
            Schema::table('cash_drawer_sessions', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('cash_drawer_movements', function (Blueprint $table) {
                $table->uuid('cash_drawer_session_uid')->nullable(false)->change();
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('sales', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('sale_items', function (Blueprint $table) {
                $table->uuid('sale_uid')->nullable(false)->change();
                $table->uuid('product_uid')->nullable(false)->change();
            });
            Schema::table('expenses', function (Blueprint $table) {
                $table->uuid('expense_category_uid')->nullable(false)->change();
                $table->uuid('cash_account_uid')->nullable(false)->change();
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('cash_ledger', function (Blueprint $table) {
                $table->uuid('cash_account_uid')->nullable(false)->change();
            });
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->uuid('supplier_uid')->nullable(false)->change();
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('purchase_order_items', function (Blueprint $table) {
                $table->uuid('purchase_order_uid')->nullable(false)->change();
                $table->uuid('product_uid')->nullable(false)->change();
            });
            Schema::table('stock_receivings', function (Blueprint $table) {
                $table->uuid('supplier_uid')->nullable(false)->change();
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('stock_receiving_items', function (Blueprint $table) {
                $table->uuid('stock_receiving_uid')->nullable(false)->change();
                $table->uuid('product_uid')->nullable(false)->change();
            });
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->uuid('supplier_uid')->nullable(false)->change();
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('purchase_return_items', function (Blueprint $table) {
                $table->uuid('purchase_return_uid')->nullable(false)->change();
                $table->uuid('product_uid')->nullable(false)->change();
            });
            Schema::table('purchase_return_settlements', function (Blueprint $table) {
                $table->uuid('purchase_return_uid')->nullable(false)->change();
            });
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->uuid('stock_receiving_uid')->nullable(false)->change();
                $table->uuid('user_uid')->nullable(false)->change();
                $table->uuid('cash_account_uid')->nullable(false)->change();
            });
            Schema::table('supplier_credits', function (Blueprint $table) {
                $table->uuid('supplier_uid')->nullable(false)->change();
            });
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->uuid('product_uid')->nullable(false)->change();
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('stock_opnames', function (Blueprint $table) {
                $table->uuid('user_uid')->nullable(false)->change();
            });
            Schema::table('stock_opname_items', function (Blueprint $table) {
                $table->uuid('stock_opname_uid')->nullable(false)->change();
                $table->uuid('product_uid')->nullable(false)->change();
            });
            Schema::table('product_price_logs', function (Blueprint $table) {
                $table->uuid('product_uid')->nullable(false)->change();
                $table->uuid('user_uid')->nullable(false)->change();
            });

            // =========================================================================
            // STEP 9: Recreate all foreign key constraints
            // =========================================================================
            Schema::table('products', function (Blueprint $table) {
                $table->foreign('category_uid')->references('uid')->on('categories')->onDelete('set null');
                $table->foreign('brand_uid')->references('uid')->on('brands')->onDelete('set null');
            });
            Schema::table('sessions', function (Blueprint $table) {
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('cascade');
            });
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('set null');
                $table->index(['model_type', 'model_uid']);
            });
            Schema::table('cash_drawer_sessions', function (Blueprint $table) {
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
                $table->foreign('closed_by_uid')->references('uid')->on('users')->onDelete('set null');
            });
            Schema::table('cash_drawer_movements', function (Blueprint $table) {
                $table->foreign('cash_drawer_session_uid')->references('uid')->on('cash_drawer_sessions')->onDelete('cascade');
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
            });
            Schema::table('sales', function (Blueprint $table) {
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
                $table->foreign('cash_drawer_session_uid')->references('uid')->on('cash_drawer_sessions')->onDelete('set null');
                $table->foreign('void_by_uid')->references('uid')->on('users')->onDelete('set null');
                $table->foreign('member_uid')->references('uid')->on('members')->onDelete('set null');
            });
            Schema::table('product_import_jobs', function (Blueprint $table) {
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('set null');
            });
            Schema::table('sale_items', function (Blueprint $table) {
                $table->foreign('sale_uid')->references('uid')->on('sales')->onDelete('cascade');
                $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            });
            Schema::table('expenses', function (Blueprint $table) {
                $table->foreign('expense_category_uid')->references('uid')->on('expense_categories')->onDelete('restrict');
                $table->foreign('cash_account_uid')->references('uid')->on('cash_accounts')->onDelete('restrict');
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
            });
            Schema::table('cash_ledger', function (Blueprint $table) {
                $table->foreign('cash_account_uid')->references('uid')->on('cash_accounts')->onDelete('restrict');
                $table->foreign('sale_uid')->references('uid')->on('sales')->onDelete('cascade');
                $table->foreign('supplier_payment_uid')->references('uid')->on('supplier_payments')->onDelete('cascade');
                $table->foreign('purchase_return_settlement_uid')->references('uid')->on('purchase_return_settlements')->onDelete('cascade');
                $table->foreign('expense_uid')->references('uid')->on('expenses')->onDelete('cascade');
                $table->foreign('cash_drawer_movement_uid')->references('uid')->on('cash_drawer_movements')->onDelete('cascade');
                $table->foreign('stock_receiving_uid')->references('uid')->on('stock_receivings')->onDelete('cascade');
                $table->foreign('cash_drawer_session_uid')->references('uid')->on('cash_drawer_sessions')->onDelete('cascade');
            });
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->foreign('supplier_uid')->references('uid')->on('suppliers')->onDelete('restrict');
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
            });
            Schema::table('purchase_order_items', function (Blueprint $table) {
                $table->foreign('purchase_order_uid')->references('uid')->on('purchase_orders')->onDelete('cascade');
                $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            });
            Schema::table('stock_receivings', function (Blueprint $table) {
                $table->foreign('purchase_order_uid')->references('uid')->on('purchase_orders')->onDelete('set null');
                $table->foreign('supplier_uid')->references('uid')->on('suppliers')->onDelete('restrict');
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
            });
            Schema::table('stock_receiving_items', function (Blueprint $table) {
                $table->foreign('stock_receiving_uid')->references('uid')->on('stock_receivings')->onDelete('cascade');
                $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            });
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->foreign('supplier_uid')->references('uid')->on('suppliers')->onDelete('restrict');
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
                $table->foreign('stock_receiving_uid')->references('uid')->on('stock_receivings')->onDelete('set null');
            });
            Schema::table('purchase_return_items', function (Blueprint $table) {
                $table->foreign('purchase_return_uid')->references('uid')->on('purchase_returns')->onDelete('cascade');
                $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            });
            Schema::table('purchase_return_settlements', function (Blueprint $table) {
                $table->foreign('purchase_return_uid')->references('uid')->on('purchase_returns')->onDelete('restrict');
                $table->foreign('cash_account_uid')->references('uid')->on('cash_accounts')->onDelete('restrict');
                $table->foreign('target_receiving_uid')->references('uid')->on('stock_receivings')->onDelete('restrict');
            });
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->foreign('stock_receiving_uid')->references('uid')->on('stock_receivings')->onDelete('restrict');
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
                $table->foreign('cash_account_uid')->references('uid')->on('cash_accounts')->onDelete('restrict');
                $table->foreign('void_by_uid')->references('uid')->on('users')->onDelete('set null');
            });
            Schema::table('supplier_credits', function (Blueprint $table) {
                $table->foreign('supplier_uid')->references('uid')->on('suppliers')->onDelete('restrict');
            });
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
            });
            Schema::table('stock_opnames', function (Blueprint $table) {
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
            });
            Schema::table('stock_opname_items', function (Blueprint $table) {
                $table->foreign('stock_opname_uid')->references('uid')->on('stock_opnames')->onDelete('cascade');
                $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            });
            Schema::table('product_price_logs', function (Blueprint $table) {
                $table->foreign('product_uid')->references('uid')->on('products')->onDelete('cascade');
                $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
            });
            }
 
            Schema::enableForeignKeyConstraints();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Reverting this migration is not supportable due to loss of the original auto-increment integers.
        // In a production environment, rollback would be done from a database backup if needed.
    }
};
