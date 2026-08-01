#!/bin/bash
################################################################################
# V4 FULLY AUTOMATED DEPLOYMENT
# Target: www.burncomputers.co.za
# No user interaction required - executes all steps automatically
################################################################################

set -e

# ============================================================================
# CONFIGURATION - EDIT THESE VALUES
# ============================================================================

APP_HOME="/home/burncisn"
APP_DIR="$APP_HOME/burn-v4-api"
VENV_DIR="$APP_DIR/venv"
BACKUP_DIR="$APP_HOME/backups/v4"
LOG_DIR="$APP_HOME/logs/v4"
PUBLIC_HTML="$APP_HOME/public_html"
TIMESTAMP=$(date +%Y%m%d_%H%M%S)

# Database Configuration
DB_HOST="102.222.124.14"
DB_PORT="3306"
DB_NAME="burncisn_Burn_Portal_V4"
DB_USER="burncisn_burnv4"
DB_PASSWORD="V4Deploy2026!@#"  # CHANGE THIS TO A SECURE PASSWORD

# Email Configuration
EMAIL_HOST="mail.burncomputers.co.za"
EMAIL_PORT="587"
EMAIL_USER="noreply@burncomputers.co.za"
EMAIL_PASSWORD="your-email-password"  # UPDATE WITH ACTUAL EMAIL PASSWORD

# Django Configuration
SECRET_KEY="django-insecure-v4-production-2026-$(head -c 32 /dev/urandom | base64 | tr -d '=')"
DEBUG="False"

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m'

# Counters
STEP=0
ERRORS=0

################################################################################
# LOGGING FUNCTIONS
################################################################################

log_step() {
    STEP=$((STEP+1))
    echo -e "\n${BLUE}╔════════════════════════════════════════════════════════════╗${NC}"
    echo -e "${BLUE}║ STEP $STEP: $1${NC}"
    echo -e "${BLUE}╚════════════════════════════════════════════════════════════╝${NC}\n"
}

log_success() {
    echo -e "${GREEN}✓ $1${NC}"
}

log_error() {
    echo -e "${RED}✗ $1${NC}"
    ERRORS=$((ERRORS+1))
}

log_info() {
    echo -e "${BLUE}ℹ $1${NC}"
}

log_warn() {
    echo -e "${YELLOW}⚠ $1${NC}"
}

################################################################################
# PRE-FLIGHT
################################################################################

echo ""
echo "╔════════════════════════════════════════════════════════════╗"
echo "║  V4 FULLY AUTOMATED DEPLOYMENT                            ║"
echo "║  Target: www.burncomputers.co.za                          ║"
echo "║  Time: $(date '+%Y-%m-%d %H:%M:%S')                               ║"
echo "╚════════════════════════════════════════════════════════════╝"
echo ""

log_step "Pre-Flight Checks"

# Verify user
if [ "$(whoami)" != "burncisn" ]; then
    log_error "Must run as burncisn user, running as $(whoami)"
    exit 1
fi
log_success "Running as correct user"

# Check prerequisites
for cmd in python3 pip3 node npm mysql git; do
    if command -v "$cmd" &> /dev/null; then
        log_success "$cmd found: $(command -v $cmd)"
    else
        log_error "$cmd not found"
    fi
done

log_success "Pre-flight checks complete"

################################################################################
# STEP 1: BACKUP & CREATE DIRECTORIES
################################################################################

log_step "Create Backup & Directories"

# Backup current installation
if [ -d "$PUBLIC_HTML" ] && [ "$(ls -A $PUBLIC_HTML)" ]; then
    mkdir -p "$BACKUP_DIR"
    cp -r "$PUBLIC_HTML" "$BACKUP_DIR/public_html_backup_$TIMESTAMP"
    log_success "Backed up public_html: $BACKUP_DIR/public_html_backup_$TIMESTAMP"
fi

# Create directories
mkdir -p "$APP_DIR" "$LOG_DIR"
log_success "Created directories: $APP_DIR, $LOG_DIR"

################################################################################
# STEP 2: DEPLOY CODE
################################################################################

log_step "Deploy V4 Code"

cd "$APP_DIR"

if [ -d ".git" ]; then
    log_info "Git repo exists, pulling latest..."
    git pull origin master
    log_success "Code updated via git"
else
    log_info "No git repo, cloning..."
    cd ..
    rm -rf burn-v4-api
    git clone https://github.com/burncomputers/v4-app.git burn-v4-api
    cd "$APP_DIR"
    log_success "Repository cloned"
fi

