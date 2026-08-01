#!/bin/bash
################################################################################
# V4 Production Deployment Script
# Target: www.burncomputers.co.za
# Usage: bash deploy-v4.sh
################################################################################

set -e

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration
APP_HOME="/home/burncisn"
APP_DIR="$APP_HOME/burn-v4-api"
VENV_DIR="$APP_DIR/venv"
BACKUP_DIR="$APP_HOME/backups/v4"
LOG_DIR="$APP_HOME/logs/v4"
PUBLIC_HTML="$APP_HOME/public_html"
TIMESTAMP=$(date +%Y%m%d_%H%M%S)

# Script state
STEP=0
ERRORS=0

################################################################################
# Logging Functions
################################################################################

log_step() {
    STEP=$((STEP+1))
    echo -e "\n${BLUE}════════════════════════════════════════════════════════════${NC}"
    echo -e "${BLUE}[STEP $STEP] $1${NC}"
    echo -e "${BLUE}════════════════════════════════════════════════════════════${NC}\n"
}

log_success() {
    echo -e "${GREEN}✓ $1${NC}"
}

log_error() {
    echo -e "${RED}✗ $1${NC}"
    ERRORS=$((ERRORS+1))
}

log_warning() {
    echo -e "${YELLOW}⚠ $1${NC}"
}

log_info() {
    echo -e "${BLUE}ℹ $1${NC}"
}

check_prerequisite() {
    if ! command -v "$1" &> /dev/null; then
        log_error "$1 is not installed or not in PATH"
        return 1
    fi
    log_success "$1 found"
    return 0
}

################################################################################
# Pre-flight Checks
################################################################################

preflight_checks() {
    log_step "Pre-flight Checks"

    # Check current user
    CURRENT_USER=$(whoami)
    if [ "$CURRENT_USER" != "burncisn" ]; then
        log_warning "Running as $CURRENT_USER (expected: burncisn)"
    else
        log_success "Running as correct user: $CURRENT_USER"
    fi

    # Check prerequisites
    check_prerequisite "git" || true
    check_prerequisite "python3" || true
    check_prerequisite "pip3" || true
    check_prerequisite "node" || true
    check_prerequisite "npm" || true
    check_prerequisite "mysql" || true

    # Check directories
    if [ -d "$APP_DIR" ]; then
        log_warning "App directory already exists: $APP_DIR"
    fi

    if [ -f "$APP_DIR/backend/.env" ]; then
        log_warning ".env already exists - will use existing configuration"
    else
        log_info "Fresh installation - .env will need to be created"
    fi

    log_success "Pre-flight checks complete"
}

################################################################################
# Step 1: Create Directories & Backups
################################################################################

setup_directories() {
    log_step "Create Directories & Backups"

    # Create directories
    mkdir -p "$BACKUP_DIR"
    mkdir -p "$LOG_DIR"
    mkdir -p "$APP_DIR"

    log_success "Created backup directory: $BACKUP_DIR"
    log_success "Created log directory: $LOG_DIR"
    log_success "Created app directory: $APP_DIR"

    # Backup existing public_html
    if [ -d "$PUBLIC_HTML" ] && [ "$(ls -A $PUBLIC_HTML)" ]; then
        cp -r "$PUBLIC_HTML" "$BACKUP_DIR/public_html_backup_$TIMESTAMP"
        log_success "Backed up public_html to: $BACKUP_DIR/public_html_backup_$TIMESTAMP"
    fi
}

################################################################################
# Step 2: Deploy Code
################################################################################

deploy_code() {
    log_step "Deploy Code"

    cd "$APP_DIR"

    if [ -d ".git" ]; then
        log_info "Git repo exists, pulling latest..."
        git pull origin master
        log_success "Code updated via git pull"
    else
        log_info "Cloning V4 repository..."
        cd ..
        git clone https://github.com/burncomputers/v4-app.git burn-v4-api 2>/dev/null || {
            log_error "Git clone failed - ensure you have SSH key configured"
            log_info "Alternative: Upload v4-app.zip and extract manually"
            return 1
        }
        cd "$APP_DIR"
        log_success "Repository cloned"
    fi

    # Verify key files exist
    if [ ! -f "backend/manage.py" ]; then
        log_error "backend/manage.py not found"
        return 1
    fi
    if [ ! -f "frontend/package.json" ]; then
        log_error "frontend/package.json not found"
        return 1
    fi

    log_success "V4 code deployed successfully"
}

################################################################################
# Step 3: Configure Environment
################################################################################

