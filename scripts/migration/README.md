# Legacy Data Migration — `toko_1_3` (MySQL) → POS (PostgreSQL)

One-off scripts used to migrate the legacy POS database `toko_1_3` (MySQL dump)
into this Laravel POS backend (PostgreSQL, UUID primary keys).

These are **reference / reusable** scripts. They are not wired into the app and
are safe to keep out of the normal runtime path. Database credentials are read
from the project `.env` (no secrets hard-coded); the throwaway MySQL container
credentials are constants at the top of each phase script.

## Connection assumptions
- PostgreSQL reached at `127.0.0.1:5433` (an SSH tunnel to the server). Adjust
  the `PG_HOST` / `PG_PORT` constants if connecting differently.
- Source dump loaded into a temporary MySQL 8 container on `127.0.0.1:33061`.

## Flow

```
1. Load source
   docker run -d --name mig-mysql -e MYSQL_ROOT_PASSWORD=migrate123 \
       -p 33061:3306 mysql:8.0 --sql-mode=""
   # then import the dump with: SET SESSION sql_mode=''; <dump.sql>
   # (sql_mode='' tolerates legacy 0000-00-00 / 1899-12-30 defaults)

2. Create an empty target schema (structure only)
   php clone_structure.php ../../.env pos-bengkel_backup_xxxx migrasi_test

3. Seed auth into the target (in the app, with .env pointed at the schema)
   php artisan db:seed --class=RolePermissionSeeder --force
   php artisan db:seed --class=UserSeeder --force      # skip MemberSeeder

4. Phase 1 — master data (builds kode->uid map JSON)
   php phase1_master.php

5. Phase 2 — transactions (raw insert, bypasses observers -> no cash ledger)
   php phase2_transactions.php

6. Phase 3 — expenses (raw insert, bypasses observer -> no cash ledger)
   php phase3_expenses.php        # PG_SCHEMA can target sandbox or prod

7. Verify (row counts, FK integrity, app-layer Eloquent checks)

8. Promote into production (BACKUP FIRST)
   php clone_full.php ../../.env pos-bengkel pos_bengkel_premigrasi_xxxx
   php promote_to_prod.php        # truncates master+tx in DST, copies from SRC,
                                  # keeps users/roles/permissions/cash_accounts,
                                  # remaps user_uid -> admin

9. Cleanup: docker rm -f mig-mysql ; remove _mig_maps.json
```

## Scripts
| File | Purpose |
|------|---------|
| `clone_structure.php` | Create an empty schema (tables + sequences + FKs, no data). |
| `clone_full.php` | Full clone (structure + data) — backup / rollback point. |
| `phase1_master.php` | Migrate master data; build `kode -> uid` maps (`_mig_maps.json`). |
| `phase2_transactions.php` | Migrate sales & stock receivings (+ items); placeholder for unknown products. |
| `phase3_expenses.php` | Migrate expense categories & expenses. |
| `promote_to_prod.php` | Promote sandbox data into the production schema. |

## Key behaviours
- **Cash is reset**: `cash_ledger`, `stock_movements`, `cash_drawer_sessions`,
  `expenses` ledger effects are NOT created. Inserts use raw SQL to bypass
  Eloquent observers that would otherwise post cash ledger / deduct stock.
- **Money**: legacy `decimal` → integer Rupiah (rounded).
- **Booleans**: legacy `'True'/'False'` strings → boolean.
- **Dates**: placeholder dates (`0000-00-00`, `1899-12-30`) → `null`.
- **Barcode / phone**: empty or duplicate values → `null` (unique columns).
  Barcodes are kept **as-is** from the source (never regenerated).
- **Unknown product references**: routed to a placeholder product so sales/
  receiving items and their totals stay consistent.
- **Brands**: skipped (source had no brand data).

## Warnings
- `promote_to_prod.php`, `clone_full.php`, `clone_structure.php` write to the
  target DB; `promote_to_prod.php` is **destructive** (TRUNCATE). Always run
  `clone_full.php` to create a rollback point first.
- Re-running the phase scripts against a schema that already has data will
  create duplicates — run against a fresh/empty schema.
