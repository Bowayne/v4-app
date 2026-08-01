# V4 Deployment to www.burncomputers.co.za - Step-by-Step Guide

**Status:** Ready to Deploy  
**Date:** August 1, 2026  
**Target:** www.burncomputers.co.za (cPanel: burncisn)

---

## 📋 Pre-Deployment Requirements

✅ cPanel credentials: `burncisn` / `*!hnh8u@jUdc*T`  
✅ Database access: MySQL on `102.222.124.14:3306`  
✅ V4 repository cloned locally with all deployment files  
✅ HTTPS/SSL certificate already configured  

---

## 🔧 STEP 1: SSH Into Server & Create App Directory

**Option A: Via cPanel Terminal (easier)**
1. Login to https://burncomputers.co.za:2083
2. Search for "Terminal" in cPanel
3. Click "Terminal"
4. Paste commands below

**Option B: Via SSH Client**
```bash
ssh burncisn@burncomputers.co.za
```

**Commands to run:**
```bash
# Check current directory
pwd

# Create backup directory for V4 deployments
mkdir -p ~/backups/v4
mkdir -p ~/burn-v4-api
mkdir -p ~/logs/v4

# Check existing V3 structure
ls -la ~/public_html/

echo "✓ Directories created"
```

---

## 🗄️ STEP 2: Setup MySQL Database for V4

**Login to cPanel**
1. Go to https://burncomputers.co.za:2083
2. Search for "MySQL Databases"
3. Create new database:
   - Database Name: `burncisn_Burn_Portal_V4`
   - Press "Create Database"

4. Create new user:
   - Username: `burncisn_burnv4`
   - Password: Generate strong password (e.g., `V4Secure!@#2026`)
   - Press "Create User"

5. Grant privileges:
   - Select user `burncisn_burnv4`
   - Select database `burncisn_Burn_Portal_V4`
   - Check "All Privileges"
   - Press "Make Changes"

**Verify connection:**
```bash
mysql -h 102.222.124.14 -u burncisn_burnv4 -p burncisn_Burn_Portal_V4 -e "SELECT 1;"
# Enter password when prompted
# Should return: 1
```

✓ **Database ready**

---

## 📥 STEP 3: Deploy V4 Code

**Option A: Git Clone (Recommended)**
```bash
cd ~/burn-v4-api
git clone https://github.com/burncomputers/v4-app.git .
# OR if repo is private, use:
# git clone <private-repo-url> .
```

**Option B: Upload via cPanel File Manager**
1. Create zip of v4-app folder locally
2. Upload to ~/burn-v4-api via cPanel
3. Extract zip

**Verify:**
```bash
ls -la ~/burn-v4-api/
# Should show: backend/, frontend/, DEPLOYMENT.md, DEPLOY.sh, etc.

echo "✓ Code deployed"
```

---

## ⚙️ STEP 4: Create Production Configuration

**Create .env file:**
```bash
cd ~/burn-v4-api/backend

# Copy template
cp .env.production.template .env

# Edit with nano
nano .env
```

**Paste this configuration (update passwords):**
```
# Django Core
DEBUG=False
SECRET_KEY=django-insecure-v4-prod-key-2026-change-me-to-secure-string-min-50-chars
ALLOWED_HOSTS=www.burncomputers.co.za,burncomputers.co.za,127.0.0.1
CSRF_TRUSTED_ORIGINS=https://www.burncomputers.co.za,https://burncomputers.co.za

# Database (MySQL)
DB_ENGINE=django.db.backends.mysql
DB_NAME=burncisn_Burn_Portal_V4
DB_USER=burncisn_burnv4
DB_PASSWORD=V4Secure!@#2026
DB_HOST=102.222.124.14
DB_PORT=3306

# CORS
CORS_ALLOWED_ORIGINS=https://www.burncomputers.co.za,https://burncomputers.co.za

# Email (via cPanel)
EMAIL_BACKEND=django.core.mail.backends.smtp.EmailBackend
EMAIL_HOST=mail.burncomputers.co.za
EMAIL_PORT=587
EMAIL_USE_TLS=True
EMAIL_HOST_USER=noreply@burncomputers.co.za
EMAIL_HOST_PASSWORD=<your-email-password>

# HTTPS/Security
SECURE_SSL_REDIRECT=True
SESSION_COOKIE_SECURE=True
CSRF_COOKIE_SECURE=True
SECURE_HSTS_SECONDS=31536000
SECURE_HSTS_INCLUDE_SUBDOMAINS=True
SECURE_HSTS_PRELOAD=True

# Logging
LOG_LEVEL=INFO
LOG_FILE=/home/burncisn/logs/v4/django.log
```

