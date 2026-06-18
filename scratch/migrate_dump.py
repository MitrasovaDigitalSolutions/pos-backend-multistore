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

if __name__ == "__main__":
    if len(sys.argv) > 1 and sys.argv[1] == "--test":
        print("Running initial script setup test...")
        install_driver()
        print("Setup test PASSED!")
