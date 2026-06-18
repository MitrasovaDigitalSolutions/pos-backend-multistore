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
    # Match int -> integer
    sql_line = re.sub(r'\bint\b', 'integer', sql_line, flags=re.IGNORECASE)
    
    # Strip MySQL specific engine configurations at line end
    sql_line = re.sub(r'\bENGINE\s*=\s*\w+.*$', ';', sql_line, flags=re.IGNORECASE)
    
    # Convert ADD INDEX to CREATE INDEX
    # e.g., ALTER TABLE barang ADD INDEX "kode_barcode" ("kode_barcode"); -> CREATE INDEX "kode_barcode" ON "barang" ("kode_barcode");
    # ALTER TABLE <tablename> ADD INDEX <indexname> (<columns>);
    add_idx_match = re.search(r'ALTER\s+TABLE\s+([^\s]+)\s+ADD\s+INDEX\s+([^\s]+)\s*\(([^)]+)\)', sql_line, re.IGNORECASE)
    if add_idx_match:
        table, idx_name, cols = add_idx_match.groups()
        # Clean quotes and backticks around index name
        idx_name = idx_name.replace('"', '').replace('`', '').replace("'", "")
        sql_line = f'CREATE INDEX "{idx_name}" ON {table} ({cols});'
        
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
    
    # Test ALTER TABLE ADD INDEX
    t2 = 'ALTER TABLE "barang" ADD INDEX "kode_barcode" ("kode_barcode");'
    assert transpile_sql_syntax(t2) == 'CREATE INDEX "kode_barcode" ON "barang" ("kode_barcode");'
    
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
            'CREATE TABLE "absensi" ("masuk" timestamp, "keterangan" varchar(50));\n'
            'INSERT INTO "absensi" VALUES (\'2026-06-18\', \'A\'\'s reason\');\n'
        )
        assert result == expected
        print("test_transpile_file PASSED")
    finally:
        if os.path.exists(test_in): os.remove(test_in)
        if os.path.exists(test_out): os.remove(test_out)

def run_import(config, db_name, sql_file_path):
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
    cursor.execute(f'DROP DATABASE IF EXISTS "{db_name}"')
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

if __name__ == "__main__":
    if len(sys.argv) > 1 and sys.argv[1] == "--test":
        print("Running tests...")
        install_driver()
        test_load_env()
        test_transpile_quotes()
        test_transpile_sql_syntax()
        test_transpile_file()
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
        
    # 3. Run import
    run_import(db_config, db_name, output_file)

