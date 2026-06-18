import os
import sys
import re
import subprocess

def install_driver():
    try:
        import pg8000
        print("pg8000 driver is already installed.")
    except ImportError:
        print("pg8000 driver not found. Installing...")
        subprocess.run([sys.executable, "-m", "pip", "install", "pg8000"], check=True)
        print("pg8000 driver installed successfully.")

def load_env(env_path):
    config = {}
    if not os.path.exists(env_path):
        raise FileNotFoundError(f".env file not found at {env_path}")
    with open(env_path, 'r') as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith('#'):
                continue
            if '=' in line:
                key, val = line.split('=', 1)
                config[key.strip()] = val.strip().strip('"').strip("'")
    return config

def test_load_env():
    env_content = "DB_HOST=127.0.0.1\nDB_PORT=5432\nDB_USERNAME=postgres\nDB_PASSWORD=secret123\n"
    temp_env = os.path.join(os.path.dirname(__file__), ".env.test")
    with open(temp_env, "w") as f:
        f.write(env_content)
    try:
        cfg = load_env(temp_env)
        assert cfg["DB_HOST"] == "127.0.0.1"
        assert cfg["DB_PORT"] == "5432"
        assert cfg["DB_USERNAME"] == "postgres"
        assert cfg["DB_PASSWORD"] == "secret123"
        print("test_load_env PASSED")
    finally:
        if os.path.exists(temp_env):
            os.remove(temp_env)

def transpile_quotes(sql_line):
    state = 0
    output = []
    i = 0
    n = len(sql_line)
    
    while i < n:
        char = sql_line[i]
        
        if state == 0:
            if char == '`':
                output.append('"')
            elif char == '"':
                state = 1
                output.append("'")
            elif char == "'":
                state = 2
                output.append("'")
            else:
                output.append(char)
        elif state == 1:
            if char == '\\':
                if i + 1 < n:
                    next_char = sql_line[i+1]
                    if next_char == '"':
                        output.append('"')
                        i += 1
                    elif next_char == '\\':
                        output.append('\\')
                        i += 1
                    else:
                        output.append('\\')
                else:
                    output.append('\\')
            elif char == '"':
                state = 0
                output.append("'")
            elif char == "'":
                output.append("''")  # Escape single quote inside converted string
            else:
                output.append(char)
        elif state == 2:
            if char == '\\':
                if i + 1 < n:
                    next_char = sql_line[i+1]
                    if next_char == "'":
                        output.append("''")
                        i += 1
                    elif next_char == '\\':
                        output.append('\\')
                        i += 1
                    else:
                        output.append('\\')
                else:
                    output.append('\\')
            elif char == "'":
                state = 0
                output.append("'")
            else:
                output.append(char)
        i += 1
    return "".join(output)

def test_transpile_quotes():
    # Test identifier backtick replacement
    sql1 = "CREATE TABLE `absensi` (`tanggal` date);"
    out1 = transpile_quotes(sql1)
    assert out1 == 'CREATE TABLE "absensi" ("tanggal" date);'
    
    # Test double-quote string value replacement to single-quote string value
    sql2 = 'INSERT INTO area VALUES ("0");'
    out2 = transpile_quotes(sql2)
    assert out2 == "INSERT INTO area VALUES ('0');"
    
    # Test single quote escaping inside double quoted values
    sql3 = 'INSERT INTO barang VALUES ("Cimory\'s Milk");'
    out3 = transpile_quotes(sql3)
    assert out3 == "INSERT INTO barang VALUES ('Cimory''s Milk');"
    
    # Test escaped double quotes
    sql4 = 'INSERT INTO barang VALUES ("A \\"B\\" C");'
    out4 = transpile_quotes(sql4)
    assert out4 == "INSERT INTO barang VALUES ('A \"B\" C');"
    
    print("test_transpile_quotes PASSED")

