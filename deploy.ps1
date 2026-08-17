# V4 ONE-CLICK DEPLOYMENT SCRIPT
# Automates deployment to Afrihost

param(
    [string]$FtpHost = "burncomputers.co.za",
    [string]$FtpUser = "burncisn",
    [string]$FtpPass = "",
    [string]$DbPass = ""
)

function Write-Success { Write-Host "[OK] $args" -ForegroundColor Green }
function Write-ErrorMsg { Write-Host "[ERROR] $args" -ForegroundColor Red }
function Write-Info { Write-Host "[INFO] $args" -ForegroundColor Cyan }
function Write-Step { Write-Host "`n>>> $args" -ForegroundColor Yellow }

Clear-Host
Write-Host "===========================================" -ForegroundColor Cyan
Write-Host "   V4 DEPLOYMENT TO AFRIHOST" -ForegroundColor Cyan
Write-Host "===========================================" -ForegroundColor Cyan
Write-Info "Starting automated deployment..."

$scriptPath = Split-Path -Parent $MyInvocation.MyCommand.Path
$deployPackage = Join-Path $scriptPath ".v4-deploy-package"

if (!(Test-Path $deployPackage)) {
    Write-ErrorMsg "Deployment package not found"
    exit 1
}

Write-Success "Deployment package found"

# Get credentials
Write-Step "STEP 1: FTP Credentials"

if (!$FtpPass) {
    $securePass = Read-Host "Enter Afrihost FTP password" -AsSecureString
    $FtpPass = [pscredential]::new('user', $securePass).GetNetworkCredential().Password
}

if (!$DbPass) {
    $secureDbPass = Read-Host "Enter MySQL password for burncomputers_v4_user" -AsSecureString
    $DbPass = [pscredential]::new('user', $secureDbPass).GetNetworkCredential().Password
}

# Test FTP connection
Write-Step "STEP 2: Connecting to FTP"

$ftpUri = "ftp://$FtpHost/"
$ftpCredentials = New-Object System.Net.NetworkCredential($FtpUser, $FtpPass)

try {
    $ftpRequest = [System.Net.FtpWebRequest]::Create("$ftpUri/public_html/")
    $ftpRequest.Credentials = $ftpCredentials
    $ftpRequest.Method = [System.Net.WebRequestMethods+Ftp]::ListDirectory
    $response = $ftpRequest.GetResponse()
    $response.Close()
    Write-Success "Connected to Afrihost FTP"
}
catch {
    Write-ErrorMsg "FTP connection failed"
    exit 1
}

# Upload backend files
Write-Step "STEP 3: Uploading PHP Backend"

$backendPath = Join-Path $deployPackage "api\v4"
$backendFiles = Get-ChildItem -Path $backendPath -Recurse -File

$uploadCount = 0
foreach ($file in $backendFiles) {
    $relativePath = $file.FullName.Substring($backendPath.Length + 1) -replace '\\', '/'
    $ftpPath = "ftp://$FtpHost/public_html/api/v4/$relativePath"

    try {
        $ftpRequest = [System.Net.FtpWebRequest]::Create($ftpPath)
        $ftpRequest.Credentials = $ftpCredentials
        $ftpRequest.Method = [System.Net.WebRequestMethods+Ftp]::UploadFile
        $ftpRequest.UseBinary = $true

        $fileContent = [System.IO.File]::ReadAllBytes($file.FullName)
        $ftpRequest.ContentLength = $fileContent.Length

        $stream = $ftpRequest.GetRequestStream()
        $stream.Write($fileContent, 0, $fileContent.Length)
        $stream.Close()

        $response = $ftpRequest.GetResponse()
        $response.Close()

        $uploadCount++
        Write-Host "  OK $relativePath" -ForegroundColor Gray
    }
    catch {
        Write-ErrorMsg "Failed to upload $($file.Name)"
    }
}

Write-Success "Backend uploaded ($uploadCount files)"

# Upload frontend files
Write-Step "STEP 4: Uploading React Frontend"

$frontendPath = Join-Path $deployPackage "v4"
$frontendFiles = Get-ChildItem -Path $frontendPath -Recurse -File

$uploadCount = 0
foreach ($file in $frontendFiles) {
    $relativePath = $file.FullName.Substring($frontendPath.Length + 1) -replace '\\', '/'
    $ftpPath = "ftp://$FtpHost/public_html/v4/$relativePath"

    try {
        $ftpRequest = [System.Net.FtpWebRequest]::Create($ftpPath)
        $ftpRequest.Credentials = $ftpCredentials
        $ftpRequest.Method = [System.Net.WebRequestMethods+Ftp]::UploadFile
        $ftpRequest.UseBinary = $true

        $fileContent = [System.IO.File]::ReadAllBytes($file.FullName)
        $ftpRequest.ContentLength = $fileContent.Length

        $stream = $ftpRequest.GetRequestStream()
        $stream.Write($fileContent, 0, $fileContent.Length)
        $stream.Close()

        $response = $ftpRequest.GetResponse()
        $response.Close()

        $uploadCount++
        Write-Host "  OK $relativePath" -ForegroundColor Gray
    }
    catch {
        Write-ErrorMsg "Failed to upload $($file.Name)"
    }
}

