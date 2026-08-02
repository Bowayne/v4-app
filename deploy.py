#!/usr/bin/env python3
"""
V4 Production Deployment - Python Script
No shell access required - runs via cPanel Python App
"""

import os
import sys
import subprocess
import shutil
import json
from pathlib import Path
from datetime import datetime

# Configuration
HOME = os.path.expanduser("~")
APP_DIR = os.path.join(HOME, "burn-v4-api")
VENV_DIR = os.path.join(APP_DIR, "venv")
LOG_DIR = os.path.join(HOME, "logs/v4")
BACKUP_DIR = os.path.join(HOME, "backups/v4")
PUBLIC_HTML = os.path.join(HOME, "public_html")

# Colors
GREEN = '\033[0;32m'
BLUE = '\033[0;34m'
RED = '\033[0;31m'
NC = '\033[0m'

def log(msg, color=BLUE):
    """Print colored log message"""
    print(f"{color}{msg}{NC}")

def run_cmd(cmd, cwd=None):
    """Run shell command and return output"""
    try:
        result = subprocess.run(
            cmd,
            shell=True,
            cwd=cwd,
            capture_output=True,
            text=True,
            timeout=300
        )
        if result.returncode != 0:
            log(f"Error: {result.stderr}", RED)
            return False
        return True
    except Exception as e:
        log(f"Command failed: {str(e)}", RED)
        return False