def transpile_sql_syntax(sql_line):
    # Skip MySQL specific DB commands
    if re.match(r'^\s*(use|create database)\s+', sql_line, re.IGNORECASE):
        return ""
        
    # Translate data types inside table definitions
    # Match datetime -> timestamp
    sql_line = re.sub(r'\bdatetime\b', 'timestamp', sql_line, flags=re.IGNORECASE)
    # Match double -> double precision
    sql_line = re.sub(r'\bdouble\b', 'double precision', sql_line, flags=re.IGNORECASE)
    # Match mediumtext/longtext -> text
    sql_line = re.sub(r'\b(mediumtext|longtext)\b', 'text', sql_line, flags=re.IGNORECASE)
    # Match tinyint -> smallint
    sql_line = re.sub(r'\btinyint\b', 'smallint', sql_line, flags=re.IGNORECASE)
    # Match mediumint -> integer
    sql_line = re.sub(r'\bmediumint\b', 'integer', sql_line, flags=re.IGNORECASE)
    # Match int -> integer
    sql_line = re.sub(r'\bint\b', 'integer', sql_line, flags=re.IGNORECASE)
    
    # Strip unsigned keyword
    sql_line = re.sub(r'\bunsigned\b', '', sql_line, flags=re.IGNORECASE)
    
    # Strip invalid zero dates/timestamps '0000-00-00' / '0000-00-00 00:00:00' -> NULL
    sql_line = re.sub(r"'\b0000-00-00 00:00:00\b'", 'NULL', sql_line, flags=re.IGNORECASE)
    sql_line = re.sub(r'"\b0000-00-00 00:00:00\b"', 'NULL', sql_line, flags=re.IGNORECASE)
    sql_line = re.sub(r"'\b0000-00-00\b'", 'NULL', sql_line, flags=re.IGNORECASE)
    sql_line = re.sub(r'"\b0000-00-00\b"', 'NULL', sql_line, flags=re.IGNORECASE)
    
    # Strip integer width specifiers like integer(11), smallint(3), bigint(20)
    sql_line = re.sub(r'\b(integer|smallint|bigint)\s*\(\s*\d+\s*\)', r'\1', sql_line, flags=re.IGNORECASE)
    
    # Strip Default '' or Default "" for numeric columns
    sql_line = re.sub(r'\b(integer|smallint|bigint|decimal|numeric|real|double precision)\b([^,]*?)\bDefault\s*\'\'', r'\1\2Default NULL', sql_line, flags=re.IGNORECASE)
    sql_line = re.sub(r'\b(integer|smallint|bigint|decimal|numeric|real|double precision)\b([^,]*?)\bDefault\s*\"\"', r'\1\2Default NULL', sql_line, flags=re.IGNORECASE)
    
    # Strip decimal precision/scale modifiers to prevent overflow errors in Postgres
    sql_line = re.sub(r'\bdecimal\s*\(\s*\d+\s*,\s*\d+\s*\)', 'decimal', sql_line, flags=re.IGNORECASE)
    
    # Convert varchar(N) and char(N) to varchar (unbounded) to prevent "value too long" errors in Postgres
    sql_line = re.sub(r'\b(varchar|char)\s*\(\s*\d+\s*\)', 'varchar', sql_line, flags=re.IGNORECASE)
    
    # Strip MySQL specific engine configurations at line end
    sql_line = re.sub(r'\bENGINE\s*=\s*\w+.*$', ';', sql_line, flags=re.IGNORECASE)
    
    # Convert ADD INDEX to CREATE INDEX
    # e.g., ALTER TABLE barang ADD INDEX "kode_barcode" ("kode_barcode"); -> CREATE INDEX IF NOT EXISTS "idx_barang_kode_barcode" ON "barang" ("kode_barcode");
    # ALTER TABLE <tablename> ADD INDEX <indexname> (<columns>);
    add_idx_match = re.search(r'ALTER\s+TABLE\s+([^\s]+)\s+ADD\s+INDEX\s+([^\s]+)\s*\(([^)]+)\)', sql_line, re.IGNORECASE)
    if add_idx_match:
        table, idx_name, cols = add_idx_match.groups()
        # Clean quotes and backticks
        table_clean = table.replace('"', '').replace('`', '').replace("'", "")
        idx_name_clean = idx_name.replace('"', '').replace('`', '').replace("'", "")
        pg_idx_name = f"idx_{table_clean}_{idx_name_clean}"
        sql_line = f'CREATE INDEX IF NOT EXISTS "{pg_idx_name}" ON {table} ({cols});'
        
    # Convert CREATE INDEX to CREATE INDEX IF NOT EXISTS
    sql_line = re.sub(r'\bCREATE\s+(UNIQUE\s+)?INDEX\s+([^\s]+)\s+ON\b', r'CREATE \1INDEX IF NOT EXISTS \2 ON', sql_line, flags=re.IGNORECASE)
        
    # Ignore/Comment out MySQL FULLTEXT indices
    if re.search(r'ADD\s+FULLTEXT', sql_line, re.IGNORECASE):
        sql_line = f"-- IGNORED: {sql_line.strip()}"
        
    return sql_line

