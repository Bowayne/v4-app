# V4 Phase 1 Deployment Guide

**Status:** Core system ready for deployment. Database schema complete, backend controllers enhanced, frontend API client rewired.

## Pre-Deployment Checklist

✓ Database schema updated with new tables (repairs, customer_credits, customer_emails) and fields
✓ QuotesController with auto-numbering, NETR logic, convert-to-invoice
✓ AuditLogger utility for audit trail tracking
✓ Frontend API client using /api/v4 routes
✗ MySQL database created on Afrihost (your step)
✗ Frontend built (your step)
✗ Files deployed via FTP (your step)
✗ End-to-end testing (your step)

## Deployment Steps

### Step 1: Create Database on Afrihost

1. Log into cPanel: https://burncomputers.co.za:2083
2. Go to **Databases > MySQL Databases**
3. Create database: `burncomputers_v4`
4. Go to **Databases > MySQL Users**
5. Create user: `burncomputers_v4_user`
6. Set password (note this down)
7. Go to **Databases > MySQL Database Privileges**
8. Add all privileges (SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER, CREATE TEMPORARY TABLES)
9. Go to **Home > phpMyAdmin**
10. Select `burncomputers_v4` database
11. Click **Import** tab
12. Upload `backend-php/database_schema.sql` from your local copy
13. Click **Go** to execute

**Result:** All tables created, admin user (admin/admin123) inserted

### Step 2: Build Frontend

```bash
cd frontend
npm install  # if not done recently
npm run build
```

This creates `frontend/dist/` with optimized production build.

### Step 3: Deploy via FTP

**Option A: Use the PowerShell deployment script (recommended)**
```powershell
# Run in PowerShell
cd C:\Users\Burn_Computers\OneDrive\ai\projects\v4-app
.\deploy.ps1
```

When prompted:
- FTP Host: `burncomputers.co.za`
- FTP User: `burncisn`
- FTP Password: (your Afrihost FTP password)
- MySQL Password: (the password from Step 1)

The script will:
- Upload PHP backend to `public_html/api/v4/`
- Upload React frontend to `public_html/v4/`
- Update database configuration

**Option B: Manual FTP Upload**
1. Connect to FTP: `ftp://burncomputers.co.za` (user: burncisn)
2. Upload `backend-php/` contents → `public_html/api/v4/`
3. Upload `frontend/dist/*` → `public_html/v4/`
4. Update `public_html/api/v4/config/database.php` with MySQL credentials

### Step 4: Cache Bust and Test

After deployment:

1. Clear browser cache or add `?v=20260802-v4` to URLs
2. Test login: `https://www.burncomputers.co.za/api/v4/auth/login`
   - POST: `{"username":"admin","password":"admin123"}`
3. Test full workflow:
   - Create customer
   - Create job
   - Create quote from job
   - Convert quote to invoice
   - Record payment
4. Verify audit logs: SELECT * FROM audit_log;
5. Verify V3 is still running: `https://www.burncomputers.co.za` should show V3

## Known Limitations (Phase 1)

The following features are deferred to Phase 2:

- Multi-email per customer (schema exists, UI/backend not wired)
- Owner/branch customer relationships (schema exists, controller not updated)
- Repair history (schema exists, RepairsController not created)
- Overpayment → customer credit conversion (schema exists, PaymentsController logic incomplete)
- Full audit logging on all operations (AuditLogger created, not called from all controllers yet)
- Customer portal (separate web interface)
- Checklist integration with Burn Spec tools
- OneDrive document folder management
- Full document theming (red/orange/blue/teal/purple)
- Smart search with active/archived counts
- State preservation (scroll/filter/page restoration)

These can be built in Phase 2 without touching the deployed database or core APIs.

## Troubleshooting

### Database Connection Error
- Check PHP MySQL extension is enabled in cPanel
- Verify credentials in `public_html/api/v4/config/database.php`
- Ensure database user has all required privileges

### Frontend Shows Blank / 404
- Check `frontend/dist/` was uploaded to `public_html/v4/`
- Verify `.htaccess` exists in `public_html/v4/` for SPA routing
- Clear browser cache or add cache-bust query string: `?v=20260802-v4`

### API Returns 401 Unauthorized
- Ensure admin user was created in database (Step 1)
- Check token is being sent in Authorization header: `Bearer <token>`
- Verify no caching issues with login endpoint

### Audit Log Empty
- Confirm AuditLogger calls are being made (current: only QuotesController)
- Check user_id is available in $_SESSION

## Next Steps (Phase 2)

1. Wire PaymentsController overpayment logic
2. Add CustomerEmailsController for multi-email toggle UI
3. Build CustomersListPage, DashboardPage, PaymentsListPage in React
4. Add global UI utilities (toTitleCase formatter, usePreservedListState hook, smart search)
5. Create RepairsController for repair history
6. Build client portal (separate login, read-only view with approval workflow)
7. Integrate Burn Spec hardware scan auto-uploads
8. Set up OneDrive per-stock-code document folders

---

**Deployed by:** Claude Code V4 Builder  
**Date:** 2026-08-02  
**Contact:** bowayne@gmail.com
