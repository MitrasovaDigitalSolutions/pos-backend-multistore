# Expense Tracking Design Spec

This document details the design for introducing **Expense Tracking** (e.g., wifi, electricity, rent) into the POS application, fully integrated with our **Separated Ledger Architecture**, **Activity Logs**, and **Financial Reporting**.

---

## 1. Database Schema Design

We will create two new tables and update the existing `cash_ledger` table:

### `expense_categories` (Master Data)
Stores customizable categories of expenses.
*   `id` (BigInt, Primary Key, Auto-increment)
*   `nama` (Varchar, Unique) - e.g., `"Listrik"`, `"Wifi"`, `"Sewa Gedung"`
*   `keterangan` (Text, Nullable) - Description of the category
*   `is_recurring` (Boolean, Default `false`) - Distinguishes between recurring operational expenses (`true`) and one-time asset purchases (`false`)
*   `hari_jatuh_tempo` (Integer, Nullable) - For recurring expenses, the day of the month when payment is due (value between 1 and 31)
*   `created_at` / `updated_at` (Timestamps)

### `expenses` (Transaction Data)
Logs specific expense payments.
*   `id` (BigInt, Primary Key, Auto-increment)
*   `nomor_pengeluaran` (Varchar, Unique) - Dynamic generated tracking number, e.g. `EXP-202606190001`
*   `nama` (Varchar) - Transaction description name, defaults to `DDMMYY#CategoryName` (e.g., `190626#Listrik`) if not provided
*   `expense_category_id` (BigInt, Foreign Key to `expense_categories`, restrict on delete)
*   `cash_account_id` (BigInt, Foreign Key to `cash_accounts`, restrict on delete)
*   `amount` (Integer) - The amount paid (stored as positive integer)
*   `catatan` (Text, Nullable) - Additional notes
*   `tanggal` (Date) - Date of the expense
*   `user_id` (BigInt, Foreign Key to `users`) - The user who recorded the expense
*   `created_at` / `updated_at` (Timestamps)

### `cash_ledger` (Migration Update)
*   Add a nullable foreign key: `expense_id` (BigInt, Foreign Key to `expenses`, nullable, cascade on delete)

---

## 2. Model & Ledger Integration

### Observers / Boot Hooks on `Expense`
To ensure financial integrity, the ledger must automatically reflect expense records:
*   **On Created**: Insert a `credit` entry into the `cash_ledger` table:
    *   `cash_account_id` = `$expense->cash_account_id`
    *   `amount` = `-$expense->amount` (negative for cash outflow)
    *   `tipe` = `"credit"`
    *   `kategori` = `"expense"`
    *   `expense_id` = `$expense->id`
    *   *(Note: The ledger observer will automatically decrement the balance of the corresponding cash account).*
*   **On Updated**: Update the linked `cash_ledger` entry with the new `cash_account_id` and negative `amount`.
    *   *(Note: The ledger observer will automatically adjust the cash account balances by reversing old amounts and applying new amounts).*
*   **On Deleted**: The cascade on delete for `expense_id` will remove the associated `cash_ledger` entry.
    *   *(Note: The ledger observer's `deleted` hook will automatically reverse the outflow, incrementing the cash account balance back).*

---

## 3. API Endpoints & Permissions

### Endpoints
All endpoints will be prefix-grouped under `/api/v1/`:

| Method | URI | Action | Middleware / Permission |
|--------|-----|--------|-------------------------|
| **GET** | `/expense-categories` | List Categories | `view_expenses` |
| **POST** | `/expense-categories` | Create Category | `manage_expenses` |
| **PUT** | `/expense-categories/{id}` | Update Category | `manage_expenses` |
| **DELETE** | `/expense-categories/{id}` | Delete Category | `manage_expenses` |
| **GET** | `/expenses` | List/Filter Expenses | `view_expenses` |
| **GET** | `/expenses/upcoming-dues` | List Upcoming/Overdue Bills | `view_expenses` |
| **GET** | `/expenses/{id}` | Expense Details | `view_expenses` |
| **POST** | `/expenses` | Create Expense | `manage_expenses` |
| **PUT** | `/expenses/{id}` | Update Expense | `manage_expenses` |
| **DELETE** | `/expenses/{id}` | Delete/Void Expense | `manage_expenses` |

#### Upcoming/Overdue Logic (`GET /api/v1/expenses/upcoming-dues`)
This endpoint returns all recurring categories (`is_recurring = true` and `hari_jatuh_tempo` is not null) that do not have an expense logged in the current calendar month.
For each matching category, the API returns:
*   `category_name`: The category name (e.g., `"Wifi"`).
*   `hari_jatuh_tempo`: The day of the month it is due (e.g., `20`).
*   `tanggal_jatuh_tempo`: The calculated full date for the current month (e.g., `"2026-06-20"`).
*   `status`: 
    *   `"overdue"`: if the calculated due date is in the past (e.g. current date is 21st, due date was 20th).
    *   `"upcoming"`: if the calculated due date is today or in the future.
*   `days_left`: Number of days remaining until the due date (negative if overdue).

### Spatie Permissions
*   `manage_expenses`: Assigned to **Admin** and **Manajer Toko**
*   `view_expenses`: Assigned to **Admin**, **Manajer Toko**, and **Supervisor**

---

## 4. Activity Logs Integration

We will record standard actions to the `activity_logs` table:
*   `create_expense`: Logging `nomor_pengeluaran` and total amount.
*   `update_expense`: Logging the changes made.
*   `delete_expense`: Logging the removal/voiding of the expense.

---

## 5. Reports Integration

### Summary Report (`GET /api/v1/reports/summary`)
Add:
*   `total_expenses`: Sum of all expenses in the queried date range.
*   `total_recurring_expenses`: Sum of expenses from recurring categories (`is_recurring = true`).
*   `total_one_time_expenses`: Sum of expenses from one-time/asset categories (`is_recurring = false`).
*   `net_profit`: Computed as `gross_profit - total_expenses`.

### Chart Histories (`GET /api/v1/reports/chart-histories`)
*   Include `expenses` key along with `net_sales` and `gross_profit` inside the dynamic interval output data, so users can compare income vs. expenses over time (daily, weekly, monthly).

---

## 6. Verification and Testing

### Automated Feature Tests
*   `ExpenseCategoryTest`: Tests CRUD operations on categories, asserting validation rules (unique name) and permission restrictions.
*   `ExpenseManagementTest`:
    *   Verifies that creating an expense logs a credit to the cash ledger and decrements cash account balance.
    *   Verifies default naming pattern `DDMMYY#CategoryName` is auto-generated if `nama` is omitted.
    *   Verifies that updating/deleting adjustments are dynamically reflected in both the ledger and cash account balances.
    *   Tests permission rules (Cashier is blocked from managing or viewing; Supervisor is blocked from creating/updating/deleting but can view).
*   `ExpenseReportTest`: Verifies that total expenses and net profit calculations are correct in summaries and chart history responses.