def test_transpile_sql_syntax():
    # Test USE skip
    assert transpile_sql_syntax("use toko_1_3;") == ""
    
    # Test type replacements
    t1 = 'CREATE TABLE "a" ("b" datetime, "c" double, "d" longtext);'
    assert transpile_sql_syntax(t1) == 'CREATE TABLE "a" ("b" timestamp, "c" double precision, "d" text);'
    
    # Test integer width specifier stripping and unsigned keyword stripping
    t_int = 'CREATE TABLE "a" ("b" int(11) unsigned, "c" tinyint(4), "d" bigint(20) unsigned, "e" mediumint(8));'
    assert transpile_sql_syntax(t_int) == 'CREATE TABLE "a" ("b" integer , "c" smallint, "d" bigint , "e" integer);'
    
    # Test Default '' numeric stripping
    t_default = 'CREATE TABLE "a" ("b" integer NOT NULL Default \'\', "c" varchar(10) Default \'\', "d" decimal Default \'\');'
    assert transpile_sql_syntax(t_default) == 'CREATE TABLE "a" ("b" integer NOT NULL Default NULL, "c" varchar Default \'\', "d" decimal Default NULL);'
    
    # Test zero date replacement
    t_zero_date = "CREATE TABLE \"a\" (\"b\" date Default '0000-00-00', \"c\" timestamp Default '0000-00-00 00:00:00');"
    assert transpile_sql_syntax(t_zero_date) == 'CREATE TABLE "a" ("b" date Default NULL, "c" timestamp Default NULL);'
    
    # Test varchar/char width stripping
    t_varchar = 'CREATE TABLE "a" ("b" varchar(15) Default NULL, "c" char(1) Default \'0\');'
    assert transpile_sql_syntax(t_varchar) == 'CREATE TABLE "a" ("b" varchar Default NULL, "c" varchar Default \'0\');'
    
    # Test ALTER TABLE ADD INDEX
    t2 = 'ALTER TABLE "barang" ADD INDEX "kode_barcode" ("kode_barcode");'
    assert transpile_sql_syntax(t2) == 'CREATE INDEX IF NOT EXISTS "idx_barang_kode_barcode" ON "barang" ("kode_barcode");'
    
    # Test CREATE INDEX IF NOT EXISTS conversion
    t_create_idx = 'CREATE INDEX "idx_a" ON "b" ("c"); CREATE UNIQUE INDEX idx_d ON e (f);'
    assert transpile_sql_syntax(t_create_idx) == 'CREATE INDEX IF NOT EXISTS "idx_a" ON "b" ("c"); CREATE UNIQUE INDEX IF NOT EXISTS idx_d ON e (f);'
    
    print("test_transpile_sql_syntax PASSED")

