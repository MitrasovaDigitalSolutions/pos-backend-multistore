# POS Backend

This is the comprehensive backend service for the Point of Sale (POS) application, built with **Laravel 11**. It provides a robust set of RESTful APIs to manage the entire lifecycle of a retail business, from inventory and purchasing to sales, cash flow, and reporting.

## 🚀 Key Features & Modules

### 1. Authentication & Security
- **Sanctum Authentication**: Secure API token-based authentication.
- **Role-Based Access Control (RBAC)**: Fine-grained permissions (e.g., `view_products`, `create_sales`, `manage_users`, `manage_purchase`).
- **Activity Logging**: Comprehensive audit trails of user actions and system changes.

### 2. Product Management
- **Catalog**: Manage Products, Categories, and Brands.
- **Barcodes**: Support for barcode scanning and bulk barcode printing.
- **Import/Export**: Bulk upload/download products using Excel/CSV templates.
- **Price Logs**: Track historical price changes for products.

### 3. Sales & Transactions (POS)
- **Checkout Engine**: Handles real-time stock deduction, tax calculation, and discounts.
- **Transaction History**: View detailed past transactions and reprint receipts (struk).
- **Payment Methods**: Supports multiple payment methods including cash, transfer, and debt (piutang).

### 4. Inventory Management
- **Stock Movements**: Track every single addition or deduction of stock.
- **Stock Opname (Audits)**: Conduct physical stock counts and finalize discrepancies.
- **Stock Adjustments**: Manually adjust stock levels for lost or damaged goods.

### 5. Purchasing & Supply Chain
- **Purchase Orders (PO)**: Create and track orders sent to suppliers.
- **Receivings**: Receive stock from suppliers, compare prices, and auto-update inventory.
- **Payments**: Manage outstanding debts to suppliers and track payments.
- **Returns (Retur)**: Process returns of defective items to suppliers and handle settlements.

### 6. Cash Flow & Drawer Management
- **Cash Accounts**: Manage multiple accounts (e.g., Cash Register, Main Safe, Bank).
- **Cashflow Tracking**: Track debits, credits, and transfers between accounts.
- **Cash Drawer Sessions**: Open/close cash registers, track cash-in/cash-out, and calculate expected balances per shift.

### 7. Member & Debt Management
- **Members/Customers**: Manage customer profiles and loyalty points.
- **Debt Tracking (Piutang)**: Track outstanding customer debts, view history, and process debt payments.

### 8. Expense Management
- **Expenses**: Record operational expenses (e.g., electricity, salaries).
- **Categories**: Organize expenses by category.
- **Upcoming Dues**: Track expenses that need to be paid soon.

### 9. Comprehensive Reporting
- **Dashboards**: Summary metrics, profit/loss (Laba/Rugi), and chart histories.
- **Sales Reports**: Daily sales, sales by category, and product vs. service analytics.
- **Financials**: Balance sheets, purchase summaries, and expense reports (available in JSON and Print layouts).

---

## 🛠️ Setup & Installation

### Local Development

1. **Install Dependencies**
   ```bash
   composer install
   ```

2. **Environment Configuration**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   *Configure your database credentials in the `.env` file.*

3. **Database Migration & Seeding**
   ```bash
   php artisan migrate --seed
   ```

4. **Run the Server**
   ```bash
   php artisan serve
   ```
   The API will be accessible at `http://127.0.0.1:8000/api/v1/`.

### API Documentation (Swagger)
Interactive API documentation is available via Swagger UI:
- **UI**: `http://127.0.0.1:8000/docs`
- **JSON**: `http://127.0.0.1:8000/docs/openapi.json`

### Testing
```bash
php artisan test
```

---

## 💾 Automated Backup & Restore

This application is configured with automated Google Drive backups using `spatie/laravel-backup` to ensure your data is always safe.

### Environment Configuration (`.env`)
To run this application in production (and enable Google Drive backups), you must properly configure your `.env` file. 

Here are the most critical variables you need to configure:

```env
# Application Settings
APP_NAME="Your App Name"
APP_ENV=production
APP_KEY=base64:...
APP_URL=https://api.yourdomain.com

# Database Connection
DB_CONNECTION=pgsql
DB_HOST=pos-backend-db-prod
DB_PORT=5432
DB_DATABASE=pos
DB_USERNAME=your_db_user
DB_PASSWORD=your_db_password

# Google Drive Backup Configuration
GOOGLE_DRIVE_CLIENT_ID=your_client_id
GOOGLE_DRIVE_CLIENT_SECRET=your_client_secret
GOOGLE_DRIVE_REFRESH_TOKEN=your_refresh_token
GOOGLE_DRIVE_FOLDER_ID=your_folder_name
```

### Automated Schedule
- **Cleanup**: Runs daily at `01:00 AM` and `01:00 PM` to delete old backups and save space using a smart Grandfather-Father-Son retention strategy.
- **Backup**: Runs daily at `02:00 AM` and `02:00 PM` to dump the PostgreSQL database, compress it into a `.zip` file, and upload it to Google Drive.
- The backups are neatly organized in Google Drive under a folder named exactly after your shop's name (configurable via the `app_name` setting in the database).

### How to Restore Data (Disaster Recovery)
In the event of data loss, you can easily restore the database from a backup file:

1. **Download the Backup**: Go to Google Drive, find the backup `.zip` file for the desired date, and download it.
2. **Extract**: Unzip the file and locate the `.sql` dump inside the `db-dumps/` folder.
3. **Upload to Server**: Upload this `.sql` file to your server (e.g., as `database.sql` inside the `/home/workspace/pos-backend-docker/` directory).
4. **Wipe Existing Data**: Before restoring, you **must completely empty the database** to avoid duplicate key errors:
   ```bash
   docker exec pos-backend-app-prod php artisan db:wipe --force
   ```
5. **Inject the Data**: Run this command to recreate all tables, relationships, and insert the data:
   ```bash
   cat database.sql | docker exec -i pos-backend-db-prod sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
   ```

Because the SQL file is generated by PostgreSQL's `pg_dump`, it contains all structural definitions and creates Foreign Keys *after* inserting the data. This 2-step process completely rebuilds the database perfectly from scratch.
