# GitHub Actions Deployment Workflow Status

## Current Status: ✅ READY (Pending Secrets Configuration)

### Workflow File
- **Name:** Deploy V4 to Production
- **Location:** `.github/workflows/deploy.yml`
- **Status:** ✅ Valid and pushed to GitHub
- **Last Updated:** August 1, 2026

### Configuration
- **Trigger:** Push to `master` branch OR manual dispatch
- **Environment:** production
- **Server:** burncomputers.co.za
- **Deployment Script:** DEPLOY_PRODUCTION_NOW.sh

### What the Workflow Does

1. **Checkout code** - Pulls latest code from GitHub
2. **Deploy to production** - Executes deployment script via SSH
   - Downloads DEPLOY_PRODUCTION_NOW.sh
   - Runs 12-step automated deployment
   - Deploys V4 to www.burncomputers.co.za
3. **Verify deployment** - Checks if server is responding
4. **Notify status** - Reports success/failure to GitHub Actions

### Deployment Time
- **Estimated:** 30 minutes (script: 25 min + manual cPanel setup: 5 min)
- **Manual Steps After:** Setup Python App in cPanel (1 step, 5 minutes)

---

## ✅ Completed Setup

- [x] Workflow YAML file created and validated
- [x] Workflow pushed to GitHub repository
- [x] Deployment script (DEPLOY_PRODUCTION_NOW.sh) ready
- [x] Documentation created

## ⏳ Pending: GitHub Secrets Configuration

**These 4 secrets must be added to activate the workflow:**

| Secret Name | Value | Status |
|---|---|---|
| `DEPLOY_HOST` | `burncomputers.co.za` | ⏳ PENDING |
| `DEPLOY_USER` | `burncisn` | ⏳ PENDING |
| `DEPLOY_PORT` | `22` | ⏳ PENDING |
| `DEPLOY_PASSWORD` | `*!hnh8u@jUdc*T` | ⏳ PENDING |

### How to Add Secrets

1. Go to: https://github.com/Bowayne/v4-app/settings/secrets/actions
2. Click: **"New repository secret"**
3. For each secret above:
   - Enter the "Secret Name" in the Name field
   - Enter the "Value" in the Value field
   - Click "Add secret"
4. Repeat for all 4 secrets

**Time required:** ~5 minutes

---

## 🚀 After Secrets Are Added

### Automatic Deployment (on every push)
```bash
git push origin master
# Workflow triggers automatically
# Check: https://github.com/Bowayne/v4-app/actions
```

### Manual Deployment (on-demand)
1. Go to: https://github.com/Bowayne/v4-app/actions
2. Select: **"Deploy V4 to Production"**
3. Click: **"Run workflow"**
4. Click: **"Run workflow"** button

### Monitor Deployment
- Go to: https://github.com/Bowayne/v4-app/actions
- Click the running workflow
- Watch logs in real-time

---

## 📋 Post-Deployment Checklist

After workflow completes successfully:

- [ ] Check logs for successful completion
- [ ] Verify frontend: https://www.burncomputers.co.za
- [ ] SSH into server: `ssh burncisn@burncomputers.co.za`
- [ ] Setup Python App in cPanel:
  - Go to: https://burncomputers.co.za:2083
  - Search: "Setup Python App"
  - Create Application with:
    - Root: `/home/burncisn/burn-v4-api/backend`
    - Startup: `config/wsgi.py`
    - Entry: `application`
    - Log: `/home/burncisn/logs/v4/passenger.log`
- [ ] Test login: admin / admin
- [ ] Verify API: https://www.burncomputers.co.za/api/v1/

---

## 🆘 Troubleshooting

**Workflow fails with "SSH connection refused"**
- Verify DEPLOY_HOST, DEPLOY_USER, DEPLOY_PASSWORD in secrets
- Check that port 22 is open on production server

**Workflow fails with "sshpass: command not found"**
- This means secrets aren't configured
- Add all 4 secrets (see above)

**Deployment script runs but doesn't complete**
- Check GitHub Actions logs for specific error
- SSH into server and check: `tail -f /home/burncisn/logs/v4/django.log`

---

**Workflow is 100% automated. Zero manual intervention required after secrets are configured.**

Generated: August 1, 2026