def transpile_file(input_path, output_path):
    print(f"Reading from {input_path}...")
    print(f"Writing output to {output_path}...")
    
    count = 0
    with open(input_path, 'r', encoding='utf-8', errors='replace') as infile:
        with open(output_path, 'w', encoding='utf-8') as outfile:
            for line in infile:
                # Transpile quotes
                line_trans = transpile_quotes(line)
                # Transpile syntax
                line_trans = transpile_sql_syntax(line_trans)
                if line_trans.strip():
                    outfile.write(line_trans.strip() + "\n")
                count += 1
                if count % 1000 == 0:
                    print(f"Processed {count} lines...", end='\r')
    print(f"\nTranspilation complete. Total lines processed: {count}")

def test_transpile_file():
    test_in = os.path.join(os.path.dirname(__file__), "in_temp.sql")
    test_out = os.path.join(os.path.dirname(__file__), "out_temp.sql")
    
    sql_content = (
        "use toko_1_3;\n"
        "CREATE TABLE `absensi` (`masuk` datetime, `keterangan` varchar(50));\n"
        "INSERT INTO `absensi` VALUES (\"2026-06-18\", \"A's reason\");\n"
    )
    with open(test_in, "w", encoding="utf-8") as f:
        f.write(sql_content)
        
    try:
        transpile_file(test_in, test_out)
        with open(test_out, "r", encoding="utf-8") as f:
            result = f.read()
        expected = (
            'CREATE TABLE "absensi" ("masuk" timestamp, "keterangan" varchar);\n'
            'INSERT INTO "absensi" VALUES (\'2026-06-18\', \'A\'\'s reason\');\n'
        )
        assert result == expected
        print("test_transpile_file PASSED")
    finally:
        if os.path.exists(test_in): os.remove(test_in)
        if os.path.exists(test_out): os.remove(test_out)

def run_import(config, db_name, sql_file_path, table_schemas):
    install_driver()
    import pg8000
    
    # 1. Connect to default postgres database to drop/create the new DB
    print(f"Connecting to default postgres database to create '{db_name}'...")
    conn = pg8000.dbapi.connect(
        host=config.get('DB_HOST', '127.0.0.1'),
        port=int(config.get('DB_PORT', 5432)),
        user=config.get('DB_USERNAME', 'postgres'),
        password=config.get('DB_PASSWORD', '')
    )
    conn.autocommit = True
    cursor = conn.cursor()
    
    # Drop database
    cursor.execute(f'DROP DATABASE IF EXISTS "{db_name}" WITH (FORCE)')
    cursor.execute(f'CREATE DATABASE "{db_name}"')
    conn.close()
    print(f"Database '{db_name}' created successfully.")
    
    # 2. Connect to the newly created database
    print(f"Connecting to database '{db_name}'...")
    conn = pg8000.dbapi.connect(
        host=config.get('DB_HOST', '127.0.0.1'),
        port=int(config.get('DB_PORT', 5432)),
        user=config.get('DB_USERNAME', 'postgres'),
        password=config.get('DB_PASSWORD', ''),
        database=db_name
    )
    conn.autocommit = True
    cursor = conn.cursor()
    
    # 3. Read and execute file statement-by-statement with error handling
    line_num = 0
    statement_buffer = []
    state = 0  # 0 = outside quotes, 1 = inside double, 2 = inside single
    
    with open(sql_file_path, 'r', encoding='utf-8', errors='replace') as f:
        for line in f:
            line_num += 1
            line_stripped = line.strip()
            if not line_stripped or line_stripped.startswith('--') or line_stripped.startswith('/*'):
                continue
                
            statement_buffer.append(line)
            
            # Scan for semicolon
            i = 0
            n = len(line)
            while i < n:
                char = line[i]
                if state == 0:
                    if char == '"':
                        state = 1
                    elif char == "'":
                        state = 2
                    elif char == ';':
                        # End of statement!
                        full_statement = "".join(statement_buffer).strip()
                        statement_buffer = []
                        
                        # Apply fix for empty numeric strings
                        full_statement = fix_numeric_empty_strings(full_statement, table_schemas)
                        
                        # Execute statement
                        success = False
                        while not success:
                            try:
                                cursor.execute(full_statement)
                                success = True
                            except Exception as e:
                                print(f"\n[ERROR] Failed to execute SQL around line {line_num}:")
                                print(f"Statement: {full_statement[:300]}...")
                                print(f"Details: {str(e)}")
                                
                                choice = input("\nOptions: [S]kip and continue, [R]etry after manual fix, [A]bort? ").strip().upper()
                                if choice == 'S':
                                    print(f"Skipped statement.")
                                    success = True
                                elif choice == 'R':
                                    print("Retrying statement...")
                                else:
                                    print("Aborting migration.")
                                    conn.close()
                                    sys.exit(1)
                elif state == 1:
                    if char == '\\' and i + 1 < n and line[i+1] == '"':
                        i += 1
                    elif char == '"':
                        state = 0
                elif state == 2:
                    if char == '\\' and i + 1 < n and line[i+1] == "'":
                        i += 1
                    elif char == "'":
                        state = 0
                i += 1
            if line_num % 100 == 0:
                print(f"Read {line_num} lines...", end='\r')
                
    conn.close()
    print("\nDatabase import completed successfully!")

