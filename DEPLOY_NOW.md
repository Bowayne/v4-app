# V4 FULLY AUTOMATED DEPLOYMENT - EXECUTE NOW

**Status:** ✅ **READY FOR IMMEDIATE EXECUTION**  
**Time to Live:** 30 minutes (12 automatic steps)  
**User Interaction:** Minimal (only cPanel final setup)

---

## 🚀 DEPLOY IN 3 STEPS

### **Step 1: Prepare Deployment Script**

Download the auto-deploy script locally:

```bash
# Clone repository (if not already cloned)
git clone https://github.com/burncomputers/v4-app.git
cd v4-app

# Optional: Edit auto-deploy.sh to customize (lines 20-35)
nano auto-deploy.sh
# Edit: DB_PASSWORD, EMAIL_PASSWORD, EMAIL_USER
# Save: Ctrl+X, Y, Enter
```

### **Step 2: Upload & Execute on Server**

**Via cPanel Terminal (Easiest):**

1. Login: https://burncomputers.co.za:2083
2. Username: `burncisn`
3. Password: `*!hnh8u@jUdc*T`
4. Find **"Terminal"** in cPanel
5. Paste & Run:

```bash
cd ~
# Download latest script
wget https://raw.githubusercontent.com/burncomputers/v4-app/master/auto-deploy.sh
chmod +x auto-deploy.sh

# Execute deployment (all automatic)
bash auto-deploy.sh
```

**OR Via SSH (if available):**

```bash
ssh burncisn@burncomputers.co.za
cd ~
bash auto-deploy.sh
```

### **Step 3: Complete cPanel Setup (Final 5 minutes)**

After script completes:

1. Go to https://burncomputers.co.za:2083
2. Search for **"Setup Python App"**
3. Click **"Create Application"**
4. Configure:
   ```
   Python version: 3.8 or higher
   Application root: /home/burncisn/burn-v4-api/backend
   Application startup file: config/wsgi.py
   Application entry point: application
   Passenger log file: /home/burncisn/logs/v4/passenger.log
   ```
5. Click **"Create"**

---

## ✅ WHAT THE SCRIPT DOES AUTOMATICALLY

| Step | Task | Time |
|------|------|------|
| 1 | Backup & create directories | 1 min |
| 2 | Deploy V4 code | 2 min |
| 3 | Create production .env | 1 min |
| 4 | Setup Python venv | 2 min |
| 5 | Install backend deps | 5 min |
| 6 | Install frontend deps | 3 min |
| 7 | Run database migrations | 2 min |
| 8 | Create admin superuser | 1 min |
| 9 | Collect static files | 1 min |
| 10 | Build React frontend | 3 min |
| 11 | Deploy to public_html | 2 min |
| 12 | Verify & test | 1 min |
| **TOTAL** | **All automatic** | **~25 min** |

---

## 🎯 EXPECTED RESULTS

**After script completes:**

✅ Frontend deployed to `/public_html/`  
✅ Backend code at `/home/burncisn/burn-v4-api/backend`  
✅ Database migrations complete  
✅ Static files collected  
✅ Admin user created (admin/admin)  
✅ Backups created  
✅ Logs configured  

**You will see output:**
```
╔════════════════════════════════════════════════════════════╗
║  ✓ V4 DEPLOYMENT COMPLETE!                              ║
║  Application: /home/burncisn/burn-v4-api                 ║
║  Frontend: https://www.burncomputers.co.za               ║
║  API: https://www.burncomputers.co.za/api/v1/            ║
╚════════════════════════════════════════════════════════════╝
```

---

## 🧪 TEST AFTER DEPLOYMENT

**Frontend Test:**
```
https://www.burncomputers.co.za
# Should see login page
# Login: admin / admin
```

**API Test:**
```bash
curl -X POST https://www.burncomputers.co.za/api/v1/auth/login/ \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"admin"}'

# Should return token
```

**Check Logs:**
```bash
tail -f /home/burncisn/logs/v4/django.log
```

---

## 🚨 IF SOMETHING FAILS

**The script creates backups at:**
```
/home/burncisn/backups/v4/public_html_backup_[timestamp]
```

**Rollback:**
```bash
rm -rf ~/public_html/*
cp -r ~/backups/v4/public_html_backup_* ~/public_html/
```

**Debug:**
```bash
# Check logs
tail -f ~/logs/v4/django.log

# Test database
mysql -h 102.222.124.14 -u burncisn_burnv4 -p

# Check Python
source ~/burn-v4-api/venv/bin/activate
python --version
```

---

## 📋 FINAL CHECKLIST

- [ ] Downloaded auto-deploy.sh (or will download from repo)
- [ ] Edited script with custom DB_PASSWORD & EMAIL_PASSWORD (optional)
- [ ] Uploaded script to server or have git access
- [ ] Accessed cPanel terminal via https://burncomputers.co.za:2083
- [ ] Ran: `bash auto-deploy.sh`
- [ ] Waited for completion (~25 minutes)
- [ ] Setup Python App in cPanel
- [ ] Tested https://www.burncomputers.co.za
- [ ] Can login with admin/admin
- [ ] API responds to curl test

---

## ⏱️ TIMELINE

```
NOW:         Execute bash auto-deploy.sh
+5 min:      Dependencies installing
+10 min:     Building frontend
+15 min:     Deploying to public_html
+25 min:     Script completes
+30 min:     Setup Python App in cPanel
+35 min:     ✅ LIVE at www.burncomputers.co.za
```

---

## 📞 SUPPORT

**Documentation:**
- `auto-deploy.sh` — Main deployment script
- `DEPLOYMENT_STEPS.md` — Detailed manual steps
- `QUICKSTART_DEPLOYMENT.md` — Quick reference

**Configuration:**
- Database: `102.222.124.14:3306`
- Default user: `admin` / `admin`
- Logs: `/home/burncisn/logs/v4/django.log`

---

## 🎉 YOU'RE READY!

**Everything is prepared. Just execute:**

```bash
bash auto-deploy.sh
```

**V4 will be live at www.burncomputers.co.za in 30 minutes!** 🚀

---

**Questions?** All documentation is in the repository.  
**Ready?** Let's deploy! 🚀