**To save in nano:**
- Press `Ctrl + X`
- Press `Y` to confirm
- Press `Enter` to save

**Verify:**
```bash
cat .env | head -10
# Should show your configuration

echo "✓ .env configured"
```

---

## 🐍 STEP 5: Setup Python Virtual Environment

```bash
cd ~/burn-v4-api

# Check Python version
python3 --version
# Should be 3.8+

# Create virtual environment
python3 -m venv venv

# Activate virtual environment
source venv/bin/activate

# Verify activation (should show (venv) at start of terminal line)
which python

echo "✓ Virtual environment created"
```

---

## 📦 STEP 6: Install Backend Dependencies

```bash
cd ~/burn-v4-api

# Make sure venv is activated
source venv/bin/activate

# Upgrade pip
pip install --upgrade pip

# Install requirements
pip install -r backend/requirements.txt

# Verify installation
pip list | grep -E "Django|djangorestframework|mysql"
# Should show: Django, djangorestframework, mysqlclient, etc.

echo "✓ Dependencies installed"
```

---

## 🗄️ STEP 7: Run Database Migrations

```bash
cd ~/burn-v4-api/backend

# Make sure venv is activated
source ~/burn-v4-api/venv/bin/activate

# Run migrations
python manage.py migrate

# Should show:
# Operations to perform:
#   Apply all migrations: admin, auth, authtoken, contenttypes, sessions
# Running migrations: OK

echo "✓ Database migrations complete"
```

---

## 👤 STEP 8: Create Superuser Account

```bash
cd ~/burn-v4-api/backend

# Create superuser
python manage.py shell << EOF
from django.contrib.auth.models import User
if not User.objects.filter(username='admin').exists():
    User.objects.create_superuser('admin', 'admin@burncomputers.co.za', 'admin')
    print('✓ Superuser created: admin/admin')
else:
    print('✓ Superuser already exists')
EOF
```

---

## 📁 STEP 9: Collect Static Files

```bash
cd ~/burn-v4-api/backend

# Collect static files
python manage.py collectstatic --noinput

# Should show:
# 123 static files copied to '/home/burncisn/burn-v4-api/backend/static'

echo "✓ Static files collected"
```

---

## 🏗️ STEP 10: Build Frontend

```bash
cd ~/burn-v4-api/frontend

# Install Node dependencies (if not installed)
npm install --production

# Build production bundle
npm run build

# Verify build
ls -la dist/
# Should show: index.html, /assets/, etc.

echo "✓ Frontend built"
```

---

## 🌐 STEP 11: Deploy Frontend to Public HTML

```bash
# Backup existing public_html
cd ~
cp -r public_html ~/backups/v4/public_html_backup_$(date +%Y%m%d_%H%M%S)

# Copy V4 frontend
cp -r ~/burn-v4-api/frontend/dist/* ~/public_html/

# Copy .htaccess for SPA routing
cp ~/burn-v4-api/frontend/htaccess-spa ~/public_html/.htaccess

# Set proper permissions
chmod 755 ~/public_html
chmod 644 ~/public_html/.htaccess

# Verify
ls -la ~/public_html/ | head -10

echo "✓ Frontend deployed to public_html"
```

---

## 🔌 STEP 12: Configure API Routing

**Option A: Use cPanel Passenger (Recommended)**
1. Go to cPanel → Setup Python App
2. App root: `/home/burncisn/burn-v4-api/backend`
3. Application startup file: `config/wsgi.py`
4. Application entry point: `application`
5. Passenger log file: `/home/burncisn/logs/v4/passenger.log`

