$ErrorActionPreference = 'Stop'
$repositoryRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$expectedDatabase = 'raporku_v3_browser'
$expectedHost = '127.0.0.1'
$expectedPort = 3306
$expectedAppPort = 8001
$statePath = Join-Path (Join-Path $env:LOCALAPPDATA 'RaporKu\R11BrowserTesting') 'account-state.dpapi'
$credentialNames = @(
    'CYPRESS_ADMIN_EMAIL', 'CYPRESS_ADMIN_PASSWORD',
    'CYPRESS_GURU_EMAIL', 'CYPRESS_GURU_PASSWORD',
    'CYPRESS_WALI_EMAIL', 'CYPRESS_WALI_PASSWORD'
)

if (-not (Test-Path -LiteralPath $statePath)) {
    Write-Output 'No R11 account preparation state exists; nothing to restore.'
    return
}

$listener = Get-NetTCPConnection -State Listen -LocalAddress 127.0.0.1 -LocalPort $expectedAppPort -ErrorAction SilentlyContinue | Select-Object -First 1
if ($null -eq $listener) {
    throw 'Account restoration stopped: expected port 8001 server is not listening.'
}
$processChain = @()
$process = Get-CimInstance Win32_Process -Filter "ProcessId = $($listener.OwningProcess)"
while ($null -ne $process) {
    $processChain += [string]$process.CommandLine
    if ($process.ParentProcessId -eq 0) { break }
    $process = Get-CimInstance Win32_Process -Filter "ProcessId = $($process.ParentProcessId)"
}
if (-not ($processChain | Where-Object { $_ -match 'Illuminate.Foundation.Console.*resources/server.php' -and $_ -match 'D:\\PPL\\siRaport' }) -or -not ($processChain | Where-Object { $_ -match 'artisan serve.*--port=8001' }) -or -not ($processChain | Where-Object { $_ -match '(?i)DB_DATABASE.{0,32}raporku_v3_browser' })) {
    throw 'Account restoration stopped: port 8001 repository and database target could not be confirmed.'
}

$encryptedState = Get-Content -LiteralPath $statePath -Raw
$secureState = ConvertTo-SecureString -String $encryptedState
$stateJson = [System.Net.NetworkCredential]::new('', $secureState).Password
$state = $stateJson | ConvertFrom-Json
if ($state.Database -ne $expectedDatabase -or $state.Host -ne $expectedHost -or [int]$state.Port -ne $expectedPort -or $state.Accounts.Count -ne 3) {
    throw 'Encrypted restoration state failed its fixed-target checks. No database change was made.'
}

$env:DB_CONNECTION = 'mysql'
$env:DB_HOST = $expectedHost
$env:DB_PORT = [string]$expectedPort
$env:DB_DATABASE = $expectedDatabase
$env:DB_URL = ''
$env:R11_RESTORE_STATE_JSON = $stateJson
$restoreCode = @'
$identity=DB::selectOne('SELECT DATABASE() AS db, @@port AS port, VERSION() AS version'); if ($identity->db!=='raporku_v3_browser'||(int)$identity->port!==3306||!str_starts_with((string)$identity->version,'8.0.43')) { throw new RuntimeException('Target guard rejected account restoration.'); } $state=json_decode((string)getenv('R11_RESTORE_STATE_JSON'),true,flags:JSON_THROW_ON_ERROR); if (($state['Database']??null)!=='raporku_v3_browser'||($state['Host']??null)!=='127.0.0.1'||(int)($state['Port']??0)!==3306||count($state['Accounts']??[])!==3) { throw new RuntimeException('Restoration state target is invalid.'); } DB::transaction(function () use ($state): void { foreach ($state['Accounts'] as $account) { $updated=DB::table('users')->where('id',(int)$account['Id'])->where('email',(string)$account['Email'])->where('role',(string)$account['Role'])->update(['password'=>(string)$account['OldHash']]); if ($updated!==1) { throw new RuntimeException('Password hash restoration did not affect exactly one synthetic account.'); } } }); echo '__R11_ACCOUNT_RESTORE__'.json_encode(['database'=>DB::getDatabaseName(),'restored'=>3]);
'@;
$restoreCode = $restoreCode -replace "`r?`n", ' '
$restoreOutput = & php artisan tinker "--execute=$restoreCode" 2>&1
if ($LASTEXITCODE -ne 0 -or -not (($restoreOutput -join "`n") -match '__R11_ACCOUNT_RESTORE__')) {
    throw 'Password restoration did not verify. Encrypted state has been retained for another recovery attempt.'
}

foreach ($name in $credentialNames) {
    [Environment]::SetEnvironmentVariable($name, $null, 'User')
    Remove-Item -Path "Env:$name" -ErrorAction SilentlyContinue
}
Remove-Item Env:R11_ACCOUNT_ADMIN_ID,Env:R11_ACCOUNT_GURU_ID,Env:R11_ACCOUNT_WALI_ID,Env:R11_RESTORE_STATE_JSON -ErrorAction SilentlyContinue
Remove-Item -LiteralPath $statePath -Force
Write-Output 'Original synthetic account password hashes restored in raporku_v3_browser; local CYPRESS_* variables and encrypted recovery state removed.'