def extract_table_schemas(sql_file_path):
    table_schemas = {}
    statement_buffer = []
    state = 0
    
    with open(sql_file_path, 'r', encoding='utf-8') as f:
        for line in f:
            line_stripped = line.strip()
            if not line_stripped or line_stripped.startswith('--') or line_stripped.startswith('/*'):
                continue
            statement_buffer.append(line)
            
            # Scan for semicolon
            i = 0
            n = len(line)
            while i < n:
                char = line[i]
                if state == 0:
                    if char == '"':
                        state = 1
                    elif char == "'":
                        state = 2
                    elif char == ';':
                        # End of statement
                        stmt = "".join(statement_buffer).strip()
                        statement_buffer = []
                        
                        # Check if CREATE TABLE
                        match = re.match(r'^\s*CREATE\s+TABLE\s+([^\s(]+)\s*\((.*)\)\s*;?$', stmt, re.IGNORECASE | re.DOTALL)
                        if match:
                            table_name = match.group(1).replace('"', '').replace('`', '').strip()
                            cols_def = match.group(2).strip()
                            
                            # Split cols_def by comma outside quotes and parentheses
                            cols = []
                            curr_col = []
                            state_col = 0
                            paren_depth = 0
                            
                            j = 0
                            m = len(cols_def)
                            while j < m:
                                c = cols_def[j]
                                if state_col == 0:
                                    if c == '"':
                                        state_col = 1
                                        curr_col.append(c)
                                    elif c == "'":
                                        state_col = 2
                                        curr_col.append(c)
                                    elif c == '(':
                                        paren_depth += 1
                                        curr_col.append(c)
                                    elif c == ')':
                                        paren_depth -= 1
                                        curr_col.append(c)
                                    elif c == ',' and paren_depth == 0:
                                        cols.append("".join(curr_col).strip())
                                        curr_col = []
                                    else:
                                        curr_col.append(c)
                                elif state_col == 1:
                                    if c == '\\' and j + 1 < m and cols_def[j+1] == '"':
                                        curr_col.append(cols_def[j:j+2])
                                        j += 1
                                    elif c == '"':
                                        state_col = 0
                                        curr_col.append(c)
                                    else:
                                        curr_col.append(c)
                                elif state_col == 2:
                                    if c == '\\' and j + 1 < m and cols_def[j+1] == "'":
                                        curr_col.append(cols_def[j:j+2])
                                        j += 1
                                    elif c == "'":
                                        state_col = 0
                                        curr_col.append(c)
                                    else:
                                        curr_col.append(c)
                                j += 1
                            cols.append("".join(curr_col).strip())
                            
                            # Parse each column and find numeric indices
                            numeric_indices = []
                            for idx, col in enumerate(cols):
                                # Ignore table level constraints like PRIMARY KEY (...) or UNIQUE (...)
                                if col.upper().startswith(('PRIMARY KEY', 'KEY', 'UNIQUE', 'CONSTRAINT', 'INDEX', 'FOREIGN KEY')):
                                    continue
                                    
                                parts = col.split()
                                if len(parts) >= 2:
                                    # Datatype is second word
                                    dtype = parts[1].lower()
                                    # Clean up datatype (e.g. decimal(15,2) -> decimal)
                                    dtype_clean = re.sub(r'\(.*$', '', dtype)
                                    nullable_empty_types = {
                                        'decimal', 'numeric', 'double', 'float', 'real',
                                        'int', 'integer', 'smallint', 'bigint', 'mediumint', 'tinyint',
                                        'date', 'time', 'timestamp', 'timestamptz', 'interval'
                                    }
                                    if dtype_clean in nullable_empty_types:
                                        numeric_indices.append(idx)
                                        
                            table_schemas[table_name] = numeric_indices
                elif state == 1:
                    if char == '\\' and i + 1 < n and line[i+1] == '"':
                        i += 1
                    elif char == '"':
                        state = 0
                elif state == 2:
                    if char == '\\' and i + 1 < n and line[i+1] == "'":
                        i += 1
                    elif char == "'":
                        state = 0
                i += 1
    return table_schemas

