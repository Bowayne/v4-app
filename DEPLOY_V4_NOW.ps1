# V4 AUTOMATED DEPLOYMENT SCRIPT
# Run this to prepare V4 for Afrihost upload
# No dependencies required

Write-Host "========================================" -ForegroundColor Cyan
Write-Host "  V4 DEPLOYMENT PREPARATION" -ForegroundColor Cyan
Write-Host "========================================" -ForegroundColor Cyan
Write-Host ""

$v4Root = Split-Path -Parent $MyInvocation.MyCommand.Path
$deployDir = Join-Path $v4Root ".v4-deploy-package"
$timestamp = Get-Date -Format "yyyyMMdd_HHmmss"

# Step 1: Clean and create deploy directory
Write-Host "[1/5] Creating deployment package..." -ForegroundColor Yellow
if (Test-Path $deployDir) {
    Remove-Item $deployDir -Recurse -Force
}
New-Item -ItemType Directory -Path $deployDir | Out-Null
New-Item -ItemType Directory -Path "$deployDir\api\v4" | Out-Null
New-Item -ItemType Directory -Path "$deployDir\v4" | Out-Null

# Step 2: Copy PHP backend
Write-Host "[2/5] Preparing PHP backend..." -ForegroundColor Yellow
Copy-Item "$v4Root\backend-php\*" "$deployDir\api\v4\" -Recurse
Write-Host "✓ Backend files prepared" -ForegroundColor Green

# Step 3: Build React frontend
Write-Host "[3/5] Building React frontend..." -ForegroundColor Yellow
Push-Location "$v4Root\frontend"
npm run build 2>&1 | Out-Null
Pop-Location

if (Test-Path "$v4Root\frontend\dist") {
    Copy-Item "$v4Root\frontend\dist\*" "$deployDir\v4\" -Recurse
    Write-Host "✓ Frontend built and packaged" -ForegroundColor Green
} else {
    Write-Host "✗ Frontend build failed - check npm errors" -ForegroundColor Red
    exit 1
}

# Step 4: Create deployment info
Write-Host "[4/5] Creating deployment info..." -ForegroundColor Yellow
$info = @{
    "prepared_at" = (Get-Date -Format "o")
    "version" = "v4"
    "components" = @{
        "backend" = "PHP REST API"
        "frontend" = "React 18 TypeScript"
        "database" = "MySQL"
    }
    "upload_instructions" = @{
        "host" = "burncomputers.co.za"
        "username" = "burncisn"
        "backend_path" = "public_html/api/v4/"
        "frontend_path" = "public_html/v4/"
    }
    "database_setup" = "Run database_schema.sql in cPanel phpMyAdmin"
}

$info | ConvertTo-Json | Out-File "$deployDir\DEPLOYMENT_INFO.json"
Write-Host "✓ Deployment info created" -ForegroundColor Green

# Step 5: Create archive
Write-Host "[5/5] Creating ZIP archive..." -ForegroundColor Yellow
$zipName = "v4-deploy-$timestamp.zip"
$zipPath = Join-Path $v4Root $zipName

if (Test-Path $zipPath) { Remove-Item $zipPath }
Compress-Archive -Path $deployDir -DestinationPath $zipPath

$size = [math]::Round((Get-Item $zipPath).Length / 1MB, 2)
Write-Host "✓ Archive created: $zipName ($size MB)" -ForegroundColor Green

Write-Host ""
Write-Host "========================================" -ForegroundColor Cyan
Write-Host "  DEPLOYMENT PACKAGE READY" -ForegroundColor Cyan
Write-Host "========================================" -ForegroundColor Cyan
Write-Host ""
Write-Host "Location: $zipPath" -ForegroundColor White
Write-Host ""
Write-Host "NEXT STEPS:" -ForegroundColor Yellow
Write-Host ""
Write-Host "1. CREATE DATABASE in cPanel:"
Write-Host "   - Database: burncomputers_v4"
Write-Host "   - User: burncomputers_v4_user"
Write-Host "   - Save the password"
Write-Host ""
Write-Host "2. UPLOAD VIA FTP:"
Write-Host "   - Extract $zipName"
Write-Host "   - Upload api/v4/* to public_html/api/v4/"
Write-Host "   - Upload v4/* to public_html/v4/"
Write-Host ""
Write-Host "3. CONFIGURE DATABASE:"
Write-Host "   - Edit: public_html/api/v4/config/database.php"
Write-Host "   - Update password on line 7"
Write-Host ""
Write-Host "4. INITIALIZE DATABASE:"
Write-Host "   - Go to cPanel > phpMyAdmin"
Write-Host "   - Select burncomputers_v4"
Write-Host "   - Paste database_schema.sql contents"
Write-Host "   - Click Go"
Write-Host ""
Write-Host "5. TEST:"
Write-Host "   - Visit: https://www.burncomputers.co.za/v4/"
Write-Host "   - Login: admin / admin123"
Write-Host ""
