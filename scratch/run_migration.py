import os
import sys
import pg8000
import datetime
from decimal import Decimal, ROUND_HALF_UP

def load_env(env_path):
    """
    Loads environment variables from a Laravel .env file.
    """
    config = {}
    if not os.path.exists(env_path):
        raise FileNotFoundError(f".env file not found at {env_path}")
    with open(env_path, 'r', encoding='utf-8') as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith('#'):
                continue
            if '=' in line:
                key, val = line.split('=', 1)
                config[key.strip()] = val.strip().strip('"').strip("'")
    return config

def generate_ean13(seq_num):
    base = f"899{seq_num:09d}"
    odd_sum = sum(int(base[i]) for i in range(0, 12, 2))
    even_sum = sum(int(base[i]) for i in range(1, 12, 2))
    total_sum = odd_sum + 3 * even_sum
    check_digit = (10 - (total_sum % 10)) % 10
    return base + str(check_digit)

def round_price(val):
    if val is None:
        return 0
    val_str = f"{val:.6f}" if isinstance(val, float) else str(val)
    return int(Decimal(val_str).to_integral_value(rounding=ROUND_HALF_UP))

def get_or_create_lainnya_category(cursor_new, cat_map):
    if 'Lainnya' in cat_map:
        return cat_map['Lainnya']
        
    cursor_new.execute("SELECT id FROM categories WHERE nama = 'Lainnya';")
    row = cursor_new.fetchone()
    if row:
        cat_map['Lainnya'] = row[0]
        return row[0]
        
    cursor_new.execute(
        "INSERT INTO categories (store_id, nama, created_at, updated_at) VALUES (%s, %s, NOW(), NOW()) RETURNING id;",
        (1, 'Lainnya')
    )
    new_id = cursor_new.fetchone()[0]
    cat_map['Lainnya'] = new_id
    return new_id

def migrate_master_data(cursor_old, cursor_new):
    # 1. Categories
    cursor_old.execute("SELECT kode FROM kategori;")
    categories_rows = cursor_old.fetchall()
    cat_map = {}
    
    for row in categories_rows:
        old_code = row[0]
        old_code_clean = old_code.strip() if old_code else ""
        cursor_new.execute(
            "INSERT INTO categories (store_id, nama, created_at, updated_at) VALUES (%s, %s, NOW(), NOW()) RETURNING id;",
            (1, old_code_clean)
        )
        new_id = cursor_new.fetchone()[0]
        cat_map[old_code_clean] = new_id

    # 2. Suppliers
    cursor_old.execute("SELECT kode, nama, alamat, telp, nomor, email FROM supplier;")
    suppliers_rows = cursor_old.fetchall()
    sup_map = {}
    
    for row in suppliers_rows:
        old_code, nama, alamat, telp, nomor, email = row
        old_code_clean = old_code.strip() if old_code else ""
        nama_clean = nama.strip() if nama else ""
        alamat_clean = alamat.strip() if alamat else None
        email_clean = email.strip() if email else None
        
        phone = None
        if telp and telp.strip():
            phone = telp.strip()
        elif nomor and nomor.strip():
            phone = nomor.strip()
            
        cursor_new.execute(
            "INSERT INTO suppliers (store_id, nama, email, nomor_telepon, alamat, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, NOW(), NOW()) RETURNING id;",
            (1, nama_clean, email_clean, phone, alamat_clean)
        )
        new_id = cursor_new.fetchone()[0]
        if old_code_clean:
            sup_map[old_code_clean] = new_id

    # 3. Products
    cursor_old.execute("SELECT kode, nama, kategori, golongan, toko, gudang, hpp, harga_toko FROM barang;")
    products_rows = cursor_old.fetchall()
    prod_map = {}
    seq = 1
    
    for row in products_rows:
        old_code, nama, kategori, golongan, toko, gudang, hpp, harga_toko = row
        old_code_clean = old_code.strip() if old_code else ""
        nama_clean = nama.strip() if nama else ""
        merek_clean = golongan.strip() if golongan else None
        
        cat_name = kategori.strip() if kategori else None
        cat_id = None
        if cat_name:
            cat_id = cat_map.get(cat_name)
        if not cat_id:
            cat_id = get_or_create_lainnya_category(cursor_new, cat_map)
            
        stok = int(round_price(float(toko or 0) + float(gudang or 0)))
        harga_beli = round_price(hpp)
        harga_jual = round_price(harga_toko)
        # margin is a percentage, matching the Product model observer logic:
        # margin = ((harga_jual - harga_beli) / harga_beli) * 100, rounded to 2 dp
        # Capped to DECIMAL(5,2) range to guard against bad legacy data.
        if harga_beli > 0:
            margin = round(((harga_jual - harga_beli) / harga_beli) * 100, 2)
            margin = max(-999.99, min(999.99, margin))
        else:
            margin = 0.00
        barcode = generate_ean13(seq)
        seq += 1
        
        cursor_new.execute(
            "INSERT INTO products (nama, merek, stok, harga_beli, harga_jual, category_id, barcode, status, margin, created_at, updated_at) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s, 'active', %s, NOW(), NOW()) RETURNING id;",
            (nama_clean, merek_clean, stok, harga_beli, harga_jual, cat_id, barcode, margin)
        )
        new_id = cursor_new.fetchone()[0]
        prod_map[old_code_clean] = new_id
        
    return cat_map, sup_map, prod_map

