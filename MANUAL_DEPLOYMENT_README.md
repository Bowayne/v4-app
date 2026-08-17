# V4 Manual Deployment Guide

## Overview

This guide provides step-by-step instructions for manually deploying V4 to production using FTP and cron jobs, without requiring SSH or Terminal access.

## Prerequisites

- FileZilla, WinSCP, or similar FTP client
- cPanel access to https://burncomputers.co.za:2083
- Python 3.x installed locally (for the deployment prep script)

## Option 1: Automated Local Preparation (Recommended)

### Step 1: Run Local Preparation Script

```bash
python DEPLOY_MANUAL_FTP.py
```

This script will:
- ✓ Verify your repository structure
- ✓ Update code from GitHub (git pull)
- ✓ Build the React frontend (npm run build)
- ✓ Prepare backend files
- ✓ Create a deployment package
- ✓ Generate a ZIP archive ready for upload

**Output:** 
- `.deploy_package/` directory with all necessary files
- `.zip` archive for easy FTP upload

### Step 2: Upload via FTP

1. Open your FTP client
2. Connect to:
   - **Host:** burncomputers.co.za
   - **Username:** burncisn
   - **Password:** (your cPanel password)
   - **Port:** 21

3. Navigate to `/home/burncisn/`

4. Upload one of:
   - The entire `.deploy_package` folder, OR
   - The `.zip` archive (then extract on server)

### Step 3: Trigger Deployment

#### Method A: Create Cron Job (Recommended - No SSH needed)

1. Log into cPanel: https://burncomputers.co.za:2083
2. Navigate to: Tools → Cron Jobs
3. Create a new cron job with:
   - **Minute:** `*` (every minute)
   - **Hour:** `*` (every hour)
   - **Day:** `*` (every day)
   - **Month:** `*` (every month)
   - **Weekday:** `*` (every day of week)
   - **Command:** `cd /home/burncisn && bash DEPLOY_PRODUCTION_NOW.sh`

4. The deployment will start within 1 minute
5. Check progress in `/home/burncisn/logs/v4/django.log`

#### Method B: SSH (If available)

```bash
ssh burncisn@burncomputers.co.za
cd /home/burncisn
bash DEPLOY_PRODUCTION_NOW.sh
```

Watch the terminal output for progress.

## Option 2: Manual File Preparation

If you prefer not to use the automation script:

### Step 1: Build Frontend Locally

```bash
cd frontend
npm install
npm run build
```

This creates `frontend/dist/` with all static files.

### Step 2: Prepare Backend Files

Copy these directories:
- `backend/` → `/home/burncisn/burn-v4-api/backend`
- `frontend/dist/` → `/home/burncisn/burn-v4-api/frontend/dist`
- `DEPLOY_PRODUCTION_NOW.sh` → `/home/burncisn/`

### Step 3: Run Deployment Script

Same as Option 1, Step 3 above.

## What the Deployment Script Does

The `DEPLOY_PRODUCTION_NOW.sh` script performs 12 automated steps:

1. Creates backup of current installation
2. Clones/updates code from GitHub
3. Creates Python virtual environment
4. Installs backend dependencies (pip)
5. Installs frontend dependencies (npm)
6. Runs database migrations
7. Creates admin superuser (admin/admin)
8. Collects Django static files
9. Builds React frontend
10. Deploys frontend to public_html
11. Configures logging
12. Verifies installation

**Estimated runtime:** 25-30 minutes

## Monitoring Deployment

### Check Current Status

```bash
# SSH into server
ssh burncisn@burncomputers.co.za

# View deployment logs
tail -f /home/burncisn/logs/v4/django.log

# Check if process is running
ps aux | grep DEPLOY
```

### After Deployment Completes

1. **Frontend:** Visit https://www.burncomputers.co.za
   - React app should load

2. **Backend API:** Visit https://www.burncomputers.co.za/api/v1/
   - Will show error if Setup Python App not configured

3. **Admin Panel:** Visit https://www.burncomputers.co.za/admin
   - May not be accessible without Django server setup

## Important Notes

### ✓ What Will Work
- React frontend (static files)
- Assets and styles
- Frontend routing
- Browser-side features

### ✗ What May Not Work
- Django REST API endpoints
- Database access
- Admin panel
- Server-side processing

**Reason:** Django API requires "Setup Python App" to be configured in cPanel, which is not available on your current hosting tier.

## Troubleshooting

### Deployment Script Fails

1. Check the log file:
   ```bash
   tail -100 /home/burncisn/logs/v4/django.log
   ```

2. Verify file permissions:
   ```bash
   ls -la /home/burncisn/burn-v4-api/
   ```

3. Check disk space:
   ```bash
   df -h /home/burncisn/
   ```

### Frontend Doesn't Load

1. Check if files exist:
   ```bash
   ls -la /home/burncisn/public_html/
   ```

2. Verify permissions:
   ```bash
   chmod -R 755 /home/burncisn/public_html/
   ```

### API Returns 404 or Error

This is expected without Setup Python App. To fix:
1. Upgrade hosting package to include Setup Python App
2. Contact Afrihost support to enable it on current package
3. Configure alternative Python server (uWSGI, Gunicorn)

## Rollback to V3

If deployment fails or you need to rollback:

1. V3 backup was created during deployment in `/home/burncisn/backups/v3/`
2. Contact support or restore manually via FTP
3. Previous cron jobs for V3 can be re-enabled

## Support

For issues:
- **Hosting:** support@afrihost.com
- **Deployment Log:** `/home/burncisn/logs/v4/django.log`
- **Email Notifications:** Cron jobs email output to `admin@burncomputers.co.za`

## Summary

| Step | Method | Time | Difficulty |
|------|--------|------|-----------|
| 1. Local Prep | Run `DEPLOY_MANUAL_FTP.py` | 5 min | Easy |
| 2. FTP Upload | Use FTP client | 5-10 min | Easy |
| 3. Trigger | Create cron job in cPanel | 2 min | Easy |
| 4. Wait | Automatic execution | 25-30 min | N/A |
| 5. Verify | Visit website | 1 min | Easy |

**Total Effort:** ~45 minutes (mostly automated)