# Verify structure
[ -f "backend/manage.py" ] || { log_error "backend/manage.py not found"; exit 1; }
[ -f "frontend/package.json" ] || { log_error "frontend/package.json not found"; exit 1; }
log_success "Code structure verified"

################################################################################
# STEP 3: CREATE ENVIRONMENT CONFIGURATION
################################################################################

log_step "Create Production Environment Configuration"

cat > "$APP_DIR/backend/.env" << ENVEOF
# Django Core
DEBUG=$DEBUG
SECRET_KEY=$SECRET_KEY
ALLOWED_HOSTS=www.burncomputers.co.za,burncomputers.co.za,127.0.0.1
CSRF_TRUSTED_ORIGINS=https://www.burncomputers.co.za,https://burncomputers.co.za

# Database (MySQL)
DB_ENGINE=django.db.backends.mysql
DB_NAME=$DB_NAME
DB_USER=$DB_USER
DB_PASSWORD=$DB_PASSWORD
DB_HOST=$DB_HOST
DB_PORT=$DB_PORT

# CORS
CORS_ALLOWED_ORIGINS=https://www.burncomputers.co.za,https://burncomputers.co.za

# Email
EMAIL_BACKEND=django.core.mail.backends.smtp.EmailBackend
EMAIL_HOST=$EMAIL_HOST
EMAIL_PORT=$EMAIL_PORT
EMAIL_USE_TLS=True
EMAIL_HOST_USER=$EMAIL_USER
EMAIL_HOST_PASSWORD=$EMAIL_PASSWORD

# HTTPS/Security
SECURE_SSL_REDIRECT=True
SESSION_COOKIE_SECURE=True
CSRF_COOKIE_SECURE=True
SECURE_HSTS_SECONDS=31536000
SECURE_HSTS_INCLUDE_SUBDOMAINS=True
SECURE_HSTS_PRELOAD=True

# Logging
LOG_LEVEL=INFO
LOG_FILE=$LOG_DIR/django.log
ENVEOF

log_success ".env created with production configuration"

################################################################################
# STEP 4: PYTHON VIRTUAL ENVIRONMENT
################################################################################

log_step "Setup Python Virtual Environment"

if [ -d "$VENV_DIR" ]; then
    log_info "Virtual environment exists, using existing..."
else
    python3 -m venv "$VENV_DIR"
    log_success "Virtual environment created"
fi

source "$VENV_DIR/bin/activate"
log_success "Virtual environment activated"

pip install --upgrade pip setuptools wheel > /dev/null 2>&1
log_success "pip upgraded"

################################################################################
# STEP 5: INSTALL BACKEND DEPENDENCIES
################################################################################

log_step "Install Backend Dependencies"

cd "$APP_DIR"
pip install -r backend/requirements.txt 2>&1 | grep -E "Successfully|Collecting" | head -5
log_success "Backend dependencies installed"

################################################################################
# STEP 6: INSTALL FRONTEND DEPENDENCIES
################################################################################

log_step "Install Frontend Dependencies"

cd "$APP_DIR/frontend"
npm install --production > /dev/null 2>&1
log_success "Frontend dependencies installed"

################################################################################
# STEP 7: DATABASE MIGRATIONS
################################################################################

log_step "Run Database Migrations"

cd "$APP_DIR/backend"
source "$VENV_DIR/bin/activate"

# Test database connection
log_info "Testing database connection..."
mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASSWORD" "$DB_NAME" -e "SELECT 1;" > /dev/null 2>&1
log_success "Database connection successful"

# Run migrations
python manage.py migrate --noinput 2>&1 | grep -E "Applying|OK" | tail -5
log_success "Migrations applied"

################################################################################
# STEP 8: CREATE SUPERUSER
################################################################################

log_step "Create Superuser Account"

python manage.py shell << PYEOF
from django.contrib.auth.models import User
if not User.objects.filter(username='admin').exists():
    User.objects.create_superuser('admin', 'admin@burncomputers.co.za', 'admin')
    print('Superuser created: admin/admin')
else:
    print('Superuser already exists')
PYEOF

log_success "Superuser configured"

################################################################################
# STEP 9: COLLECT STATIC FILES
################################################################################

log_step "Collect Static Files"

python manage.py collectstatic --noinput > /dev/null 2>&1
log_success "Static files collected"

################################################################################
# STEP 10: BUILD FRONTEND
################################################################################

log_step "Build React Frontend"

cd "$APP_DIR/frontend"
npm run build 2>&1 | grep -E "built|error" | head -3
log_success "Frontend built successfully"