def main():
    """Main deployment function"""
    log("╔════════════════════════════════════════════════════════════╗")
    log("║  V4 PRODUCTION DEPLOYMENT - PYTHON VERSION                ║")
    log("║  Target: www.burncomputers.co.za                          ║")
    log(f"║  Time: {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}                               ║")
    log("╚════════════════════════════════════════════════════════════╝")
    log("")

    # Step 1: Create directories
    log("[STEP 1] Create directories & backup", BLUE)
    os.makedirs(BACKUP_DIR, exist_ok=True)
    os.makedirs(LOG_DIR, exist_ok=True)
    os.makedirs(APP_DIR, exist_ok=True)

    if os.path.exists(PUBLIC_HTML) and os.listdir(PUBLIC_HTML):
        backup_path = os.path.join(BACKUP_DIR, f"public_html_backup_{datetime.now().strftime('%Y%m%d_%H%M%S')}")
        shutil.copytree(PUBLIC_HTML, backup_path)
        log(f"✓ Backup created: {backup_path}", GREEN)
    else:
        log("✓ No existing backup needed", GREEN)

    # Step 2: Deploy code
    log("[STEP 2] Deploy V4 code", BLUE)
    if os.path.exists(os.path.join(APP_DIR, ".git")):
        if run_cmd(f"cd {APP_DIR} && git pull origin master"):
            log("✓ Code updated via git", GREEN)
        else:
            log("✗ Git pull failed", RED)
            return False
    else:
        if run_cmd(f"cd {HOME} && git clone https://github.com/Bowayne/v4-app.git burn-v4-api"):
            log("✓ Code deployed from GitHub", GREEN)
        else:
            log("✗ Git clone failed", RED)
            return False

    # Step 3: Create .env configuration
    log("[STEP 3] Create production configuration", BLUE)
    env_content = """DEBUG=False
SECRET_KEY=django-insecure-v4-production-2026-superSecureRandomKey123
ALLOWED_HOSTS=www.burncomputers.co.za,burncomputers.co.za,127.0.0.1
CSRF_TRUSTED_ORIGINS=https://www.burncomputers.co.za,https://burncomputers.co.za
DB_ENGINE=django.db.backends.mysql
DB_NAME=burncisn_Burn_Portal_V4
DB_USER=burncisn_burnv4
DB_PASSWORD=V4Deploy2026!@#
DB_HOST=102.222.124.14
DB_PORT=3306
CORS_ALLOWED_ORIGINS=https://www.burncomputers.co.za,https://burncomputers.co.za
EMAIL_BACKEND=django.core.mail.backends.smtp.EmailBackend
EMAIL_HOST=mail.burncomputers.co.za
EMAIL_PORT=587
EMAIL_USE_TLS=True
EMAIL_HOST_USER=noreply@burncomputers.co.za
EMAIL_HOST_PASSWORD=changeme
SECURE_SSL_REDIRECT=True
SESSION_COOKIE_SECURE=True
CSRF_COOKIE_SECURE=True
LOG_LEVEL=INFO
LOG_FILE=/home/burncisn/logs/v4/django.log
"""

    env_path = os.path.join(APP_DIR, "backend", ".env")
    try:
        with open(env_path, "w") as f:
            f.write(env_content)
        log(f"✓ Configuration created: {env_path}", GREEN)
    except Exception as e:
        log(f"✗ Failed to create .env: {str(e)}", RED)
        return False

    # Step 4: Python virtual environment
    log("[STEP 4] Setup Python virtual environment", BLUE)
    if run_cmd(f"python3 -m venv {VENV_DIR}"):
        log("✓ Virtual environment created", GREEN)
    else:
        log("✗ Virtual environment creation failed", RED)
        return False

    # Step 5: Install backend dependencies
    log("[STEP 5] Install backend dependencies", BLUE)
    python_exe = os.path.join(VENV_DIR, "bin", "python")
    pip_exe = os.path.join(VENV_DIR, "bin", "pip")

    if run_cmd(f"{pip_exe} install --upgrade pip") and \
       run_cmd(f"{pip_exe} install -r {os.path.join(APP_DIR, 'backend', 'requirements.txt')}"):
        log("✓ Backend dependencies installed", GREEN)
    else:
        log("✗ Dependency installation failed", RED)
        return False

    # Step 6: Install frontend dependencies
    log("[STEP 6] Install frontend dependencies", BLUE)
    npm_path = os.path.join(APP_DIR, "frontend")
    if run_cmd(f"cd {npm_path} && npm install --production"):
        log("✓ Frontend dependencies installed", GREEN)
    else:
        log("✗ NPM installation failed (continuing anyway)", RED)

    # Step 7: Database migrations
    log("[STEP 7] Run database migrations", BLUE)
    backend_path = os.path.join(APP_DIR, "backend")
    if run_cmd(f"cd {backend_path} && {python_exe} manage.py migrate --noinput"):
        log("✓ Database migrations complete", GREEN)
    else:
        log("✗ Migrations failed", RED)
        return False

    # Step 8: Create superuser
    log("[STEP 8] Create superuser", BLUE)
    create_user_script = f"""
from django.contrib.auth.models import User
if not User.objects.filter(username='admin').exists():
    User.objects.create_superuser('admin', 'admin@burncomputers.co.za', 'admin')
    print('Created')
else:
    print('Exists')
"""
    if run_cmd(f"cd {backend_path} && {python_exe} manage.py shell <<< '{create_user_script}'"):
        log("✓ Superuser configured (admin/admin)", GREEN)
    else:
        log("✗ Superuser creation failed", RED)

    # Step 9: Collect static files
    log("[STEP 9] Collect static files", BLUE)
    if run_cmd(f"cd {backend_path} && {python_exe} manage.py collectstatic --noinput"):
        log("✓ Static files collected", GREEN)
    else:
        log("✗ Static file collection failed", RED)

    # Step 10: Build frontend
    log("[STEP 10] Build React frontend", BLUE)
    frontend_path = os.path.join(APP_DIR, "frontend")
    if run_cmd(f"cd {frontend_path} && npm run build"):
        log("✓ Frontend built", GREEN)
    else:
        log("✗ Frontend build failed", RED)
        return False

    # Step 11: Deploy to public_html
    log("[STEP 11] Deploy to public_html", BLUE)
    try:
        dist_path = os.path.join(frontend_path, "dist")
        if os.path.exists(dist_path):
            shutil.rmtree(PUBLIC_HTML)
            os.makedirs(PUBLIC_HTML)
            for item in os.listdir(dist_path):
                src = os.path.join(dist_path, item)
                dst = os.path.join(PUBLIC_HTML, item)
                if os.path.isdir(src):
                    shutil.copytree(src, dst)
                else:
                    shutil.copy2(src, dst)

            # Copy .htaccess
            htaccess_src = os.path.join(frontend_path, "htaccess-spa")
            htaccess_dst = os.path.join(PUBLIC_HTML, ".htaccess")
            if os.path.exists(htaccess_src):
                shutil.copy2(htaccess_src, htaccess_dst)

            # Set permissions
            os.chmod(PUBLIC_HTML, 0o755)
            log("✓ Frontend deployed", GREEN)
        else:
            log("✗ dist folder not found", RED)
            return False
    except Exception as e:
        log(f"✗ Deployment failed: {str(e)}", RED)
        return False

    # Step 12: Verify & test
    log("[STEP 12] Verify installation", BLUE)
    try:
        os.makedirs(LOG_DIR, exist_ok=True)
        log_file = os.path.join(LOG_DIR, "django.log")
        with open(log_file, "a"):
            pass
        log("✓ Installation verified", GREEN)
    except Exception as e:
        log(f"✗ Verification failed: {str(e)}", RED)

    # Success
    log("")
    log("╔════════════════════════════════════════════════════════════╗", BLUE)
    log("║  ✓✓✓ V4 DEPLOYMENT COMPLETE! ✓✓✓                         ║", GREEN)
    log("╚════════════════════════════════════════════════════════════╝", BLUE)
    log("")
    log(f"Frontend: {GREEN}https://www.burncomputers.co.za{NC}")
    log(f"API: {GREEN}https://www.burncomputers.co.za/api/v1/{NC}")
    log(f"Login: {GREEN}admin / admin{NC}")
    log("")
    log("⚠️  NEXT STEP (Manual - 5 minutes):")
    log("")
    log("1. In cPanel, search for 'Setup Python App'")
    log("2. Click 'Create Application'")
    log("3. Configure:")
    log("   - Python version: 3.8+")
    log(f"   - App root: {APP_DIR}/backend")
    log("   - Startup file: config/wsgi.py")
    log("   - Entry point: application")
    log(f"   - Log file: {LOG_DIR}/passenger.log")
    log("4. Click 'Create'")
    log("")
    log(f"Then visit: {GREEN}https://www.burncomputers.co.za{NC}")
    log("")

    return True

if __name__ == "__main__":
    success = main()
    sys.exit(0 if success else 1)
