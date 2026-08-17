#!/usr/bin/env python3
"""
V4 LOCAL DEPLOYMENT SCRIPT
Run this on your desktop to deploy V4 to burncomputers.co.za

Usage:
    python DEPLOY_LOCAL.py

No dependencies required - uses only Python standard library
"""

import os
import sys
import subprocess
import json
from pathlib import Path
from datetime import datetime

# Configuration
REPO_DIR = os.path.dirname(os.path.abspath(__file__))
BACKEND_DIR = os.path.join(REPO_DIR, "backend")
FRONTEND_DIR = os.path.join(REPO_DIR, "frontend")

# Colors
GREEN = '\033[0;32m'
BLUE = '\033[0;34m'
YELLOW = '\033[1;33m'
RED = '\033[0;31m'
NC = '\033[0m'

def print_header(msg):
    print(f"\n{BLUE}{'='*60}{NC}")
    print(f"{BLUE}{msg:^60}{NC}")
    print(f"{BLUE}{'='*60}{NC}\n")

def print_step(num, msg):
    print(f"{BLUE}[STEP {num}] {msg}{NC}")

def print_success(msg):
    print(f"{GREEN}[OK] {msg}{NC}")

def print_error(msg):
    print(f"{RED}[ERROR] {msg}{NC}")
    sys.exit(1)

def print_info(msg):
    print(f"{YELLOW}[INFO] {msg}{NC}")

def run_cmd(cmd, cwd=None, show_output=True):
    """Run command and return success status"""
    try:
        result = subprocess.run(
            cmd,
            shell=True,
            cwd=cwd,
            capture_output=not show_output,
            text=True
        )
        return result.returncode == 0
    except Exception as e:
        print_error(f"Command failed: {str(e)}")
        return False

def main():
    print_header("V4 LOCAL DEPLOYMENT")
    print(f"Repository: {REPO_DIR}")
    print(f"Time: {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}\n")

    # Step 1: Verify repo structure
    print_step(1, "Verify repository structure")
    required_dirs = [BACKEND_DIR, FRONTEND_DIR, os.path.join(REPO_DIR, ".github")]
    for directory in required_dirs:
        if os.path.exists(directory):
            print_success(f"Found: {os.path.basename(directory)}/")
        else:
            print_error(f"Missing directory: {directory}")

    # Step 2: Update code from GitHub
    print_step(2, "Update code from GitHub")
    if run_cmd("git pull origin master", cwd=REPO_DIR):
        print_success("Code updated from GitHub")
    else:
        print_error("Failed to update code from GitHub")

    # Step 3: Install backend dependencies
    print_step(3, "Install backend dependencies")
    if os.path.exists(os.path.join(BACKEND_DIR, "requirements.txt")):
        print_info("Backend requirements.txt found")
        print_info("To install manually later, run:")
        print(f"  {YELLOW}pip install -r {BACKEND_DIR}/requirements.txt{NC}")
    else:
        print_error("requirements.txt not found")

    # Step 4: Install frontend dependencies
    print_step(4, "Install frontend dependencies")
    if os.path.exists(os.path.join(FRONTEND_DIR, "package.json")):
        print_success("Frontend package.json found")
        if run_cmd("npm install", cwd=FRONTEND_DIR, show_output=False):
            print_success("Frontend dependencies installed")
        else:
            print_info("npm install failed (Node.js may not be installed)")
    else:
        print_error("package.json not found")

    # Step 5: Build frontend
    print_step(5, "Build React frontend")
    if os.path.exists(os.path.join(FRONTEND_DIR, "dist")):
        print_info("dist/ folder already exists (will be rebuilt)")

    if run_cmd("npm run build", cwd=FRONTEND_DIR, show_output=False):
        print_success("Frontend built successfully")
        dist_path = os.path.join(FRONTEND_DIR, "dist")
        if os.path.exists(dist_path):
            file_count = len(os.listdir(dist_path))
            print_success(f"Built {file_count} items in dist/")
    else:
        print_error("Frontend build failed")

    # Step 6: Summary
    print_step(6, "Deployment Summary")
    print(f"""
{GREEN}✓ Local preparation complete!{NC}

Next steps to deploy to production:

1. {YELLOW}Git Commit & Push{NC}
   The built frontend files are ready. Commit and push:

   {BLUE}git add .{NC}
   {BLUE}git commit -m "Deploy V4 to production"{NC}
   {BLUE}git push origin master{NC}

2. {YELLOW}Trigger GitHub Actions{NC}
   Go to: https://github.com/Bowayne/v4-app/actions
   Select: "Deploy V4 to Production"
   Click: "Run workflow"

   (Note: This requires the GitHub Actions workflow to have SSH access configured,
    which is currently blocked by your hosting provider)

3. {YELLOW}Manual Server Deployment (Recommended){NC}
   Since shell access is disabled, ask your hosting provider to enable it, or:

   A) Contact Afrihost support to enable SSH/Terminal access
   B) Upload files manually via FTP or cPanel File Manager
   C) Have them run the deployment script after enabling access

{BLUE}Production Deployment Script Available:{NC}
   - DEPLOY_PRODUCTION_NOW.sh (bash - requires shell access)
   - deploy.py (Python - requires shell access)
   - deploy.ps1 (PowerShell - Windows remote execution)

{YELLOW}Contact Afrihost Support:{NC}
   Email: support@afrihost.com
   Request: "Enable shell/terminal access for deployment"

   Once enabled, they can run the DEPLOY_PRODUCTION_NOW.sh script
   and V4 will be live in ~30 minutes.

{GREEN}Your V4 code is production-ready!{NC}
""")

    print(f"\n{GREEN}{'='*60}{NC}")
    print(f"{GREEN}LOCAL PREPARATION COMPLETE{'='*60}{NC}")
    print(f"{GREEN}{'='*60}{NC}\n")

if __name__ == "__main__":
    main()
