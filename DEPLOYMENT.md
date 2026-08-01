# V4 Production Deployment Guide

**Target:** www.burncomputers.co.za  
**Environment:** Production (cPanel shared hosting)  
**Status:** Ready for deployment  

---

## 📋 Pre-Deployment Checklist

- [x] Backend API complete (Django 4.2 + DRF)
- [x] Frontend SPA complete (React 18 + Vite)
- [x] Authentication implemented (Token-based)
- [x] Database schema ready
- [x] Environment variables configured
- [x] HTTPS/SSL ready (existing cert)
- [ ] Database migration (MySQL → PostgreSQL or keep MySQL)
- [ ] Staging deployment test
- [ ] Production secrets configured
- [ ] Backup strategy in place

---

## 🏗️ Architecture for www.burncomputers.co.za

```
burncomputers.co.za (cPanel shared hosting)
├── /public_html/
│   ├── index.html (React SPA)
│   ├── /assets/ (JS/CSS bundles)
│   ├── /static/ (Django static files)
│   └── /api/ (Django API - via Passenger or FastCGI)
├── Database: MySQL 102.222.124.14:3306
└── Email: SMTP configuration
```

---

## 🗄️ Database Setup

**Option A: Keep Existing MySQL (Recommended for quick migration)**
```sql
-- Create V4 database
CREATE DATABASE burncisn_Burn_Portal_V4;
GRANT ALL ON burncisn_Burn_Portal_V4.* TO 'burncisn_burnv4'@'%' IDENTIFIED BY 'NewPassword123!@#';
FLUSH PRIVILEGES;
```

**Option B: PostgreSQL (if available on host)**
- Check cPanel for PostgreSQL availability
- Create new database and user
- Update Django DATABASE settings

---

## 🚀 Deployment Steps

### 1. Backend Deployment

**Via cPanel File Manager or SSH:**

```bash
# SSH into host as burncisn
ssh burncisn@burncomputers.co.za

# Create app directory (parallel to deployment/staff-portal-v3/)
mkdir -p /home/burncisn/burn-v4-api
cd /home/burncisn/burn-v4-api

# Clone or copy V4 backend code
git clone <v4-repo> .
# OR
# Copy backend/ folder

# Create virtual environment
python3 -m venv venv
source venv/bin/activate

# Install dependencies
pip install -r backend/requirements.txt

# Setup database migrations
cd backend
python manage.py migrate

# Create superuser
python manage.py createsuperuser

# Collect static files
python manage.py collectstatic --noinput

# Configure for Passenger (if cPanel supports it)
# OR use gunicorn + nginx (if available)
```

### 2. Frontend Deployment

```bash
# In local development
cd frontend
npm install
npm run build  # Creates dist/ folder

# Upload dist/ contents to /public_html/
# Via SCP, FTP, or cPanel File Manager

# Ensure index.html is served for all routes (SPA routing)
# Create .htaccess in /public_html/:
```

### 3. .htaccess Configuration (Frontend SPA Routing)

```apache
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteBase /
  
  # Don't rewrite if it's a real file or directory
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteCond %{REQUEST_FILENAME} !-d
  
  # Rewrite all other requests to index.html (SPA routing)
  RewriteRule ^ index.html [QSA,L]
</IfModule>
```

### 4. Environment Configuration

**Create `.env` file in backend root:**

```bash
# Django
DEBUG=False
SECRET_KEY=<generate-secure-key>
ALLOWED_HOSTS=www.burncomputers.co.za,burncomputers.co.za,127.0.0.1
CSRF_TRUSTED_ORIGINS=https://www.burncomputers.co.za,https://burncomputers.co.za

# Database (MySQL)
DB_ENGINE=django.db.backends.mysql
DB_NAME=burncisn_Burn_Portal_V4
DB_USER=burncisn_burnv4
DB_PASSWORD=<secure-password>
DB_HOST=102.222.124.14
DB_PORT=3306

# CORS
CORS_ALLOWED_ORIGINS=https://www.burncomputers.co.za,https://burncomputers.co.za

# Email
EMAIL_BACKEND=django.core.mail.backends.smtp.EmailBackend
EMAIL_HOST=mail.burncomputers.co.za
EMAIL_PORT=587
EMAIL_USE_TLS=True
EMAIL_HOST_USER=<email-address>
EMAIL_HOST_PASSWORD=<email-password>

# HTTPS
SECURE_SSL_REDIRECT=True
SESSION_COOKIE_SECURE=True
CSRF_COOKIE_SECURE=True
```