def fix_numeric_empty_strings(sql_statement, table_schemas):
    # Check if this is an INSERT statement
    match = re.match(r'^\s*INSERT\s+INTO\s+([^\s(]+)\s*(?:\([^)]+\))?\s*VALUES\s*(.*)$', sql_statement, re.IGNORECASE | re.DOTALL)
    if not match:
        return sql_statement
        
    table_name = match.group(1).replace('"', '').replace('`', '').strip()
    values_part = match.group(2).strip()
    
    if table_name not in table_schemas:
        return sql_statement
        
    numeric_indices = table_schemas[table_name]
    if not numeric_indices:
        return sql_statement
        
    # We parse the values_part which contains tuples like (val1, val2, ...), (val1, val2, ...)
    # Let's tokenize values_part into rows, and each row into values
    if values_part.endswith(';'):
        values_part = values_part[:-1].strip()
        
    rows = []
    current_row = []
    state = 0  # 0=outside, 1=double quote, 2=single quote
    paren_depth = 0
    i = 0
    n = len(values_part)
    
    while i < n:
        char = values_part[i]
        if state == 0:
            if char == '"':
                state = 1
                current_row.append(char)
            elif char == "'":
                state = 2
                current_row.append(char)
            elif char == '(':
                paren_depth += 1
                if paren_depth > 1:
                    current_row.append(char)
            elif char == ')':
                paren_depth -= 1
                if paren_depth == 0:
                    rows.append("".join(current_row))
                    current_row = []
                else:
                    current_row.append(char)
            elif char == ',' and paren_depth == 0:
                pass
            else:
                if paren_depth > 0:
                    current_row.append(char)
        elif state == 1:
            if char == '\\' and i + 1 < n and values_part[i+1] == '"':
                current_row.append(values_part[i:i+2])
                i += 1
            elif char == '"':
                state = 0
                current_row.append(char)
            else:
                current_row.append(char)
        elif state == 2:
            if char == '\\' and i + 1 < n and values_part[i+1] == "'":
                current_row.append(values_part[i:i+2])
                i += 1
            elif char == "'":
                state = 0
                current_row.append(char)
            else:
                current_row.append(char)
        i += 1
        
    new_rows = []
    for row_str in rows:
        vals = []
        curr_val = []
        state = 0
        i = 0
        n = len(row_str)
        while i < n:
            char = row_str[i]
            if state == 0:
                if char == '"':
                    state = 1
                    curr_val.append(char)
                elif char == "'":
                    state = 2
                    curr_val.append(char)
                elif char == ',':
                    vals.append("".join(curr_val).strip())
                    curr_val = []
                else:
                    curr_val.append(char)
            elif state == 1:
                if char == '\\' and i + 1 < n and row_str[i+1] == '"':
                    curr_val.append(row_str[i:i+2])
                    i += 1
                elif char == '"':
                    state = 0
                    curr_val.append(char)
                else:
                    curr_val.append(char)
            elif state == 2:
                if char == '\\' and i + 1 < n and row_str[i+1] == "'":
                    curr_val.append(row_str[i:i+2])
                    i += 1
                elif char == "'":
                    state = 0
                    curr_val.append(char)
                else:
                    curr_val.append(char)
            i += 1
        vals.append("".join(curr_val).strip())
        
        for idx in numeric_indices:
            if idx < len(vals):
                val = vals[idx]
                if val == "''" or val == '""' or val == "":
                    vals[idx] = "NULL"
                    
        new_rows.append("(" + ", ".join(vals) + ")")
        
    return f"INSERT INTO \"{table_name}\" VALUES {', '.join(new_rows)};"

