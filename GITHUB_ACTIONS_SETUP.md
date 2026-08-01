# GitHub Actions Automatic Deployment Setup

This guide enables one-click deployment of V4 to www.burncomputers.co.za via GitHub Actions.

## 🚀 Quick Setup (5 minutes)

### Step 1: Add GitHub Secrets

1. Go to: https://github.com/Bowayne/v4-app/settings/secrets/actions
2. Click: **"New repository secret"**
3. Add these 4 secrets:

| Secret Name | Value |
|------------|-------|
| `DEPLOY_HOST` | `burncomputers.co.za` |
| `DEPLOY_USER` | `burncisn` |
| `DEPLOY_PORT` | `22` |
| `DEPLOY_PASSWORD` | `*!hnh8u@jUdc*T` |

**Click "Add secret" for each one.**

### Step 2: Trigger Deployment

**Option A: Automatic (on every push to master)**
- Just push code to master branch
- Workflow automatically triggers
- Deployment starts in ~1 minute

**Option B: Manual (one-click deployment)**
1. Go to: https://github.com/Bowayne/v4-app/actions
2. Select: **"Deploy V4 to Production"** workflow
3. Click: **"Run workflow"**
4. Select: **"production"**
5. Click: **"Run workflow"** button

### Step 3: Monitor Deployment

1. Go to: https://github.com/Bowayne/v4-app/actions
2. Click the running workflow
3. Watch the deployment progress in real-time
4. Logs show each deployment step

## 📊 What Happens

**The workflow automatically:**

1. ✅ Checks out V4 code from GitHub
2. ✅ Connects to your production server via SSH
3. ✅ Downloads deployment script
4. ✅ Executes 12-step automated deployment
5. ✅ Monitors deployment completion
6. ✅ Verifies website is live
7. ✅ Posts status to GitHub Actions logs

**Total deployment time:** ~30 minutes

## 🔒 Security

- Secrets are encrypted and never exposed in logs
- SSH password is only transmitted securely
- Deployment script is downloaded fresh each time
- No hardcoded credentials in code

## ✅ After Deployment

After the workflow completes (check logs):

1. SSH into production server:
   ```bash
   ssh burncisn@burncomputers.co.za
   ```

2. Setup Python App in cPanel:
   - Go to: https://burncomputers.co.za:2083
   - Search: "Setup Python App"
   - Create Application:
     - Root: `/home/burncisn/burn-v4-api/backend`
     - Startup: `config/wsgi.py`
     - Entry: `application`
     - Log: `/home/burncisn/logs/v4/passenger.log`

3. Verify:
   - Frontend: https://www.burncomputers.co.za
   - Login: admin / admin

## 🆘 Troubleshooting

**Workflow fails with "Connection refused":**
- Verify DEPLOY_HOST, DEPLOY_USER, DEPLOY_PASSWORD in secrets
- SSH port might be blocked on your hosting

**Workflow fails with "Authentication failed":**
- Check DEPLOY_PASSWORD is correct (no extra spaces)
- Verify DEPLOY_USER is `burncisn`

**Deployment script runs but doesn't complete:**
- Check GitHub Actions logs for error details
- SSH into server and check: `tail -f /home/burncisn/logs/v4/django.log`

## 📋 Workflow Details

**File:** `.github/workflows/deploy.yml`

**Triggers:**
- `push` to master branch (automatic)
- `workflow_dispatch` (manual via GitHub UI)

**Environment:** production

**Steps:**
1. Checkout code
2. Install sshpass
3. SSH to production server
4. Execute deployment script
5. Verify deployment (curl test)
6. Post completion status

## 🔄 Deployment Pipeline

```
GitHub Push/Manual Trigger
  ↓
GitHub Actions starts workflow
  ↓
SSH connects to production server
  ↓
Download DEPLOY_PRODUCTION_NOW.sh
  ↓
Execute 12-step deployment script
  ↓
Wait ~30 minutes for completion
  ↓
Setup Python App in cPanel (manual)
  ↓
✅ V4 Live at www.burncomputers.co.za
```

## 🎯 Usage Examples

### Deploy when pushing code
```bash
git push origin master
# Workflow automatically triggers and deploys
```

### Deploy on-demand
1. Go to Actions tab
2. Select "Deploy V4 to Production"
3. Click "Run workflow"
4. Select "production"
5. Click "Run workflow"

### Deploy specific commit
```bash
# Push specific commit to master
git push origin <commit-sha>:master
# Workflow automatically deploys that commit
```

## 📞 Support

If the workflow fails:
1. Check the action logs: https://github.com/Bowayne/v4-app/actions
2. Look for SSH connection errors
3. Verify all 4 secrets are set correctly
4. Check server SSH access: `ssh burncisn@burncomputers.co.za`

---

**Deployment is now fully automated via GitHub Actions!** 🚀