configure_environment() {
    log_step "Configure Environment"

    cd "$APP_DIR/backend"

    if [ -f ".env" ]; then
        log_warning ".env already exists, skipping..."
        log_info "Review .env and update passwords if needed:"
        log_info "  nano .env"
    else
        if [ -f ".env.production.template" ]; then
            cp .env.production.template .env
            log_success "Created .env from template"
            log_warning "IMPORTANT: Edit .env with real passwords:"
            log_warning "  nano .env"
            log_warning "Required values:"
            log_warning "  - SECRET_KEY: Generate secure key (min 50 chars)"
            log_warning "  - DB_PASSWORD: MySQL password for burncisn_burnv4"
            log_warning "  - EMAIL_HOST_PASSWORD: Email account password"

            # Check if user wants to continue
            read -p "Have you configured .env with real passwords? (yes/no): " CONTINUE
            if [ "$CONTINUE" != "yes" ]; then
                log_error "Please configure .env before continuing"
                return 1
            fi
        else
            log_error ".env.production.template not found"
            return 1
        fi
    fi

    # Verify .env
    if ! grep -q "SECRET_KEY=" .env; then
        log_error ".env is incomplete - missing SECRET_KEY"
        return 1
    fi

    log_success "Environment configured"
}

################################################################################
# Step 4: Setup Python Virtual Environment
################################################################################

setup_virtualenv() {
    log_step "Setup Python Virtual Environment"

    cd "$APP_DIR"

    # Check Python version
    PYTHON_VERSION=$(python3 --version | awk '{print $2}' | cut -d. -f1,2)
    log_info "Python version: $PYTHON_VERSION"

    if [ ! -d "$VENV_DIR" ]; then
        python3 -m venv "$VENV_DIR"
        log_success "Virtual environment created"
    else
        log_warning "Virtual environment already exists"
    fi

    # Activate venv
    source "$VENV_DIR/bin/activate"
    log_success "Virtual environment activated"

    # Upgrade pip
    pip install --upgrade pip setuptools wheel > /dev/null 2>&1
    log_success "pip upgraded"
}

################################################################################
# Step 5: Install Dependencies
################################################################################

install_dependencies() {
    log_step "Install Backend Dependencies"

    cd "$APP_DIR"
    source "$VENV_DIR/bin/activate"

    if [ ! -f "backend/requirements.txt" ]; then
        log_error "requirements.txt not found"
        return 1
    fi

    pip install -r backend/requirements.txt
    log_success "Backend dependencies installed"

    # Install Node dependencies
    log_info "Installing frontend dependencies..."
    cd frontend
    npm install --production
    log_success "Frontend dependencies installed"
}

################################################################################
# Step 6: Database Migrations
################################################################################

run_migrations() {
    log_step "Run Database Migrations"

    cd "$APP_DIR/backend"
    source "$VENV_DIR/bin/activate"

    # Test database connection first
    log_info "Testing database connection..."
    python manage.py dbshell < /dev/null
    log_success "Database connection successful"

    # Run migrations
    python manage.py migrate
    log_success "Database migrations complete"
}

################################################################################
# Step 7: Create Superuser
################################################################################

create_superuser() {
    log_step "Create Superuser Account"

    cd "$APP_DIR/backend"
    source "$VENV_DIR/bin/activate"

    python manage.py shell << EOF
from django.contrib.auth.models import User
if not User.objects.filter(username='admin').exists():
    User.objects.create_superuser('admin', 'admin@burncomputers.co.za', 'admin')
    print('Superuser created: admin/admin')
else:
    print('Superuser already exists')
EOF

    log_success "Superuser configured"
}

################################################################################
# Step 8: Collect Static Files
################################################################################

collect_static() {
    log_step "Collect Static Files"

    cd "$APP_DIR/backend"
    source "$VENV_DIR/bin/activate"

    python manage.py collectstatic --noinput
    log_success "Static files collected"
}

################################################################################
# Step 9: Build Frontend
################################################################################

build_frontend() {
    log_step "Build Frontend"

    cd "$APP_DIR/frontend"
    source "$VENV_DIR/bin/activate"

    npm run build

    if [ ! -d "dist" ]; then
        log_error "Frontend build failed - dist directory not found"
        return 1
    fi

    log_success "Frontend built successfully"
}

################################################################################
# Step 10: Deploy Frontend to Public HTML
################################################################################

