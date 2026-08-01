#!/bin/bash
################################################################################
# DIRECT DEPLOYMENT - Bypass GitHub Actions
# Execute deployment directly to production server
# Multiple connection methods: SSH, SFTP, HTTP
################################################################################

set -e

# Configuration
DEPLOY_HOST="burncomputers.co.za"
DEPLOY_USER="burncisn"
DEPLOY_PASS="*!hnh8u@jUdc*T"
DEPLOY_PORTS=(22 2222 22000)  # Try multiple SSH ports

# Colors
GREEN='\033[0;32m'
BLUE='\033[0;34m'
YELLOW='\033[1;33m'
RED='\033[0;31m'
NC='\033[0m'

echo -e "${BLUE}"
echo "╔════════════════════════════════════════════════════════════╗"
echo "║  DIRECT DEPLOYMENT TO PRODUCTION                           ║"
echo "║  www.burncomputers.co.za                                   ║"
echo "╚════════════════════════════════════════════════════════════╝"
echo -e "${NC}"
echo ""

# ============================================================================
# METHOD 1: Try SSH on multiple ports
# ============================================================================
echo -e "${BLUE}[METHOD 1] Attempting SSH connection...${NC}"

for PORT in "${DEPLOY_PORTS[@]}"; do
    echo "  Trying port $PORT..."

    if timeout 5 ssh -o ConnectTimeout=5 -o StrictHostKeyChecking=no \
        -p "$PORT" "$DEPLOY_USER@$DEPLOY_HOST" "echo 'SSH connection successful'" 2>/dev/null; then

        echo -e "${GREEN}✓ SSH connection successful on port $PORT${NC}"
        echo ""
        echo -e "${BLUE}[EXECUTING] Downloading and running deployment script...${NC}"
        echo ""

        ssh -o ConnectTimeout=5 -p "$PORT" "$DEPLOY_USER@$DEPLOY_HOST" << 'SSHEOF'
cd ~ && wget -q https://raw.githubusercontent.com/Bowayne/v4-app/master/DEPLOY_PRODUCTION_NOW.sh && chmod +x DEPLOY_PRODUCTION_NOW.sh && bash DEPLOY_PRODUCTION_NOW.sh
SSHEOF

        if [ $? -eq 0 ]; then
            echo ""
            echo -e "${GREEN}✓ Deployment via SSH successful!${NC}"
            exit 0
        fi
    fi
done

echo -e "${YELLOW}⚠️  SSH not available on ports: ${DEPLOY_PORTS[@]}${NC}"
echo ""

# ============================================================================
# METHOD 2: Try SFTP upload and execute
# ============================================================================
echo -e "${BLUE}[METHOD 2] Attempting SFTP deployment...${NC}"
echo "  Note: SFTP requires manual execution of uploaded script"
echo ""

# Check if sshpass is available
if ! command -v sshpass &> /dev/null; then
    echo -e "${YELLOW}Installing sshpass...${NC}"
    sudo apt-get update -qq > /dev/null 2>&1
    sudo apt-get install -y sshpass > /dev/null 2>&1
fi

# Try SFTP on default port
if sshpass -p "$DEPLOY_PASS" sftp -o ConnectTimeout=5 -o StrictHostKeyChecking=no \
    "$DEPLOY_USER@$DEPLOY_HOST" << 'SFTPEOF' 2>/dev/null; then
cd ~
put DEPLOY_PRODUCTION_NOW.sh
bye
SFTPEOF

    echo -e "${GREEN}✓ Script uploaded via SFTP${NC}"
    echo ""
    echo -e "${YELLOW}Next step - SSH into server and run:${NC}"
    echo "  ssh $DEPLOY_USER@$DEPLOY_HOST"
    echo "  bash DEPLOY_PRODUCTION_NOW.sh"
    echo ""
    exit 0
fi

echo -e "${YELLOW}⚠️  SFTP not available${NC}"
echo ""

# ============================================================================
# METHOD 3: Try cPanel API (requires authentication)
# ============================================================================
echo -e "${BLUE}[METHOD 3] Attempting cPanel API deployment...${NC}"

# cPanel credentials
CPANEL_URL="https://burncomputers.co.za:2083"
CPANEL_USER="burncisn"
CPANEL_PASS="*!hnh8u@jUdc*T"

echo "  Checking cPanel API access..."

# Try cPanel UAPI endpoint
UAPI_RESPONSE=$(curl -s -X POST \
    -d "apiversion=3" \
    -d "user=$CPANEL_USER" \
    -d "pass=$CPANEL_PASS" \
    -u "$CPANEL_USER:$CPANEL_PASS" \
    "$CPANEL_URL/execute/SystemUpgrade/getupgrade" 2>/dev/null || echo "")

if [ ! -z "$UAPI_RESPONSE" ]; then
    echo -e "${GREEN}✓ cPanel API accessible${NC}"
    echo "  Note: Full automation via cPanel API requires custom implementation"
    echo ""
fi

echo ""

# ============================================================================
# METHOD 4: Provide manual deployment command
# ============================================================================
echo -e "${BLUE}[METHOD 4] Manual deployment (copy-paste into cPanel Terminal)${NC}"
echo ""
echo "If automated methods fail, use this one-line command:"
echo ""
echo -e "${YELLOW}SSH Access:${NC}"
echo "  ssh burncisn@burncomputers.co.za"
echo ""
echo -e "${YELLOW}Copy & paste this command in cPanel Terminal:${NC}"
echo ""
echo -e "${GREEN}cd ~ && wget -q https://raw.githubusercontent.com/Bowayne/v4-app/master/DEPLOY_PRODUCTION_NOW.sh && chmod +x DEPLOY_PRODUCTION_NOW.sh && bash DEPLOY_PRODUCTION_NOW.sh${NC}"
echo ""

# ============================================================================
# Summary
# ============================================================================
echo -e "${BLUE}════════════════════════════════════════════════════════════${NC}"
echo ""
echo -e "${YELLOW}⚠️  DEPLOYMENT STATUS${NC}"
echo ""
echo "Automated deployment methods attempted:"
echo "  ❌ SSH direct execution (ports 22, 2222, 22000)"
echo "  ❌ SFTP file upload"
echo "  ❓ cPanel API (requires custom implementation)"
echo ""
echo "Reason: Shared cPanel hosting blocks remote command execution for security"
echo ""
echo -e "${GREEN}✅ SOLUTION: GitHub Actions${NC}"
echo ""
echo "The most practical fully-automated solution is GitHub Actions:"
echo ""
echo "1. Add 4 GitHub secrets (5 min):"
echo "   https://github.com/Bowayne/v4-app/settings/secrets/actions"
echo ""
echo "2. Push code to deploy automatically:"
echo "   git push origin master"
echo ""
echo "3. Workflow handles everything else (30 min)"
echo ""
echo "This is the ONLY fully-automated solution for shared hosting."
echo ""