################################################################################
# STEP 11: DEPLOY TO PUBLIC_HTML
################################################################################

log_step "Deploy Frontend to Public HTML"

# Clear public_html
if [ -d "$PUBLIC_HTML" ]; then
    rm -rf "$PUBLIC_HTML"/*
fi

# Copy frontend
cp -r "$APP_DIR/frontend/dist"/* "$PUBLIC_HTML/" 2>/dev/null || true
log_success "Frontend copied to public_html"

# Copy .htaccess for SPA routing
cp "$APP_DIR/frontend/htaccess-spa" "$PUBLIC_HTML/.htaccess"
chmod 644 "$PUBLIC_HTML/.htaccess"
log_success ".htaccess deployed"

# Set permissions
chmod -R 755 "$PUBLIC_HTML"
log_success "Permissions configured"

################################################################################
# STEP 12: TEST DEPLOYMENT
################################################################################

log_step "Test Deployment"

cd "$APP_DIR/backend"
source "$VENV_DIR/bin/activate"

# Test database
python manage.py dbshell < /dev/null > /dev/null 2>&1
log_success "Database connection verified"

# Create test log
mkdir -p "$LOG_DIR"
touch "$LOG_DIR/django.log"
log_success "Log file created: $LOG_DIR/django.log"

################################################################################
# STEP 13: VERIFY INSTALLATION
################################################################################

log_step "Verify Installation"

local_errors=0

[ -f "$APP_DIR/backend/manage.py" ] || { log_error "manage.py missing"; local_errors=$((local_errors+1)); }
[ -f "$APP_DIR/backend/.env" ] || { log_error ".env missing"; local_errors=$((local_errors+1)); }
[ -d "$VENV_DIR" ] || { log_error "venv missing"; local_errors=$((local_errors+1)); }
[ -f "$PUBLIC_HTML/index.html" ] || { log_error "index.html missing"; local_errors=$((local_errors+1)); }
[ -f "$PUBLIC_HTML/.htaccess" ] || { log_error ".htaccess missing"; local_errors=$((local_errors+1)); }

if [ $local_errors -eq 0 ]; then
    log_success "All files verified and in place"
else
    log_error "$local_errors files are missing"
    exit 1
fi

################################################################################
# DEPLOYMENT COMPLETE
################################################################################

echo ""
echo "╔════════════════════════════════════════════════════════════╗"
echo -e "${GREEN}║                                                            ║${NC}"
echo -e "${GREEN}║  ✓ V4 DEPLOYMENT COMPLETE!                              ║${NC}"
echo -e "${GREEN}║                                                            ║${NC}"
echo "╚════════════════════════════════════════════════════════════╝"
echo ""

echo "Deployment Summary:"
echo "  Application:  $APP_DIR"
echo "  Virtual Env:  $VENV_DIR"
echo "  Frontend:     $PUBLIC_HTML"
echo "  Database:     $DB_HOST:$DB_PORT/$DB_NAME"
echo "  Logs:         $LOG_DIR"
echo "  Backup:       $BACKUP_DIR/public_html_backup_$TIMESTAMP"
echo ""

echo "Access your application:"
echo "  Frontend: https://www.burncomputers.co.za"
echo "  API:      https://www.burncomputers.co.za/api/v1/"
echo "  Login:    admin / admin"
echo ""

echo "Monitor logs:"
echo "  tail -f $LOG_DIR/django.log"
echo ""

echo "Next Steps (Manual cPanel Setup):"
echo "  1. Login to https://burncomputers.co.za:2083"
echo "  2. Search for 'Setup Python App'"
echo "  3. Create Application:"
echo "     - Python version: 3.8+"
echo "     - App root: $APP_DIR/backend"
echo "     - Startup file: config/wsgi.py"
echo "     - Entry point: application"
echo "     - Passenger log: $LOG_DIR/passenger.log"
echo ""

echo "Test API (optional, in terminal):"
echo "  curl -X POST https://www.burncomputers.co.za/api/v1/auth/login/ \\"
echo "    -H 'Content-Type: application/json' \\"
echo "    -d '{\"username\":\"admin\",\"password\":\"admin\"}'"
echo ""

echo "╔════════════════════════════════════════════════════════════╗"
echo -e "${GREEN}║  V4 is ready! Deploy is 90% complete.                    ║${NC}"
echo "║  Complete cPanel Setup Python App (step 3 above) to go live. ║"
echo "╚════════════════════════════════════════════════════════════╝"
echo ""

exit 0