Write-Success "Frontend uploaded ($uploadCount files)"

# Update database configuration
Write-Step "STEP 5: Updating Database Configuration"

$dbConfigPath = Join-Path $deployPackage "api\v4\config\database.php"

try {
    $dbConfigContent = Get-Content $dbConfigPath -Raw
    $dbConfigContent = $dbConfigContent -replace "YOUR_PASSWORD_HERE", $DbPass

    $ftpPath = "ftp://$FtpHost/public_html/api/v4/config/database.php"
    $ftpRequest = [System.Net.FtpWebRequest]::Create($ftpPath)
    $ftpRequest.Credentials = $ftpCredentials
    $ftpRequest.Method = [System.Net.WebRequestMethods+Ftp]::UploadFile
    $ftpRequest.UseBinary = $false

    $fileBytes = [System.Text.Encoding]::UTF8.GetBytes($dbConfigContent)
    $ftpRequest.ContentLength = $fileBytes.Length

    $stream = $ftpRequest.GetRequestStream()
    $stream.Write($fileBytes, 0, $fileBytes.Length)
    $stream.Close()

    $response = $ftpRequest.GetResponse()
    $response.Close()

    Write-Success "Database configuration updated"
}
catch {
    Write-ErrorMsg "Failed to update database config"
}

# Manual database step
Write-Step "STEP 6: Database Schema (MANUAL STEP REQUIRED)"
Write-Info "Database files have been uploaded."
Write-Host ""
Write-Host "Now you need to run the database schema in cPanel:" -ForegroundColor White
Write-Host "  1. Go to: https://burncomputers.co.za:2083" -ForegroundColor White
Write-Host "  2. Click: Databases > phpMyAdmin" -ForegroundColor White
Write-Host "  3. Select: burncomputers_v4" -ForegroundColor White
Write-Host "  4. Click: SQL tab" -ForegroundColor White
Write-Host "  5. Open file: database_schema.sql" -ForegroundColor White
Write-Host "  6. Copy and paste contents into SQL editor" -ForegroundColor White
Write-Host "  7. Click: Go" -ForegroundColor White
Write-Host ""
Write-Host "File location: $deployPackage\api\v4\database_schema.sql" -ForegroundColor Yellow
Write-Host ""

$readyToTest = Read-Host "Press Enter after running database schema in cPanel..."

# Test deployment
Write-Step "STEP 7: Testing Deployment"

Write-Host ""
Write-Host "Testing frontend..." -ForegroundColor White
try {
    $response = Invoke-WebRequest -Uri "https://www.burncomputers.co.za/v4/" -TimeoutSec 10 -UseBasicParsing
    if ($response.StatusCode -eq 200) {
        Write-Success "Frontend is accessible"
    }
}
catch {
    Write-ErrorMsg "Frontend not responding yet"
}

Write-Host ""
Write-Host "Testing backend API..." -ForegroundColor White
try {
    $body = @{username="admin"; password="admin123"} | ConvertTo-Json
    $apiResponse = Invoke-WebRequest -Uri "https://www.burncomputers.co.za/api/v4/auth/login" -Method POST -ContentType "application/json" -Body $body -TimeoutSec 10 -UseBasicParsing
    Write-Success "Backend API is accessible"
}
catch {
    Write-Info "Backend API testing (may need database initialization)"
}

# Final summary
Write-Host ""
Write-Host "===========================================" -ForegroundColor Green
Write-Host "   DEPLOYMENT COMPLETE!" -ForegroundColor Green
Write-Host "===========================================" -ForegroundColor Green

Write-Host ""
Write-Host "ACCESS V4:" -ForegroundColor Cyan
Write-Host "  Frontend: https://www.burncomputers.co.za/v4/" -ForegroundColor White
Write-Host "  Login: admin / admin123" -ForegroundColor White
Write-Host ""
Write-Host "NOTES:" -ForegroundColor Cyan
Write-Host "  - V3 continues at: www.burncomputers.co.za" -ForegroundColor White
Write-Host "  - V4 runs separately with its own database" -ForegroundColor White
Write-Host "  - Both run simultaneously" -ForegroundColor White
Write-Host ""

Read-Host "Press Enter to exit"
