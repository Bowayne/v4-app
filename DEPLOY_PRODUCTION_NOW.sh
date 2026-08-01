#!/bin/bash
################################################################################
# V4 PRODUCTION DEPLOYMENT - Execute in cPanel Terminal
# This script deploys V4 to www.burncomputers.co.za in one command
# No interaction required - fully automated 12-step deployment
################################################################################

set -e

HOME=/home/burncisn
APP_DIR="$HOME/burn-v4-api"
VENV_DIR="$APP_DIR/venv"
LOG_DIR="$HOME/logs/v4"
BACKUP_DIR="$HOME/backups/v4"
PUBLIC_HTML="$HOME/public_html"

# Colors
GREEN='\033[0;32m'
BLUE='\033[0;34m'
NC='\033[0m'

echo -e "${BLUE}"
echo "╔════════════════════════════════════════════════════════════╗"
echo "║  V4 PRODUCTION DEPLOYMENT - FULLY AUTOMATED               ║"
echo "║  Target: www.burncomputers.co.za                          ║"
echo "║  Time: $(date '+%Y-%m-%d %H:%M:%S')                               ║"
echo "╚════════════════════════════════════════════════════════════╝"
echo -e "${NC}"

# ============================================================================
# STEP 1: Create directories & backup
# ============================================================================
echo -e "${BLUE}[STEP 1] Create directories & backup${NC}"
mkdir -p "$BACKUP_DIR" "$LOG_DIR" "$APP_DIR"
if [ -d "$PUBLIC_HTML" ] && [ "$(ls -A $PUBLIC_HTML)" ]; then
    cp -r "$PUBLIC_HTML" "$BACKUP_DIR/public_html_backup_$(date +%Y%m%d_%H%M%S)"
fi
echo -e "${GREEN}✓ Directories created, backup saved${NC}"

# ============================================================================
# STEP 2: Deploy code
# ============================================================================
echo -e "${BLUE}[STEP 2] Deploy V4 code${NC}"
cd "$APP_DIR"
if [ -d ".git" ]; then
    git pull origin master
else
    cd ..
    rm -rf burn-v4-api
    git clone https://github.com/Bowayne/v4-app.git burn-v4-api
fi
cd "$APP_DIR"
echo -e "${GREEN}✓ Code deployed from GitHub${NC}"

# ============================================================================
# STEP 3: Create .env configuration
# ============================================================================
echo -e "${BLUE}[STEP 3] Create production configuration${NC}"
cat > backend/.env << 'ENVEOF'
DEBUG=False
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
ENVEOF
echo -e "${GREEN}✓ Configuration created${NC}"

# ============================================================================
# STEP 4: Python virtual environment
# ============================================================================
echo -e "${BLUE}[STEP 4] Setup Python virtual environment${NC}"
python3 -m venv "$VENV_DIR"
source "$VENV_DIR/bin/activate"
pip install --upgrade pip > /dev/null 2>&1
echo -e "${GREEN}✓ Virtual environment ready${NC}"

# ============================================================================
# STEP 5: Install backend dependencies
# ============================================================================
echo -e "${BLUE}[STEP 5] Install backend dependencies${NC}"
pip install -r backend/requirements.txt > /dev/null 2>&1
echo -e "${GREEN}✓ Backend dependencies installed${NC}"

# ============================================================================
# STEP 6: Install frontend dependencies
# ============================================================================
echo -e "${BLUE}[STEP 6] Install frontend dependencies${NC}"
cd frontend
npm install --production > /dev/null 2>&1
cd ..
echo -e "${GREEN}✓ Frontend dependencies installed${NC}"

# ============================================================================
# STEP 7: Database migrations
# ============================================================================
echo -e "${BLUE}[STEP 7] Run database migrations${NC}"
cd backend
python manage.py migrate --noinput > /dev/null 2>&1
echo -e "${GREEN}✓ Database migrations complete${NC}"

# ============================================================================
# STEP 8: Create superuser
# ============================================================================
echo -e "${BLUE}[STEP 8] Create superuser${NC}"
python manage.py shell << 'PYEOF' > /dev/null 2>&1
from django.contrib.auth.models import User
if not User.objects.filter(username='admin').exists():
    User.objects.create_superuser('admin', 'admin@burncomputers.co.za', 'admin')
    print('Created')
else:
    print('Exists')
PYEOF
echo -e "${GREEN}✓ Superuser configured (admin/admin)${NC}"

# ============================================================================
# STEP 9: Collect static files
# ============================================================================
echo -e "${BLUE}[STEP 9] Collect static files${NC}"
python manage.py collectstatic --noinput > /dev/null 2>&1
echo -e "${GREEN}✓ Static files collected${NC}"

# ============================================================================
# STEP 10: Build frontend
# ============================================================================
echo -e "${BLUE}[STEP 10] Build React frontend${NC}"
cd ../frontend
npm run build > /dev/null 2>&1
echo -e "${GREEN}✓ Frontend built${NC}"

# ============================================================================
# STEP 11: Deploy to public_html
# ============================================================================
echo -e "${BLUE}[STEP 11] Deploy to public_html${NC}"
rm -rf "$PUBLIC_HTML"/*
cp -r dist/* "$PUBLIC_HTML/"
cp htaccess-spa "$PUBLIC_HTML/.htaccess"
chmod -R 755 "$PUBLIC_HTML"
echo -e "${GREEN}✓ Frontend deployed${NC}"

# ============================================================================
# STEP 12: Verify & test
# ============================================================================
echo -e "${BLUE}[STEP 12] Verify installation${NC}"
cd ../backend
source "$VENV_DIR/bin/activate"
python manage.py dbshell < /dev/null > /dev/null 2>&1
mkdir -p "$LOG_DIR"
touch "$LOG_DIR/django.log"
echo -e "${GREEN}✓ Installation verified${NC}"

# ============================================================================
# DEPLOYMENT COMPLETE
# ============================================================================
echo ""
echo -e "${BLUE}╔════════════════════════════════════════════════════════════╗${NC}"
echo -e "${GREEN}║  ✓✓✓ V4 DEPLOYMENT COMPLETE! ✓✓✓                         ║${NC}"
echo -e "${BLUE}╚════════════════════════════════════════════════════════════╝${NC}"
echo ""
echo "Frontend: ${GREEN}https://www.burncomputers.co.za${NC}"
echo "API: ${GREEN}https://www.burncomputers.co.za/api/v1/${NC}"
echo "Login: ${GREEN}admin / admin${NC}"
echo ""
echo "⚠️  NEXT STEP (Manual - 5 minutes):"
echo ""
echo "1. In cPanel, search for 'Setup Python App'"
echo "2. Click 'Create Application'"
echo "3. Configure:"
echo "   - Python version: 3.8+"
echo "   - App root: $APP_DIR/backend"
echo "   - Startup file: config/wsgi.py"
echo "   - Entry point: application"
echo "   - Log file: $LOG_DIR/passenger.log"
echo "4. Click 'Create'"
echo ""
echo "Then visit: ${GREEN}https://www.burncomputers.co.za${NC}"
echo ""
echo "Monitor logs:"
echo "  ${GREEN}tail -f $LOG_DIR/django.log${NC}"
echo ""