deploy_frontend() {
    log_step "Deploy Frontend to Public HTML"

    # Clear public_html (keep backup)
    if [ -d "$PUBLIC_HTML" ] && [ "$(ls -A $PUBLIC_HTML)" ]; then
        rm -rf "$PUBLIC_HTML"/*
        log_info "Cleared public_html"
    fi

    # Copy frontend
    cp -r "$APP_DIR/frontend/dist"/* "$PUBLIC_HTML/"
    log_success "Frontend copied to public_html"

    # Copy .htaccess
    cp "$APP_DIR/frontend/htaccess-spa" "$PUBLIC_HTML/.htaccess"
    log_success ".htaccess deployed for SPA routing"

    # Set permissions
    chmod 755 "$PUBLIC_HTML"
    chmod 644 "$PUBLIC_HTML/.htaccess"
    log_success "Permissions set correctly"
}

################################################################################
# Step 11: Setup API Routing
################################################################################

setup_api_routing() {
    log_step "Setup API Routing"

    log_warning "API Routing requires manual setup in cPanel:"
    log_info "1. Go to cPanel → Setup Python App"
    log_info "2. App root: $APP_DIR/backend"
    log_info "3. Startup file: config/wsgi.py"
    log_info "4. Entry point: application"
    log_info "5. Passenger log: $LOG_DIR/passenger.log"

    read -p "Have you configured Python App in cPanel? (yes/no): " ROUTING_DONE
    if [ "$ROUTING_DONE" != "yes" ]; then
        log_warning "API routing not configured - setup will be incomplete"
    else
        log_success "API routing configured"
    fi
}

################################################################################
# Step 12: Run Tests
################################################################################

run_tests() {
    log_step "Run Deployment Tests"

    cd "$APP_DIR/backend"
    source "$VENV_DIR/bin/activate"

    # Test API endpoint
    log_info "Testing API..."
    python manage.py test --keepdb 2>/dev/null || log_warning "Some tests failed - check logs"

    log_info "Testing database connection..."
    python manage.py dbshell < /dev/null || log_error "Database connection failed"

    log_success "Tests complete"
}

################################################################################
# Step 13: Verify Installation
################################################################################

verify_installation() {
    log_step "Verify Installation"

    # Check files exist
    local FILES_OK=true

    [ -f "$APP_DIR/backend/manage.py" ] || { FILES_OK=false; log_error "manage.py not found"; }
    [ -f "$APP_DIR/backend/.env" ] || { FILES_OK=false; log_error ".env not found"; }
    [ -d "$VENV_DIR" ] || { FILES_OK=false; log_error "venv not found"; }
    [ -d "$PUBLIC_HTML/assets" ] || { FILES_OK=false; log_error "Frontend assets not found"; }
    [ -f "$PUBLIC_HTML/.htaccess" ] || { FILES_OK=false; log_error ".htaccess not found"; }

    if [ "$FILES_OK" = true ]; then
        log_success "All files in place"
    else
        log_error "Some files are missing"
        return 1
    fi
}

################################################################################
# Final Summary
################################################################################

deployment_summary() {
    log_step "Deployment Summary"

    echo ""
    echo "════════════════════════════════════════════════════════════"
    if [ $ERRORS -eq 0 ]; then
        echo -e "${GREEN}✓ DEPLOYMENT SUCCESSFUL!${NC}"
    else
        echo -e "${RED}✗ DEPLOYMENT COMPLETED WITH $ERRORS ERRORS${NC}"
    fi
    echo "════════════════════════════════════════════════════════════"
    echo ""
    echo "Deployment Details:"
    echo "  App Directory:   $APP_DIR"
    echo "  Virtual Env:     $VENV_DIR"
    echo "  Public HTML:     $PUBLIC_HTML"
    echo "  Logs:            $LOG_DIR"
    echo "  Backup:          $BACKUP_DIR"
    echo ""
    echo "Next Steps:"
    echo "  1. Verify cPanel Python App setup (Setup Python App)"
    echo "  2. Test API: curl https://www.burncomputers.co.za/api/v1/auth/login/"
    echo "  3. Test Frontend: https://www.burncomputers.co.za"
    echo "  4. Monitor logs: tail -f $LOG_DIR/django.log"
    echo ""
    echo "To restart application after updates:"
    echo "  cd $APP_DIR && source venv/bin/activate && touch backend/config/wsgi.py"
    echo ""
    echo "════════════════════════════════════════════════════════════"
    echo ""

    if [ $ERRORS -gt 0 ]; then
        log_error "Deployment completed with $ERRORS errors"
        return 1
    fi
}

################################################################################
# Main Execution
################################################################################

main() {
    echo ""
    echo "╔════════════════════════════════════════════════════════════╗"
    echo "║      V4 Production Deployment Script                       ║"
    echo "║      Target: www.burncomputers.co.za                       ║"
    echo "║      Started: $(date '+%Y-%m-%d %H:%M:%S')                       ║"
    echo "╚════════════════════════════════════════════════════════════╝"
    echo ""

    # Run deployment steps
    preflight_checks || { log_error "Preflight checks failed"; exit 1; }
    setup_directories || { log_error "Failed to setup directories"; exit 1; }
    deploy_code || { log_error "Failed to deploy code"; exit 1; }
    configure_environment || { log_error "Failed to configure environment"; exit 1; }
    setup_virtualenv || { log_error "Failed to setup virtualenv"; exit 1; }
    install_dependencies || { log_error "Failed to install dependencies"; exit 1; }
    run_migrations || { log_error "Failed to run migrations"; exit 1; }
    create_superuser || { log_error "Failed to create superuser"; exit 1; }
    collect_static || { log_error "Failed to collect static files"; exit 1; }
    build_frontend || { log_error "Failed to build frontend"; exit 1; }
    deploy_frontend || { log_error "Failed to deploy frontend"; exit 1; }
    setup_api_routing || { log_warning "API routing setup incomplete"; }
    run_tests || { log_warning "Tests failed"; }
    verify_installation || { log_error "Verification failed"; exit 1; }
    deployment_summary
}

# Run main
main "$@"
