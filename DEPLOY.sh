#!/bin/bash
# V4 Production Deployment Script
# Run on www.burncomputers.co.za cPanel server
# Usage: bash DEPLOY.sh

set -e

echo "=========================================="
echo "V4 Production Deployment"
echo "Target: www.burncomputers.co.za"
echo "=========================================="

# Configuration
APP_DIR="/home/burncisn/burn-v4-api"
VENV_DIR="$APP_DIR/venv"
BACKUP_DIR="/home/burncisn/backups/v4"
DATE=$(date +%Y%m%d_%H%M%S)

# Colors for output
GREEN='\033[0;32m'
BLUE='\033[0;34m'
RED='\033[0;31m'
NC='\033[0m' # No Color

echo -e "${BLUE}[1/8] Creating backup...${NC}"
mkdir -p "$BACKUP_DIR"
cp -r "$APP_DIR" "$BACKUP_DIR/v4_backup_$DATE" 2>/dev/null || true
echo -e "${GREEN}✓ Backup created at $BACKUP_DIR/v4_backup_$DATE${NC}"

echo -e "${BLUE}[2/8] Pulling latest code...${NC}"
cd "$APP_DIR"
git pull origin master
echo -e "${GREEN}✓ Code updated${NC}"

echo -e "${BLUE}[3/8] Creating/activating virtual environment...${NC}"
if [ ! -d "$VENV_DIR" ]; then
    python3 -m venv "$VENV_DIR"
fi
source "$VENV_DIR/bin/activate"
echo -e "${GREEN}✓ Virtual environment ready${NC}"

echo -e "${BLUE}[4/8] Installing dependencies...${NC}"
pip install --upgrade pip
pip install -r backend/requirements.txt
echo -e "${GREEN}✓ Dependencies installed${NC}"

echo -e "${BLUE}[5/8] Running database migrations...${NC}"
cd backend
python manage.py migrate
echo -e "${GREEN}✓ Migrations applied${NC}"

echo -e "${BLUE}[6/8] Collecting static files...${NC}"
python manage.py collectstatic --noinput
echo -e "${GREEN}✓ Static files collected${NC}"

echo -e "${BLUE}[7/8] Building frontend...${NC}"
cd ../frontend
npm install --production
npm run build
echo -e "${GREEN}✓ Frontend built${NC}"

echo -e "${BLUE}[8/8] Deploying frontend...${NC}"
# Copy dist/ to public_html
cp -r dist/* /home/burncisn/public_html/
# Copy .htaccess for SPA routing
cp htaccess-spa /home/burncisn/public_html/.htaccess
echo -e "${GREEN}✓ Frontend deployed${NC}"

echo ""
echo -e "${GREEN}=========================================="
echo "✓ Deployment Complete!"
echo "=========================================="
echo "Frontend: https://www.burncomputers.co.za"
echo "API: https://www.burncomputers.co.za/api/v1/"
echo ""
echo "Next steps:"
echo "1. Test API endpoints"
echo "2. Verify database connection"
echo "3. Check logs in: /home/burncisn/burn-v4-api/logs/"
echo "=========================================${NC}"

deactivate