**Option B: Manual Gunicorn + Proxy**
```bash
# Install gunicorn
source ~/burn-v4-api/venv/bin/activate
pip install gunicorn

# Test gunicorn
cd ~/burn-v4-api/backend
gunicorn config.wsgi:application --bind 127.0.0.1:8000 --workers 4

# Create systemd service or cron restart script
# (cPanel may manage this via Passenger instead)
```

---

## 🧪 STEP 13: Test Deployment

**Test frontend loads:**
```bash
curl -I https://www.burncomputers.co.za/
# Should return: 200 OK
```

**Test API endpoint:**
```bash
curl -X POST https://www.burncomputers.co.za/api/v1/auth/login/ \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"admin"}'

# Should return JSON with token:
# {"token":"...","user":{"id":1,"username":"admin",...}}
```

**Test protected endpoint:**
```bash
# Use token from login response
curl -H "Authorization: Token <your-token>" \
  https://www.burncomputers.co.za/api/v1/jobs/

# Should return: [] (empty jobs list)
```

---

## 📊 STEP 14: Verify Logs & Health

```bash
# Check Django logs
tail -f ~/logs/v4/django.log

# Check web server logs
tail -f ~/logs/v4/passenger.log

# Check database connection
cd ~/burn-v4-api/backend
source ~/burn-v4-api/venv/bin/activate
python manage.py dbshell
# Type: SELECT 1;
# Should return: 1
```

---

## 🎉 STEP 15: Go Live!

**When ready to make V4 the primary application:**

1. **Update DNS (if needed)** - Point www.burncomputers.co.za to your server
2. **Verify SSL** - HTTPS should work automatically
3. **Update staff** - Inform users the new system is live
4. **Monitor logs** - Watch for errors for 24 hours
5. **Keep V3 accessible** - At `/v3/` for reference/data export

---

## 🆘 Troubleshooting

### Issue: 502 Bad Gateway
**Solution:** Check if Passenger/gunicorn is running
```bash
ps aux | grep gunicorn
ps aux | grep passenger
```

### Issue: Database connection error
**Solution:** Verify credentials
```bash
mysql -h 102.222.124.14 -u burncisn_burnv4 -p burncisn_Burn_Portal_V4 -e "SELECT 1;"
```

### Issue: CORS errors in browser console
**Solution:** Check .env CORS_ALLOWED_ORIGINS matches your domain
```bash
grep CORS ~/burn-v4-api/backend/.env
```

### Issue: Static files 404
**Solution:** Collect static files again
```bash
cd ~/burn-v4-api/backend
python manage.py collectstatic --noinput --clear
```

### Issue: Frontend 404 on routes
**Solution:** Verify .htaccess is in place
```bash
cat ~/public_html/.htaccess | head -5
```

---

## 📞 Support Contact

If issues occur:
1. Check logs: `tail -f ~/logs/v4/django.log`
2. Test database: `mysql -h 102.222.124.14 -u burncisn_burnv4 -p`
3. Verify .env configuration: `cat ~/burn-v4-api/backend/.env`
4. Check Passenger status in cPanel

---

## ✅ Deployment Checklist

- [ ] Step 1: SSH access & directories created
- [ ] Step 2: MySQL database & user created
- [ ] Step 3: V4 code deployed
- [ ] Step 4: .env configured with real passwords
- [ ] Step 5: Python venv created
- [ ] Step 6: Dependencies installed
- [ ] Step 7: Database migrations complete
- [ ] Step 8: Superuser created
- [ ] Step 9: Static files collected
- [ ] Step 10: Frontend built
- [ ] Step 11: Frontend deployed to public_html
- [ ] Step 12: API routing configured (Passenger)
- [ ] Step 13: All tests passing
- [ ] Step 14: Logs verified, no errors
- [ ] Step 15: Go live!

---

**Deployment started:** August 1, 2026  
**Expected completion:** Same day  
**Status:** Ready for manual execution

🚀 **Ready to deploy!**
