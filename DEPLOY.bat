@echo off
REM V4 ONE-CLICK DEPLOYMENT
REM Double-click this file (or the "Deploy V4" shortcut on the Desktop) to build the
REM frontend and deploy both frontend + backend to Afrihost, straight from live source.
REM (Rewritten 2026-08-09 -- the old version called deploy.ps1, which deployed from a
REM stale .v4-deploy-package staging copy and silently skipped real changes.)

cd /d "%~dp0"

echo ===========================================
echo   V4 DEPLOYMENT
echo ===========================================

echo.
echo [1/3] Building frontend...
cd frontend
call npm run build
if errorlevel 1 (
    echo.
    echo [ERROR] Frontend build failed - aborting deploy.
    pause
    exit /b 1
)
cd ..

echo.
echo [2/3] Deploying backend (backend-php)...
python scripts\_deploy_backend_full.py
if errorlevel 1 (
    echo.
    echo [ERROR] Backend deploy failed.
    pause
    exit /b 1
)

echo.
echo [3/3] Deploying frontend (frontend\dist)...
python scripts\_deploy_frontend2.py
if errorlevel 1 (
    echo.
    echo [ERROR] Frontend deploy failed.
    pause
    exit /b 1
)

echo.
echo ===========================================
echo   DEPLOYMENT COMPLETE
echo ===========================================
echo Live at: https://www.burncomputers.co.za/v4/
echo API at:  https://www.burncomputers.co.za/api/v4/
echo.
pause
