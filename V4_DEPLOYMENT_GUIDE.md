# V4 Deployment Guide - Complete Setup for Afrihost

**Status:** V4 Backend complete and ready for deployment  
**Timeline:** ~1-2 hours setup + testing

---

## STEP 1: Create MySQL Database on Afrihost

1. Log in to **cPanel**: https://burncomputers.co.za:2083
2. Go to: **Databases → MySQL Databases**
3. Create new database:
   - **Database Name:** `burncomputers_v4`
   - Click "Create Database"

4. Create new user:
   - Go to: **Databases → MySQL Users**
   - **Username:** `burncomputers_v4_user`
   - **Password:** Generate a strong password
   - Click "Create User"

5. Add privileges:
   - Go to: **Databases → MySQL Database Privileges**
   - Select user `burncomputers_v4_user`
   - Select database `burncomputers_v4`
   - Check: SELECT, INSERT, UPDATE, DELETE
   - Click "Make Changes"

**Save these credentials** - you'll need them in Step 3.

---

## STEP 2: Deploy Backend Files via FTP

1. **Connect to Afrihost via FTP:**
   - Host: `burncomputers.co.za`
   - Username: `burncisn`
   - Password: (your cPanel password)
   - Port: 21

2. **Create folder structure:**
   ```
   public_html/
   └── api/
       └── v4/
   ```

3. **Upload all PHP files:**
   ```
   public_html/api/v4/
   ├── config/
   │   ├── database.php
   │   └── auth.php
   ├── controllers/
   │   ├── AuthController.php
   │   ├── CustomersController.php
   │   ├── JobsController.php
   │   ├── InvoicesController.php
   │   ├── PaymentsController.php
   │   ├── QuotesController.php
   │   ├── ChecklistsController.php
   │   └── ReportsController.php
   ├── utils/
   │   ├── Response.php
   │   └── Database.php
   ├── middleware/
   │   └── auth.php
   ├── index.php
   └── .htaccess
   ```

---

## STEP 3: Configure Database Connection

1. **Open:** `public_html/api/v4/config/database.php` (via FTP or cPanel editor)
2. **Replace these lines with your credentials from Step 1:**
   ```php
   $db_host = 'localhost';
   $db_name = 'burncomputers_v4';        // Keep as is
   $db_user = 'burncomputers_v4_user';   // Keep as is
   $db_password = 'YOUR_PASSWORD_HERE';  // <- REPLACE with your password
   ```

3. **Update auth secret (optional but recommended):**
   - Open: `public_html/api/v4/config/auth.php`
   - Replace: `define('AUTH_SECRET_KEY', 'CHANGE_THIS...');`
   - With: A random string (e.g., `abc123def456ghi789`)

---

## STEP 4: Initialize Database

1. **Go to:** cPanel → **phpMyAdmin**
2. **Select database:** `burncomputers_v4`
3. **Click:** "SQL" tab
4. **Paste:** Contents of `database_schema.sql`
5. **Click:** "Go" button

✅ All tables created + admin user added (username: `admin`, password: `admin123`)

---

## STEP 5: Build & Deploy Frontend

1. **Build locally:**
   ```bash
   cd frontend
   npm run build
   ```

2. **Upload via FTP to:**
   ```
   public_html/v4/
   ```

3. **Contents should be:**
   ```
   public_html/v4/
   ├── index.html
   ├── assets/
   │   ├── *.js
   │   ├── *.css
   │   └── *.map
   └── .htaccess (for SPA routing - create if missing)
   ```

---

## STEP 6: Create SPA .htaccess for Frontend

If `.htaccess` doesn't exist in `public_html/v4/`, create it:

```apache
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteBase /v4/
  RewriteRule ^index\.html$ - [L]
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteCond %{REQUEST_FILENAME} !-d
  RewriteRule . /v4/index.html [L]
</IfModule>
```

---

## STEP 7: Test Deployment

### Test Backend:
```bash
curl -X POST https://www.burncomputers.co.za/api/v4/auth/login \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"admin123"}'
```

Expected response:
```json
{
  "success": true,
  "message": "Login successful",
  "data": {
    "token": "eyJ...",
    "user": {...}
  }
}
```

### Test Frontend:
Visit: https://www.burncomputers.co.za/v4/

Should show V4 login page

---

## STEP 8: Configure Frontend API URL

1. **Open:** `frontend/src/api/client.ts`
2. **Update API base:**
   ```typescript
   const API_BASE = '/api/v4';  // This should already be correct
   ```

3. **Rebuild if needed:**
   ```bash
   npm run build
   ```

---

## VERIFICATION CHECKLIST

- [ ] MySQL database created and populated with schema
- [ ] PHP backend files uploaded to `public_html/api/v4/`
- [ ] `database.php` configured with correct credentials
- [ ] React frontend built and uploaded to `public_html/v4/`
- [ ] Both V3 and V4 running simultaneously
- [ ] Backend API responding to requests
- [ ] Frontend loads without errors
- [ ] Login works with admin/admin123

---

## TROUBLESHOOTING

### Backend shows "Connection Error"
- Check `database.php` password is correct
- Verify database user has proper permissions
- Ensure database name is `burncomputers_v4`

### Frontend shows "Cannot reach API"
- Check API URL in frontend (should be `/api/v4`)
- Verify backend files are in `public_html/api/v4/`
- Check `.htaccess` in both directories

### 404 Errors on API endpoints
- Verify `mod_rewrite` is enabled on server
- Check `.htaccess` files exist in both `api/v4/` and `v4/`
- Restart server (cPanel: Restart Apache)

### Login fails
- Check `users` table has admin record
- Verify password hash is correct in database
- Check request format (POST with JSON body)

---

## NEXT STEPS (After Deployment)

1. ✅ Test all CRUD operations (Create, Read, Update, Delete)
2. ✅ Test user login/logout
3. ✅ Verify data isolation between V3 and V4
4. ✅ Migrate existing V3 data to V4 (if needed)
5. ✅ Train staff on new V4 interface
6. ✅ Establish cutover schedule

---

## SUPPORT

If deployment issues arise:
1. Check error logs in cPanel → Error Logs
2. Verify all files uploaded correctly
3. Double-check database configuration
4. Confirm all table permissions set correctly

V4 is now ready for production use! 🎉
