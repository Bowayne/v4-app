# V4 Deployment - Quick Start Guide

**Estimated time:** 45 minutes  
**Difficulty:** Intermediate (follow all steps carefully)

---

## 🚀 Quick Deploy in 4 Steps

### **Step 1: Download V4 Code**

**Option A: Via Git (if SSH key configured)**
```bash
cd ~
git clone https://github.com/burncomputers/v4-app.git burn-v4-api
```

**Option B: Upload ZIP**
1. Download v4-app as ZIP from GitHub
2. Upload to `/home/burncisn/` via cPanel File Manager
3. Extract to `/home/burncisn/burn-v4-api`

---

### **Step 2: Access cPanel Terminal**

1. Login: https://burncomputers.co.za:2083
2. Username: `burncisn`
3. Password: `*!hnh8u@jUdc*T`
4. Find **"Terminal"** in cPanel (search for it)
5. Click to open terminal

---

### **Step 3: Configure Database & Environment**

**In cPanel Terminal, run:**
```bash
cd ~/burn-v4-api/backend
nano .env.production.template
```

**Replace these values with REAL passwords:**
```
DB_PASSWORD=<YOUR_NEW_MYSQL_PASSWORD>
EMAIL_HOST_PASSWORD=<YOUR_EMAIL_PASSWORD>
SECRET_KEY=<generate-super-long-random-string>
```

**Save:** Press `Ctrl+X`, then `Y`, then `Enter`

**Copy template to .env:**
```bash
cp .env.production.template .env
nano .env
# Paste the values you generated above
```

---

### **Step 4: Run Deployment Script**

```bash
cd ~/burn-v4-api
bash deploy-v4.sh
```

**The script will:**
- ✅ Backup existing installation
- ✅ Install Python dependencies  
- ✅ Setup database
- ✅ Build React frontend
- ✅ Deploy to public_html
- ✅ Run tests

**When prompted:**
> "Have you configured .env with real passwords? (yes/no):"

Type: `yes`

**When prompted:**
> "Have you configured Python App in cPanel? (yes/no):"

Type: `no` for now (we'll do this in Step 5)

---

## 🔗 Step 5: Configure API in cPanel (Manual)

After deployment script completes:

1. Login to cPanel: https://burncomputers.co.za:2083
2. Search for **"Setup Python App"**
3. Click it
4. Click **"Create Application"**
5. Configure:
   - **Python version:** 3.8+ (select latest)
   - **Application root:** `/home/burncisn/burn-v4-api/backend`
   - **Application startup file:** `config/wsgi.py`
   - **Application entry point:** `application`
   - **Passenger log file:** `/home/burncisn/logs/v4/passenger.log`
6. Click **"Create"**

---

## 🧪 Step 6: Test Deployment

**Test API:**
```bash
curl -X POST https://www.burncomputers.co.za/api/v1/auth/login/ \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"admin"}'
```

**Expected response:**
```json
{"token":"abc123...","user":{"id":1,"username":"admin",...}}
```

**Test Frontend:**
Open https://www.burncomputers.co.za in browser
- Should see login page
- Should be able to login with `admin` / `admin`

---

## ✅ Success Checklist

- [ ] Code deployed to ~/burn-v4-api/
- [ ] .env file created with real passwords
- [ ] Database migrations completed
- [ ] Frontend built and in public_html
- [ ] Python App configured in cPanel
- [ ] API responding at /api/v1/auth/login/
- [ ] Frontend loads at https://www.burncomputers.co.za
- [ ] Can login with admin/admin

---

## 🆘 If Something Goes Wrong

**Check logs:**
```bash
tail -f ~/logs/v4/django.log
```

**Common issues:**

| Problem | Solution |
|---------|----------|
| **502 Bad Gateway** | Python App not running. Check cPanel Setup Python App |
| **Database connection error** | Check DB credentials in .env match MySQL user |
| **CORS errors** | Verify CORS_ALLOWED_ORIGINS in .env |
| **Static files 404** | Run `python manage.py collectstatic --noinput` |
| **Frontend 404 on routes** | Check .htaccess in public_html |

---

## 📞 Next Steps

1. **Configure Email** (optional)
   - Update EMAIL_* in .env with actual SMTP
   - Test sending quote/invoice emails

2. **Data Migration from V3** (if needed)
   - Export V3 data
   - Import to V4 database
   - Verify all data migrated

3. **Staff Training**
   - Show team the new UI
   - Explain workflows
   - Practice with test data

4. **Monitor for 24 hours**
   - Watch error logs
   - Test all features
   - Performance check

---

## 📋 Configuration Quick Reference

**Database:**
- Host: `102.222.124.14:3306`
- Database: `burncisn_Burn_Portal_V4`
- User: `burncisn_burnv4`
- Password: (your choice)

**Website:**
- Frontend: https://www.burncomputers.co.za
- API: https://www.burncomputers.co.za/api/v1/
- Admin: https://www.burncomputers.co.za/admin/

**Default User:**
- Username: `admin`
- Password: `admin`

**Logs:**
- Django: `~/logs/v4/django.log`
- Passenger: `~/logs/v4/passenger.log`

---

## 🎉 Deployment Complete!

V4 is now live at **www.burncomputers.co.za** ✅

**Total time:** ~45 minutes  
**Downtime:** ~10 minutes during frontend deployment  
**Rollback:** Restore from `~/backups/v4/public_html_backup_*`

---

**Questions? Check:**
- `DEPLOYMENT_STEPS.md` — Detailed 15-step guide
- `DEPLOYMENT.md` — Architecture & troubleshooting
- `backend/.env.production.template` — Config reference

Enjoy your new V4 system! 🚀
