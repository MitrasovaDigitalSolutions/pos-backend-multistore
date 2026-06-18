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

if __name__ == "__main__":
    if len(sys.argv) > 1 and sys.argv[1] == "--test":
        print("Running tests...")
        install_driver()
        test_load_env()
        print("All tests PASSED successfully!")

