#!/usr/bin/env python3
"""
V4 MANUAL DEPLOYMENT SCRIPT
Run this locally to prepare V4 for FTP upload to production
No dependencies required - uses only Python standard library
"""

import os
import sys
import subprocess
import shutil
import json
from pathlib import Path
from datetime import datetime

# Configuration
REPO_DIR = os.path.dirname(os.path.abspath(__file__))
BACKEND_DIR = os.path.join(REPO_DIR, "backend")
FRONTEND_DIR = os.path.join(REPO_DIR, "frontend")
DEPLOY_DIR = os.path.join(REPO_DIR, ".deploy_package")

# Colors
GREEN = '\033[0;32m'
BLUE = '\033[0;34m'
YELLOW = '\033[1;33m'
RED = '\033[0;31m'
NC = '\033[0m'

def print_header(msg):
    print(f"\n{BLUE}{'='*70}{NC}")
    print(f"{BLUE}{msg:^70}{NC}")
    print(f"{BLUE}{'='*70}{NC}\n")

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

def main():
    print_header("V4 MANUAL DEPLOYMENT - LOCAL PREPARATION")
    print(f"Repository: {REPO_DIR}")
    print(f"Time: {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}\n")

    # Step 1: Verify repo structure
    print_step(1, "Verify repository structure")
    required_dirs = [BACKEND_DIR, FRONTEND_DIR]
    for directory in required_dirs:
        if os.path.exists(directory):
            print_success(f"Found: {os.path.basename(directory)}/")
        else:
            print_error(f"Missing directory: {directory}")

    # Step 2: Clean previous deploy package
    print_step(2, "Clean previous deployment package")
    if os.path.exists(DEPLOY_DIR):
        shutil.rmtree(DEPLOY_DIR)
        print_success(f"Cleaned: {DEPLOY_DIR}")

    os.makedirs(DEPLOY_DIR)
    print_success(f"Created: {DEPLOY_DIR}")

    # Step 3: Update code from GitHub
    print_step(3, "Update code from GitHub")
    if run_cmd("git pull origin master", cwd=REPO_DIR):
        print_success("Code updated from GitHub")
    else:
        print_error("Failed to update code from GitHub")

    # Step 4: Build frontend
    print_step(4, "Build React frontend")
    if not os.path.exists(os.path.join(FRONTEND_DIR, "package.json")):
        print_error("package.json not found in frontend/")

    if not os.path.exists(os.path.join(FRONTEND_DIR, "node_modules")):
        if run_cmd("npm install", cwd=FRONTEND_DIR, show_output=False):
            print_success("Frontend dependencies installed")
        else:
            print_info("npm install skipped")
    else:
        print_success("Using existing node_modules")

    print_info("Building frontend (this may take 2-3 minutes)...")
    if run_cmd("npm run build", cwd=FRONTEND_DIR, show_output=False):
        print_success("Frontend built successfully")
        dist_path = os.path.join(FRONTEND_DIR, "dist")
        if os.path.exists(dist_path):
            file_count = len([f for f in os.listdir(dist_path)])
            print_success(f"Built {file_count} files in dist/")
    else:
        print_info("Frontend build had errors, checking for existing dist/...")
        dist_path = os.path.join(FRONTEND_DIR, "dist")
        if os.path.exists(dist_path):
            print_info("Using existing dist/ folder for deployment")
        else:
            print_error("No dist/ folder found and build failed - fix TypeScript errors first")

    # Step 5: Copy deployment files
    print_step(5, "Prepare deployment files")

    # Copy backend
    backend_deploy = os.path.join(DEPLOY_DIR, "backend")
    shutil.copytree(BACKEND_DIR, backend_deploy)
    print_success(f"Copied backend to {DEPLOY_DIR}/backend")

    # Copy frontend dist
    frontend_dist = os.path.join(FRONTEND_DIR, "dist")
    frontend_deploy = os.path.join(DEPLOY_DIR, "frontend_dist")
    if os.path.exists(frontend_dist):
        shutil.copytree(frontend_dist, frontend_deploy)
        print_success(f"Copied frontend dist to {DEPLOY_DIR}/frontend_dist")
    else:
        print_error("Frontend dist/ not found - build must complete first")

    # Copy deployment script
    deploy_script = os.path.join(REPO_DIR, "DEPLOY_PRODUCTION_NOW.sh")
    if os.path.exists(deploy_script):
        shutil.copy2(deploy_script, os.path.join(DEPLOY_DIR, "DEPLOY_PRODUCTION_NOW.sh"))
        print_success(f"Copied deployment script")

    # Step 6: Create deployment info
    print_step(6, "Generate deployment information")
    deploy_info = {
        "prepared_at": datetime.now().isoformat(),
        "repository": REPO_DIR,
        "deployment_dir": DEPLOY_DIR,
        "ftp_instructions": {
            "host": "burncomputers.co.za",
            "username": "burncisn",
            "target_directory": "/home/burncisn/"
        },
        "files": {
            "backend": "backend/",
            "frontend_dist": "frontend_dist/",
            "deployment_script": "DEPLOY_PRODUCTION_NOW.sh"
        }
    }

    info_file = os.path.join(DEPLOY_DIR, "DEPLOYMENT_INFO.json")
    with open(info_file, "w") as f:
        json.dump(deploy_info, f, indent=2)
    print_success(f"Generated deployment info: DEPLOYMENT_INFO.json")

    # Step 7: Create archive
    print_step(7, "Create deployment archive")
    archive_name = f"v4-deployment-{datetime.now().strftime('%Y%m%d_%H%M%S')}"
    archive_path = os.path.join(REPO_DIR, archive_name)

    try:
        shutil.make_archive(archive_path, "zip", DEPLOY_DIR)
        archive_file = f"{archive_path}.zip"
        if os.path.exists(archive_file):
            size_mb = os.path.getsize(archive_file) / (1024 * 1024)
            print_success(f"Created archive: {archive_name}.zip ({size_mb:.2f} MB)")
    except Exception as e:
        print_info(f"Archive creation skipped: {str(e)}")
        print_info("You can manually zip the .deploy_package directory")

    # Step 8: Display instructions
    print_step(8, "FTP Upload Instructions")
    print(f"""
{YELLOW}NEXT STEPS:{NC}

1. {BLUE}Open FTP Client{NC}
   • FileZilla, WinSCP, or any FTP client
   • Host: burncomputers.co.za
   • Username: burncisn
   • Password: (your cPanel password)
   • Port: 21

2. {BLUE}Upload Deployment Package{NC}
   • Navigate to: /home/burncisn/
   • Upload the entire {BLUE}.deploy_package{NC} folder
   • Or upload {BLUE}{archive_name}.zip{NC} and extract it on the server

3. {BLUE}SSH into Server (if available){NC}
   • ssh burncisn@burncomputers.co.za
   • cd /home/burncisn/
   • bash DEPLOY_PRODUCTION_NOW.sh

4. {BLUE}Alternative: Use Cron Job (if SSH unavailable){NC}
   • Create a new cron job in cPanel
   • Minute: *
   • Hour: *
   • Day: *
   • Month: *
   • Weekday: *
   • Command: cd /home/burncisn && bash DEPLOY_PRODUCTION_NOW.sh

5. {BLUE}Monitor Deployment{NC}
   • SSH: Watch the terminal output
   • Cron: Check /home/burncisn/logs/v4/django.log
   • Web: Visit https://www.burncomputers.co.za after ~30 minutes

{RED}IMPORTANT:{NC}
• The deployment script will overwrite existing V3 installation
• Estimated time: 25-30 minutes
• Requires Setup Python App to be configured for Django API to work
• React frontend will be accessible regardless of Python setup
""")

    # Summary
    print_header("PREPARATION COMPLETE")
    print(f"{GREEN}[SUCCESS] V4 deployment package is ready{NC}\n")
    print(f"Package location: {DEPLOY_DIR}")
    print(f"Archive location: {archive_path}.zip")
    print(f"\nTotal files prepared:")
    print(f"  • Backend: backend/")
    print(f"  • Frontend: frontend_dist/")
    print(f"  • Deployment script: DEPLOY_PRODUCTION_NOW.sh")
    print(f"  • Info file: DEPLOYMENT_INFO.json\n")

if __name__ == "__main__":
    main()