def parse_and_combine_datetime(tanggal, jam):
    now = datetime.datetime.now()
    d = None
    if isinstance(tanggal, datetime.date):
        d = tanggal
    elif isinstance(tanggal, datetime.datetime):
        d = tanggal.date()
    elif isinstance(tanggal, str):
        cleaned_date = tanggal.strip()
        if cleaned_date:
            try:
                d = datetime.datetime.strptime(cleaned_date, "%Y-%m-%d").date()
            except ValueError:
                pass
                
    if d is None:
        return now

    t = datetime.time(0, 0, 0)
    if isinstance(jam, datetime.time):
        t = jam
    elif isinstance(jam, datetime.datetime):
        t = jam.time()
    elif isinstance(jam, datetime.timedelta):
        secs = int(jam.total_seconds())
        h = (secs // 3600) % 24
        m = (secs % 3600) // 60
        s = secs % 60
        t = datetime.time(h, m, s)
    elif isinstance(jam, str):
        cleaned_time = jam.strip()
        if cleaned_time:
            for fmt in ("%H:%M:%S", "%H:%M"):
                try:
                    t = datetime.datetime.strptime(cleaned_time, fmt).time()
                    break
                except ValueError:
                    pass
    return datetime.datetime.combine(d, t)

def migrate_transactions(cursor_old, cursor_new, prod_map):
    # 1. Migrate sales
    cursor_old.execute(
        "SELECT kode, tanggal, jam, subtotal, tax_rupiah, diskon_rupiah, jumlah, bayar, kembali, visa, jenis, nomor_visa "
        "FROM penjualan;"
    )
    sales_rows = cursor_old.fetchall()
    
    sales_map = {}
    sales_dt_map = {}
    
    for row in sales_rows:
        kode, tanggal, jam, subtotal, tax_rupiah, diskon_rupiah, jumlah, bayar, kembali, visa, jenis, nomor_visa = row
        old_code_clean = kode.strip() if kode else ""
        if not old_code_clean:
            continue
            
        legacy_dt = parse_and_combine_datetime(tanggal, jam)
        
        is_card = False
        if visa and str(visa).strip():
            is_card = True
        elif jenis and 'card' in str(jenis).lower():
            is_card = True
            
        metode_pembayaran = 'card' if is_card else 'cash'
        
        subtotal_val = round_price(subtotal)
        pajak = round_price(tax_rupiah)
        diskon = round_price(diskon_rupiah)
        total = round_price(jumlah)
        nominal_bayar = round_price(bayar)
        kembalian = round_price(kembali)
        
        cash_amount = total if not is_card else 0
        card_amount = total if is_card else 0
        
        jenis_kartu = str(visa).strip() if (is_card and visa) else None
        if jenis_kartu == "":
            jenis_kartu = None
            
        nomor_kartu_akhir = None
        if is_card and nomor_visa:
            nomor_visa_clean = str(nomor_visa).strip()
            if nomor_visa_clean:
                nomor_kartu_akhir = nomor_visa_clean[-4:]
                
        cursor_new.execute(
            "INSERT INTO sales (store_id, user_id, nomor_transaksi, subtotal, pajak, diskon, total, "
            "metode_pembayaran, nominal_bayar, kembalian, cash_amount, card_amount, jenis_kartu, "
            "nomor_kartu_akhir, status, is_offline, created_at, updated_at) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, 'completed', false, %s, %s) "
            "RETURNING id;",
            (1, 1, old_code_clean, subtotal_val, pajak, diskon, total,
             metode_pembayaran, nominal_bayar, kembalian, cash_amount, card_amount, jenis_kartu,
             nomor_kartu_akhir, legacy_dt, legacy_dt)
        )
        new_id = cursor_new.fetchone()[0]
        sales_map[old_code_clean] = new_id
        sales_dt_map[old_code_clean] = legacy_dt

    # 2. Cache product barcodes from target products database lookup
    cursor_new.execute("SELECT id, barcode FROM products;")
    product_barcodes = {row[0]: row[1] for row in cursor_new.fetchall()}

    # 3. Migrate sale items
    cursor_old.execute(
        "SELECT kode, kode_barang, nama_barang, harga, qty, subtotal, diskon_rupiah "
        "FROM itempenjualan;"
    )
    item_rows = cursor_old.fetchall()
    
    for row in item_rows:
        kode, kode_barang, nama_barang, harga, qty, subtotal_val_raw, diskon_rupiah = row
        old_sale_code = kode.strip() if kode else ""
        sale_id = sales_map.get(old_sale_code)
        if not sale_id:
            # skip orphans if old 'kode' not in map
            continue
            
        old_prod_code = kode_barang.strip() if kode_barang else ""
        product_id = prod_map.get(old_prod_code)
        if not product_id:
            # skip orphans if old 'kode_barang' not in map
            continue
            
        nama_barang_clean = nama_barang.strip() if nama_barang else ""
        barcode = product_barcodes.get(product_id)
        
        harga_satuan = round_price(harga)
        kuantitas = round_price(qty)
        subtotal_val = round_price(subtotal_val_raw)
        diskon_item = round_price(diskon_rupiah)
        sale_dt = sales_dt_map.get(old_sale_code, datetime.datetime.now())
        
        cursor_new.execute(
            "INSERT INTO sale_items (sale_id, product_id, nama_produk, barcode, harga_satuan, "
            "kuantitas, subtotal, is_taxable, diskon_item, created_at, updated_at) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s, true, %s, %s, %s);",
            (sale_id, product_id, nama_barang_clean, barcode, harga_satuan,
             kuantitas, subtotal_val, diskon_item, sale_dt, sale_dt)
        )
        
    return sales_map

def test_generate_barcode():
    print("Running test_generate_barcode...")
    bc1 = generate_ean13(1)
    assert bc1 == "8990000000013", f"Expected 8990000000013, got {bc1}"
    bc2 = generate_ean13(2)
    assert bc2 == "8990000000020", f"Expected 8990000000020, got {bc2}"
    print("test_generate_barcode: ALL PASSED\n")

def test_master_mappings():
    print("Running test_master_mappings...")
    # Mock old category and supplier fields
    old_cat_code = "OLI"
    new_cat_id = 5
    cat_map = {old_cat_code: new_cat_id}
    
    # Mock product fields
    name = "Oli Yamalube 1L"
    cost = 45000.00
    sell = 52000.50
    
    # Assert correct conversion
    assert round_price(cost) == 45000, f"Expected 45000, got {round_price(cost)}"
    assert round_price(sell) == 52001, f"Expected 52001, got {round_price(sell)}"
    print("test_master_mappings: ALL PASSED\n")

def test_transaction_mappings():
    print("Running test_transaction_mappings...")
    import datetime
    
    # 1. Test parse_and_combine_datetime
    # date and time object inputs
    d_obj = datetime.date(2023, 12, 28)
    t_obj = datetime.time(1, 13, 34)
    dt1 = parse_and_combine_datetime(d_obj, t_obj)
    assert dt1 == datetime.datetime(2023, 12, 28, 1, 13, 34), f"Expected 2023-12-28 01:13:34, got {dt1}"
    
    # date and None inputs
    dt2 = parse_and_combine_datetime(d_obj, None)
    assert dt2 == datetime.datetime(2023, 12, 28, 0, 0, 0), f"Expected 2023-12-28 00:00:00, got {dt2}"
    
    # string inputs
    dt3 = parse_and_combine_datetime("2026-06-18", "09:43:13")
    assert dt3 == datetime.datetime(2026, 6, 18, 9, 43, 13), f"Expected 2026-06-18 09:43:13, got {dt3}"
    
    # string with HH:MM format
    dt4 = parse_and_combine_datetime("2026-06-18", "09:43")
    assert dt4 == datetime.datetime(2026, 6, 18, 9, 43, 0), f"Expected 2026-06-18 09:43:00, got {dt4}"
    
    # None inputs
    now_before = datetime.datetime.now()
    dt_none = parse_and_combine_datetime(None, None)
    now_after = datetime.datetime.now()
    assert now_before - datetime.timedelta(seconds=2) <= dt_none <= now_after + datetime.timedelta(seconds=2), "Expected fallback to current time"
    
    # datetime and datetime inputs
    dt5 = parse_and_combine_datetime(datetime.datetime(2023, 12, 28, 12, 0, 0), datetime.datetime(2023, 12, 28, 13, 30, 0))
    assert dt5 == datetime.datetime(2023, 12, 28, 13, 30, 0), f"Expected 2023-12-28 13:30:00, got {dt5}"
    
    # timedelta input
    dt6 = parse_and_combine_datetime(d_obj, datetime.timedelta(hours=14, minutes=30, seconds=15))
    assert dt6 == datetime.datetime(2023, 12, 28, 14, 30, 15), f"Expected 2023-12-28 14:30:15, got {dt6}"

    # 2. Test payment method & amounts helper logic
    # Case A: Card via visa present
    visa = "BCA"
    jenis = "card"
    nomor_visa = "1234567890123456"
    jumlah = 100000.0
    
    is_card = bool(visa and str(visa).strip()) or bool(jenis and 'card' in str(jenis).lower())
    assert is_card is True
    metode_pembayaran = 'card' if is_card else 'cash'
    assert metode_pembayaran == 'card'
    total = round_price(jumlah)
    assert total == 100000
    cash_amount = total if not is_card else 0
    card_amount = total if is_card else 0
    assert cash_amount == 0
    assert card_amount == 100000
    jenis_kartu = str(visa).strip() if (is_card and visa) else None
    assert jenis_kartu == "BCA"
    nomor_kartu_akhir = str(nomor_visa).strip()[-4:] if (is_card and nomor_visa) else None
    assert nomor_kartu_akhir == "3456"

    # Case B: Cash
    visa_b = None
    jenis_b = "CASH"
    nomor_visa_b = None
    jumlah_b = 50000.75
    
    is_card_b = bool(visa_b and str(visa_b).strip()) or bool(jenis_b and 'card' in str(jenis_b).lower())
    assert is_card_b is False
    metode_pembayaran_b = 'card' if is_card_b else 'cash'
    assert metode_pembayaran_b == 'cash'
    total_b = round_price(jumlah_b)
    assert total_b == 50001
    cash_amount_b = total_b if not is_card_b else 0
    card_amount_b = total_b if is_card_b else 0
    assert cash_amount_b == 50001
    assert card_amount_b == 0
    jenis_kartu_b = str(visa_b).strip() if (is_card_b and visa_b) else None
    assert jenis_kartu_b is None
    nomor_kartu_akhir_b = str(nomor_visa_b).strip()[-4:] if (is_card_b and nomor_visa_b) else None
    assert nomor_kartu_akhir_b is None

    print("test_transaction_mappings: ALL PASSED\n")

def test_load_config():
    """
    Unit test for the load_env implementation.
    """
    print("Running test_load_config...")
    temp_env_path = os.path.join(os.path.dirname(__file__), ".env.test_temp")
    
    # Test valid parsing
    test_content = """
    # This is a comment
    DB_HOST=127.0.0.1
    DB_PORT="5432"
    DB_DATABASE='test_db'
    EMPTY_VAR=
    """
    with open(temp_env_path, 'w', encoding='utf-8') as f:
        f.write(test_content)
        
    try:
        cfg = load_env(temp_env_path)
        assert cfg.get("DB_HOST") == "127.0.0.1", f"Expected 127.0.0.1, got {cfg.get('DB_HOST')}"
        assert cfg.get("DB_PORT") == "5432", f"Expected 5432, got {cfg.get('DB_PORT')}"
        assert cfg.get("DB_DATABASE") == "test_db", f"Expected test_db, got {cfg.get('DB_DATABASE')}"
        assert cfg.get("EMPTY_VAR") == "", f"Expected empty string, got {cfg.get('EMPTY_VAR')}"
        print("test_load_config basic parsing: PASSED")
    finally:
        if os.path.exists(temp_env_path):
            os.remove(temp_env_path)
            
    # Test file not found error
    try:
        load_env("non_existent_file_path_12345.env")
        assert False, "Expected FileNotFoundError for non-existent file"
    except FileNotFoundError:
        print("test_load_config non-existent file handling: PASSED")
        
    print("test_load_config: ALL PASSED\n")

def test_connections(cfg):
    """
    Validates database connections for both pos_db and pos-bengkel-data.
    """
    print("Running test_connections...")
    
    host = cfg.get("DB_HOST", "127.0.0.1")
    port = int(cfg.get("DB_PORT", 5432))
    user = cfg.get("DB_USERNAME", "postgres")
    password = cfg.get("DB_PASSWORD", "")
    
    # 1. Connect to pos_db
    pos_db_name = cfg.get("DB_DATABASE", "pos_db")
    print(f"Connecting to app database '{pos_db_name}' at {host}:{port} as {user}...")
    try:
        conn1 = pg8000.dbapi.connect(
            host=host,
            port=port,
            user=user,
            password=password,
            database=pos_db_name
        )
        # Run a simple query to verify connection
        cursor1 = conn1.cursor()
        cursor1.execute("SELECT version();")
        ver = cursor1.fetchone()[0]
        print(f"Successfully connected to '{pos_db_name}'! DB Version: {ver}")
        conn1.close()
    except Exception as e:
        print(f"FAILED to connect to '{pos_db_name}': {e}")
        raise e
        
    # 2. Connect to pos-bengkel-data
    bengkel_db_name = "pos-bengkel-data"
    print(f"Connecting to legacy database '{bengkel_db_name}' at {host}:{port} as {user}...")
    try:
        conn2 = pg8000.dbapi.connect(
            host=host,
            port=port,
            user=user,
            password=password,
            database=bengkel_db_name
        )
        cursor2 = conn2.cursor()
        cursor2.execute("SELECT version();")
        ver = cursor2.fetchone()[0]
        print(f"Successfully connected to '{bengkel_db_name}'! DB Version: {ver}")
        conn2.close()
    except Exception as e:
        print(f"FAILED to connect to '{bengkel_db_name}': {e}")
        raise e
        
    print("test_connections: ALL PASSED\n")

def run_full_migration(cfg):
    """
    Full migration orchestration:
    1. Truncate target tables (FK-safe order, restart identity)
    2. Migrate master data (categories, suppliers, products)
    3. Migrate transactions (sales, sale_items)
    4. Print row count summary
    """
    host = cfg.get("DB_HOST", "127.0.0.1")
    port = int(cfg.get("DB_PORT", 5432))
    user = cfg.get("DB_USERNAME", "postgres")
    password = cfg.get("DB_PASSWORD", "")
    pos_db_name = cfg.get("DB_DATABASE", "pos_db")

    print(f"\nConnecting to '{pos_db_name}' and 'pos-bengkel-data'...")
    conn_new = pg8000.dbapi.connect(host=host, port=port, user=user, password=password, database=pos_db_name)
    conn_old = pg8000.dbapi.connect(host=host, port=port, user=user, password=password, database="pos-bengkel-data")
    conn_new.autocommit = False
    conn_old.autocommit = False

    cursor_new = conn_new.cursor()
    cursor_old = conn_old.cursor()

    try:
        # ── Step 1: Truncate target tables in FK-safe order ──────────────────
        print("\n[Step 1] Truncating target tables (FK-safe order, restart identity)...")
        truncate_sql = (
            "TRUNCATE TABLE sale_items, sales, products, categories, suppliers "
            "RESTART IDENTITY CASCADE;"
        )
        cursor_new.execute(truncate_sql)
        conn_new.commit()
        print("  [OK] Tables truncated and sequences reset.")

        # -- Step 2: Migrate master data --
        print("\n[Step 2] Migrating master data (categories, suppliers, products)...")
        cat_map, sup_map, prod_map = migrate_master_data(cursor_old, cursor_new)
        conn_new.commit()
        print(f"  [OK] Categories migrated : {len(cat_map)}")
        print(f"  [OK] Suppliers migrated  : {len(sup_map)}")
        print(f"  [OK] Products migrated   : {len(prod_map)}")

        # -- Step 3: Migrate transactions --
        print("\n[Step 3] Migrating transactions (sales + sale_items)...")
        sales_map = migrate_transactions(cursor_old, cursor_new, prod_map)
        conn_new.commit()
        print(f"  [OK] Sales migrated      : {len(sales_map)}")

        # -- Step 4: Verify final row counts --
        print("\n[Step 4] Verifying final row counts in target DB...")
        for table in ("categories", "suppliers", "products", "sales", "sale_items"):
            cursor_new.execute(f"SELECT COUNT(*) FROM {table};")
            count = cursor_new.fetchone()[0]
            print(f"  {table:<15} -> {count:>6} rows")

        print("\n[DONE] Migration completed successfully!")

    except Exception as e:
        conn_new.rollback()
        print(f"\n[FAILED] Migration FAILED: {e}")
        raise
    finally:
        cursor_new.close()
        cursor_old.close()
        conn_new.close()
        conn_old.close()


if __name__ == '__main__':
    if len(sys.argv) > 1 and sys.argv[1] == '--test':
        print("=== ENVIRONMENT VALIDATION AND TESTING ===")
        # Run barcode unit test
        test_generate_barcode()

        # Run config unit test
        test_load_config()

        # Run master mappings unit test
        test_master_mappings()

        # Run transaction mappings unit test
        test_transaction_mappings()

        # Load actual environment
        base_dir = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
        env_path = os.path.join(base_dir, '.env')
        print(f"Loading actual environment from: {env_path}")
        cfg = load_env(env_path)

        # Test connection using loaded config
        test_connections(cfg)

        print("\nAll tests executed and PASSED successfully!")
        sys.exit(0)

    elif len(sys.argv) > 1 and sys.argv[1] == '--run':
        print("=== FULL MIGRATION RUN ===")
        base_dir = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
        env_path = os.path.join(base_dir, '.env')
        print(f"Loading environment from: {env_path}")
        cfg = load_env(env_path)
        run_full_migration(cfg)
        sys.exit(0)

    else:
        print("Usage:")
        print("  python run_migration.py --test   # Run unit tests & connection checks")
        print("  python run_migration.py --run    # Execute full migration")
        sys.exit(1)
