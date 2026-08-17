#!/bin/bash

echo "=========================================="
echo "V4 Repository - Create & Push"
echo "=========================================="
echo ""
echo "This script will:"
echo "  1. Create GitHub repo: burncomputers/v4-app"
echo "  2. Push all 11 commits"
echo ""
echo "You need to:"
echo "  - Have GitHub CLI (gh) installed and authenticated"
echo "  OR"
echo "  - Have git configured with GitHub credentials"
echo ""
echo "To authenticate with GitHub:"
echo "  Option A: Install GitHub CLI"
echo "    - Windows: Download from https://cli.github.com/"
echo "    - Then: gh auth login"
echo ""
echo "  Option B: Use Personal Access Token"
echo "    - Generate at: https://github.com/settings/tokens"
echo "    - Then: git config --global user.name 'Burn Computers'"
echo "    - And:  git config --global credential.helper store"
echo ""
echo "Ready? Press Enter to continue..."
read

# Try with gh command
if command -v gh &> /dev/null; then
    echo "GitHub CLI found! Creating repository..."
    gh repo create burncomputers/v4-app \
        --public \
        --source=. \
        --remote=origin \
        --push \
        --description "V4 Business Management System - Production Ready"
    
    if [ $? -eq 0 ]; then
        echo ""
        echo "✓ Repository created and code pushed!"
        echo "  https://github.com/burncomputers/v4-app"
        exit 0
    fi
fi

# Fall back to git push
echo ""
echo "Using git push..."
git push -u origin master

echo ""
echo "✓ Push complete!"
echo "  https://github.com/burncomputers/v4-app"
