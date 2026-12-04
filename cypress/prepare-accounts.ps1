$ErrorActionPreference = 'Stop'
$repositoryRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$expectedDatabase = 'raporku_v3_browser'
$expectedHost = '127.0.0.1'
$expectedPort = 3306
$expectedAppPort = 8001
$stateDirectory = Join-Path $env:LOCALAPPDATA 'RaporKu\R11BrowserTesting'
$statePath = Join-Path $stateDirectory 'account-state.dpapi'
$credentialNames = @(
    'CYPRESS_ADMIN_EMAIL', 'CYPRESS_ADMIN_PASSWORD',
    'CYPRESS_GURU_EMAIL', 'CYPRESS_GURU_PASSWORD',
    'CYPRESS_WALI_EMAIL', 'CYPRESS_WALI_PASSWORD'
)

if ((Get-Location).Path -ne $repositoryRoot) {
    throw 'Run browser account preparation from the siRaport repository root.'
}

$listener = Get-NetTCPConnection -State Listen -LocalAddress 127.0.0.1 -LocalPort $expectedAppPort -ErrorAction SilentlyContinue | Select-Object -First 1
if ($null -eq $listener) {
    throw 'Account preparation stopped: expected server is not listening on 127.0.0.1:8001.'
}

$processChain = @()
$process = Get-CimInstance Win32_Process -Filter "ProcessId = $($listener.OwningProcess)"
while ($null -ne $process) {
    $processChain += [string]$process.CommandLine
    if ($process.ParentProcessId -eq 0) {
        break
    }
    $process = Get-CimInstance Win32_Process -Filter "ProcessId = $($process.ParentProcessId)"
}

$expectedLaravelServer = $processChain | Where-Object { $_ -match 'Illuminate.Foundation.Console.*resources/server.php' -and $_ -match 'D:\\PPL\\siRaport' }
$expectedServeCommand = $processChain | Where-Object { $_ -match 'artisan serve.*--port=8001' }
$expectedDatabaseOverride = $processChain | Where-Object { $_ -match '(?i)DB_DATABASE.{0,32}raporku_v3_browser' }
if (-not $expectedLaravelServer -or -not $expectedServeCommand -or -not $expectedDatabaseOverride) {
    throw 'Account preparation stopped: port 8001 process chain is not confirmed as this repository with the isolated database.'
}

foreach ($name in $credentialNames) {
    $userValue = [Environment]::GetEnvironmentVariable($name, 'User')
    $processValue = [Environment]::GetEnvironmentVariable($name, 'Process')
    if (-not [string]::IsNullOrWhiteSpace($userValue) -or -not [string]::IsNullOrWhiteSpace($processValue)) {
        throw 'Account preparation stopped: a CYPRESS_* user environment variable already exists. Restore or remove it explicitly first.'
    }
}

if (Test-Path -LiteralPath $statePath) {
    throw 'Account preparation state already exists. Run the documented restore command before preparing again.'
}

$env:DB_CONNECTION = 'mysql'
$env:DB_HOST = $expectedHost
$env:DB_PORT = [string]$expectedPort
$env:DB_DATABASE = $expectedDatabase
$env:DB_URL = ''

$snapshotCode = @'
$identity=DB::selectOne('SELECT DATABASE() AS db, @@port AS port, VERSION() AS version'); if ($identity->db!=='raporku_v3_browser'||(int)$identity->port!==3306||!str_starts_with((string)$identity->version,'8.0.43')||config('database.connections.mysql.host')!=='127.0.0.1') { throw new RuntimeException('Target guard rejected account preparation.'); } $activePeriods=DB::table('tahun_ajaran')->where('aktif',true)->count(); $admin=DB::table('users')->where('email','v3f-admin@raporku.test')->where('role','admin')->first(); $mapel=DB::table('users')->where('email','v3f-mapel@raporku.test')->where('role','guru')->first(); $class=DB::table('kelas')->where('nama','V3F-A')->first(); $waliGuru=$class ? DB::table('guru')->where('id',$class->wali_kelas_id)->first() : null; $wali=$waliGuru ? DB::table('users')->where('id',$waliGuru->user_id)->where('role','guru')->first() : null; if ($activePeriods!==1||$admin===null||$mapel===null||$class===null||$wali===null||count(array_unique([(int)$admin->id,(int)$mapel->id,(int)$wali->id]))!==3||!str_ends_with((string)$wali->email,'@raporku.test')||DB::table('guru')->where('user_id',$mapel->id)->doesntExist()||DB::table('pengampu')->where('guru_id',DB::table('guru')->where('user_id',$mapel->id)->value('id'))->doesntExist()||DB::table('siswa')->where('nis','like','V3F-%')->count()<3||DB::table('penilaian')->where('nama','like','V3F Dropdown %')->doesntExist()) { throw new RuntimeException('Synthetic browser account or fixture preconditions are not satisfied.'); } $waliModel=App\Models\User::query()->findOrFail($wali->id); $hasActiveWaliWorkspace=app(App\Services\HomeroomAuthorizationService::class)->classesForCurrentManagement($waliModel)->contains('id',$class->id); if (!$hasActiveWaliWorkspace) { throw new RuntimeException('The V3F wali account has no active homeroom workspace.'); } $accounts=[['key'=>'ADMIN','id'=>(int)$admin->id,'email'=>$admin->email,'role'=>$admin->role,'old_hash'=>$admin->password],['key'=>'GURU','id'=>(int)$mapel->id,'email'=>$mapel->email,'role'=>$mapel->role,'old_hash'=>$mapel->password],['key'=>'WALI','id'=>(int)$wali->id,'email'=>$wali->email,'role'=>$wali->role,'old_hash'=>$wali->password]]; echo '__R11_ACCOUNT_SNAPSHOT__'.json_encode(['database'=>$identity->db,'host'=>'127.0.0.1','port'=>(int)$identity->port,'version'=>$identity->version,'accounts'=>$accounts]);
'@;
$snapshotCode = $snapshotCode -replace "`r?`n", ' '
$snapshotOutput = & php artisan tinker "--execute=$snapshotCode" 2>&1
if ($LASTEXITCODE -ne 0) {
    throw 'Read-only account and database checks failed. No account password was changed.'
}