### 5. Update Django Settings for Production

**backend/config/settings.py:**

```python
# Load environment variables
from decouple import config

DEBUG = config('DEBUG', default=False, cast=bool)
SECRET_KEY = config('SECRET_KEY', default='change-me-in-production')
ALLOWED_HOSTS = config('ALLOWED_HOSTS', default='localhost', cast=Csv())
CSRF_TRUSTED_ORIGINS = config('CSRF_TRUSTED_ORIGINS', default='', cast=Csv())

# Database configuration
DATABASES = {
    'default': {
        'ENGINE': config('DB_ENGINE', default='django.db.backends.sqlite3'),
        'NAME': config('DB_NAME', default='db.sqlite3'),
        'USER': config('DB_USER', default=''),
        'PASSWORD': config('DB_PASSWORD', default=''),
        'HOST': config('DB_HOST', default=''),
        'PORT': config('DB_PORT', default='3306'),
    }
}

# HTTPS Security
SECURE_SSL_REDIRECT = config('SECURE_SSL_REDIRECT', default=True, cast=bool)
SESSION_COOKIE_SECURE = config('SESSION_COOKIE_SECURE', default=True, cast=bool)
CSRF_COOKIE_SECURE = config('CSRF_COOKIE_SECURE', default=True, cast=bool)

# Email configuration
EMAIL_BACKEND = config('EMAIL_BACKEND', default='django.core.mail.backends.console.EmailBackend')
EMAIL_HOST = config('EMAIL_HOST', default='')
EMAIL_PORT = config('EMAIL_PORT', default=587, cast=int)
EMAIL_USE_TLS = config('EMAIL_USE_TLS', default=True, cast=bool)
EMAIL_HOST_USER = config('EMAIL_HOST_USER', default='')
EMAIL_HOST_PASSWORD = config('EMAIL_HOST_PASSWORD', default='')
```

### 6. API Routing

**Option A: Passenger (If available in cPanel)**
- cPanel → Setup Python App → Point to backend/config/wsgi.py
- API will be available at configured subdomain

**Option B: Proxy via .htaccess**

Create `/api/.htaccess`:
```apache
<IfModule mod_proxy.c>
  ProxyRequests Off
  ProxyPassReverse / http://localhost:8000/
  ProxyPass / http://localhost:8000/
</IfModule>
```

---

## 🧪 Testing Production Deployment

```bash
# Test API endpoints
curl https://www.burncomputers.co.za/api/v1/auth/login/ \
  -X POST \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"admin"}'

# Test Frontend
curl https://www.burncomputers.co.za/ -I
# Should return 200 with HTML

# Test protected routes
curl https://www.burncomputers.co.za/api/v1/jobs/ \
  -H "Authorization: Token <token-from-login>"
# Should return 200 with jobs list
```

---

## 📊 Monitoring & Maintenance

**Error Logs:**
- Django logs: `/home/burncisn/burn-v4-api/logs/v4.log`
- Web server logs: cPanel → Metrics → Raw Access Logs

**Database Backups:**
- cPanel → Backups → MySQL Backup
- Schedule daily via cron

**SSL Certificate:**
- Already configured (Let's Encrypt)
- Auto-renewal via cPanel

---

## 🔄 Migration from V3 to V4

### Timeline:
1. **Week 1:** Deploy V4 to staging (`v4.burncomputers.co.za`)
2. **Week 2:** Test complete workflow, data import
3. **Week 3:** Cutover (redirect www.burncomputers.co.za → V4)
4. **Keep V3 accessible** at `/v3/` for reference

### Data Migration:
```bash
# Export V3 data
python manage.py dumpdata auth > v3_auth.json
python manage.py dumpdata core > v3_core.json

# Import to V4 (if using same DB format)
python manage.py loaddata v3_auth.json
python manage.py loaddata v3_core.json
```

---

## 🆘 Troubleshooting

| Issue | Solution |
|-------|----------|
| CORS errors | Check CORS_ALLOWED_ORIGINS in .env |
| 502 Bad Gateway | Check if Passenger/gunicorn is running |
| 404 on /api/ routes | Verify .htaccess proxy rules |
| Database connection error | Check DB credentials in .env |
| Static files 404 | Run `collectstatic` and check STATIC_ROOT |

---

## 📞 Support

For questions or issues:
1. Check Django error logs
2. Review .env configuration
3. Verify database connectivity
4. Test API with curl/Postman
5. Check cPanel file permissions

---

**Deployment Date:** TBD  
**Status:** Ready to Deploy  
**Version:** 1.0