def test_numeric_fixes():
    # Test extract_table_schemas
    test_sql = (
        'CREATE TABLE "barang" (\n'
        '  "kode" varchar(25) NOT NULL,\n'
        '  "nama" varchar(100),\n'
        '  "toko" decimal(15,2) Default \'0.00\',\n'
        '  "gudang" integer Default 0\n'
        ');\n'
    )
    temp_sql = os.path.join(os.path.dirname(__file__), "temp_test_schemas.sql")
    with open(temp_sql, "w") as f:
        f.write(test_sql)
        
    try:
        schemas = extract_table_schemas(temp_sql)
        assert "barang" in schemas
        assert schemas["barang"] == [2, 3]
        
        # Test fix_numeric_empty_strings
        insert_sql = "INSERT INTO barang VALUES ('CIMORY', 'Cimory Milk', '', '');"
        fixed = fix_numeric_empty_strings(insert_sql, schemas)
        assert fixed == "INSERT INTO \"barang\" VALUES ('CIMORY', 'Cimory Milk', NULL, NULL);"
        
        print("test_numeric_fixes PASSED")
    finally:
        if os.path.exists(temp_sql):
            os.remove(temp_sql)

if __name__ == "__main__":
    if len(sys.argv) > 1 and sys.argv[1] == "--test":
        print("Running tests...")
        install_driver()
        test_load_env()
        test_transpile_quotes()
        test_transpile_sql_syntax()
        test_transpile_file()
        test_numeric_fixes()
        print("All tests PASSED successfully!")
        sys.exit(0)
        
    input_file = "G:/work/Random/backuptest.sql"
    output_file = "G:/work/Random/translated_postgres.sql"
    
    # 1. Transpile dump to postgres syntax
    if not os.path.exists(input_file):
        print(f"Source dump file not found at {input_file}")
        sys.exit(1)
        
    print("=== Step 1: Transpiling SQL Dump ===")
    transpile_file(input_file, output_file)
    
    # 2. Get database details
    print("\n=== Step 2: Preparing PostgreSQL Import ===")
    env_file = os.path.join(os.path.dirname(__file__), "..", ".env")
    db_config = load_env(env_file)
    
    db_name = input("Enter name for the new PostgreSQL database [default: pos-bengkel-data]: ").strip()
    if not db_name:
        db_name = "pos-bengkel-data"
        
    confirm = input(f"This will DESTROY database '{db_name}' if it exists and import data. Continue? (y/n): ").strip().lower()
    if confirm != 'y':
        print("Aborted.")
        sys.exit(0)
        
    # 2.5 Extract table schemas for numeric column fixing
    print("Extracting table schemas...")
    table_schemas = extract_table_schemas(output_file)
    
    # 3. Run import
    run_import(db_config, db_name, output_file, table_schemas)