$snapshotMatch = [regex]::Match(($snapshotOutput -join "`n"), '__R11_ACCOUNT_SNAPSHOT__(\{[^\r\n]+\})')
if (-not $snapshotMatch.Success) {
    throw 'Could not parse the protected account snapshot. No account password was changed.'
}

$snapshot = $snapshotMatch.Groups[1].Value | ConvertFrom-Json
if ($snapshot.database -ne $expectedDatabase -or $snapshot.host -ne $expectedHost -or [int]$snapshot.port -ne $expectedPort -or -not $snapshot.version.StartsWith('8.0.43')) {
    throw 'Account snapshot target did not match the isolated browser database. No account password was changed.'
}

$credentialValues = @{}
foreach ($account in $snapshot.accounts) {
    $randomBytes = New-Object byte[] 36
    $randomGenerator = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $randomGenerator.GetBytes($randomBytes)
    $randomGenerator.Dispose()
    $password = [Convert]::ToBase64String($randomBytes).TrimEnd('=').Replace('+', '-').Replace('/', '_')
    [Array]::Clear($randomBytes, 0, $randomBytes.Length)
    $credentialValues["CYPRESS_$($account.key)_EMAIL"] = [string]$account.email
    $credentialValues["CYPRESS_$($account.key)_PASSWORD"] = $password
}

$state = [PSCustomObject]@{
    Database = $expectedDatabase
    Host = $expectedHost
    Port = $expectedPort
    Accounts = @($snapshot.accounts | ForEach-Object {
        [PSCustomObject]@{ Key = $_.key; Id = [int]$_.id; Email = [string]$_.email; Role = [string]$_.role; OldHash = [string]$_.old_hash }
    })
}
$stateJson = $state | ConvertTo-Json -Depth 5 -Compress
$stateSecure = ConvertTo-SecureString -String $stateJson -AsPlainText -Force
$encryptedState = ConvertFrom-SecureString -SecureString $stateSecure
New-Item -ItemType Directory -Path $stateDirectory -Force | Out-Null
Set-Content -LiteralPath $statePath -Value $encryptedState -Encoding Ascii -NoNewline

foreach ($name in $credentialNames) {
    [Environment]::SetEnvironmentVariable($name, $credentialValues[$name], 'User')
    Set-Item -Path "Env:$name" -Value $credentialValues[$name]
}

$updateCode = @'
$identity=DB::selectOne('SELECT DATABASE() AS db, @@port AS port, VERSION() AS version'); if ($identity->db!=='raporku_v3_browser'||(int)$identity->port!==3306||!str_starts_with((string)$identity->version,'8.0.43')) { throw new RuntimeException('Target guard rejected account update.'); } $specs=[['ADMIN','admin'],['GURU','guru'],['WALI','guru']]; DB::transaction(function () use ($specs): void { foreach ($specs as [$key,$role]) { $id=(int)getenv('R11_ACCOUNT_'.$key.'_ID'); $email=(string)getenv('CYPRESS_'.$key.'_EMAIL'); $password=(string)getenv('CYPRESS_'.$key.'_PASSWORD'); if ($id<1||$email===''||$password==='') { throw new RuntimeException('Incomplete synthetic account update input.'); } $updated=DB::table('users')->where('id',$id)->where('email',$email)->where('role',$role)->update(['password'=>Hash::make($password)]); if ($updated!==1) { throw new RuntimeException('Synthetic account update did not affect exactly one account.'); } } }); foreach ($specs as [$key,$role]) { $hash=DB::table('users')->where('id',(int)getenv('R11_ACCOUNT_'.$key.'_ID'))->value('password'); if (!Hash::check((string)getenv('CYPRESS_'.$key.'_PASSWORD'),$hash)) { throw new RuntimeException('Synthetic account password verification failed.'); } } echo '__R11_ACCOUNT_UPDATE__'.json_encode(['database'=>DB::getDatabaseName(),'updated'=>3]);
'@;
$updateCode = $updateCode -replace "`r?`n", ' '
foreach ($account in $snapshot.accounts) {
    Set-Item -Path "Env:R11_ACCOUNT_$($account.key)_ID" -Value ([string]$account.id)
}
$updateOutput = & php artisan tinker "--execute=$updateCode" 2>&1
if ($LASTEXITCODE -ne 0 -or -not (($updateOutput -join "`n") -match '__R11_ACCOUNT_UPDATE__')) {
    throw 'Account update did not verify. Encrypted recovery state remains available; run the restore command.'
}

Write-Output 'Synthetic Cypress accounts prepared in raporku_v3_browser. Six environment variables are set locally; values withheld. Original password hashes are encrypted for restoration.'
