# V4 SIMPLIFIED DEPLOYMENT SCRIPT
param(
    [string]$FtpHost = "burncomputers.co.za",
    [string]$FtpUser = "burncisn"
)

Clear-Host
Write-Host "===========================================" -ForegroundColor Cyan
Write-Host "   V4 DEPLOYMENT TO AFRIHOST" -ForegroundColor Cyan
Write-Host "===========================================" -ForegroundColor Cyan

# Get credentials securely
$securePass = Read-Host "Enter Afrihost FTP password" -AsSecureString
$FtpPass = [pscredential]::new('user', $securePass).GetNetworkCredential().Password

Write-Host "`n[INFO] Deployment Instructions:" -ForegroundColor Cyan
Write-Host "`nSince this server uses FTP, please use WinSCP or Filezilla to upload:"
Write-Host "`n1. Download WinSCP from: https://winscp.net/eng/download.php"
Write-Host "`n2. Connect with these credentials:"
Write-Host "   Host: $FtpHost"
Write-Host "   Username: $FtpUser"
Write-Host "   Password: (the one you just entered)"
Write-Host "`n3. Upload these folders:"
Write-Host "   LOCAL: C:\Users\Burn_Computers\OneDrive\ai\projects\v4-app\.v4-deploy-package\api\v4"
Write-Host "   REMOTE: /public_html/api/v4"
Write-Host ""
Write-Host "   LOCAL: C:\Users\Burn_Computers\OneDrive\ai\projects\v4-app\.v4-deploy-package\v4"
Write-Host "   REMOTE: /public_html/v4"
Write-Host "`n4. After upload, test at: https://www.burncomputers.co.za/api/v4/auth/login"
Write-Host "`n[INFO] Waiting for you to complete FTP upload..."
Write-Host "`nPress any key when upload is complete, then I'll test the deployment..."
$null = $Host.UI.RawUI.ReadKey("NoEcho,IncludeKeyDown")

Write-Host "`n>>> Testing API..."
try {
    $response = Invoke-WebRequest -Uri "https://www.burncomputers.co.za/api/v4/auth/login" -Method POST `
        -Headers @{"Content-Type"="application/json"} `
        -Body '{"username":"admin","password":"admin123"}' `
        -ErrorAction Stop
    Write-Host "[OK] API is responding!" -ForegroundColor Green
    Write-Host $response.Content
}
catch {
    Write-Host "[WARNING] API test failed. Check FTP upload and database configuration." -ForegroundColor Yellow
}

Write-Host "`n[OK] Deployment process complete!"
Write-Host "Visit: https://www.burncomputers.co.za/v4/ to access V4"
