import { execFileSync, spawnSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const expectedDatabase = 'raporku_v3_browser';
const expectedHost = '127.0.0.1';
const expectedPort = 3306;
const expectedAppPort = 8001;
const publicOnly = process.argv.includes('--public');

function fail(message) {
    console.error(`Browser test preflight stopped: ${message}`);
    process.exit(1);
}

if (process.cwd().toLowerCase() !== root.toLowerCase()) {
    fail('run this command from the siRaport repository root.');
}

const powershell = String.raw`
$ErrorActionPreference = 'Stop'
$listener = Get-NetTCPConnection -State Listen -LocalAddress 127.0.0.1 -LocalPort ${expectedAppPort} | Select-Object -First 1
if ($null -eq $listener) { throw 'Port 8001 is not listening on 127.0.0.1.' }
$processes = @()
$cursor = Get-CimInstance Win32_Process -Filter "ProcessId = $($listener.OwningProcess)"
while ($null -ne $cursor) {
    $processes += [PSCustomObject]@{ PID = [int]$cursor.ProcessId; Path = [string]$cursor.ExecutablePath; CommandLine = [string]$cursor.CommandLine }
    if ($cursor.ParentProcessId -eq 0) { break }
    $cursor = Get-CimInstance Win32_Process -Filter "ProcessId = $($cursor.ParentProcessId)"
}
$app = $processes | Where-Object { $_.CommandLine -match 'Illuminate.Foundation.Console.*resources/server.php' -and $_.CommandLine -match 'D:\\PPL\\siRaport' } | Select-Object -First 1
$serve = $processes | Where-Object { $_.CommandLine -match 'artisan serve.*--port=8001' } | Select-Object -First 1
$databaseOwner = $processes | Where-Object { $_.CommandLine -match '(?i)DB_DATABASE.{0,32}raporku_v3_browser' } | Select-Object -First 1
if ($null -eq $app -or $null -eq $serve) { throw 'Port 8001 does not resolve to the expected Laravel server in D:\PPL\siRaport.' }
if ($null -eq $databaseOwner) { throw 'The 8001 server startup chain does not confirm DB_DATABASE=raporku_v3_browser.' }
[PSCustomObject]@{ Port = ${expectedAppPort}; PID = $listener.OwningProcess; Repository = 'D:\PPL\siRaport'; DatabaseOverrideVerified = $true } | ConvertTo-Json -Compress
`;

let server;
try {
    server = JSON.parse(execFileSync('powershell.exe', ['-NoProfile', '-Command', powershell], { encoding: 'utf8' }).trim());
} catch {
    fail('could not verify the existing port 8001 server process and repository identity.');
}

const response = await fetch(`http://${expectedHost}:${expectedAppPort}/login`, { redirect: 'manual' });
if (response.status !== 200) {
    fail(`the existing login page returned HTTP ${response.status}.`);
}

const tinkerCode = `echo '__RAPORKU_BROWSER_PREFLIGHT__'.json_encode([
    'database' => DB::getDatabaseName(),
    'port' => (int) DB::selectOne('SELECT @@port AS port')->port,
    'version' => (string) DB::selectOne('SELECT VERSION() AS version')->version,
    'admin' => DB::table('users')->where('email', 'v3f-admin@raporku.test')->where('role', 'admin')->exists(),
    'guru' => DB::table('users')->where('email', 'v3f-mapel@raporku.test')->where('role', 'guru')->exists(),
    'students' => DB::table('siswa')->where('nis', 'like', 'V3F-%')->count(),
    'assessments' => DB::table('penilaian')->where('nama', 'like', 'V3F Dropdown %')->count(),
]);`;
const artisan = spawnSync('php', ['artisan', 'tinker', `--execute=${tinkerCode}`], {
    cwd: root,
    encoding: 'utf8',
    env: {
        ...process.env,
        DB_CONNECTION: 'mysql',
        DB_HOST: expectedHost,
        DB_PORT: String(expectedPort),
        DB_DATABASE: expectedDatabase,
        DB_URL: '',
    },
});

if (artisan.status !== 0) {
    fail('Laravel could not read the fixed browser test database.');
}

const identityLine = artisan.stdout.match(/__RAPORKU_BROWSER_PREFLIGHT__(\{[^\r\n]+\})/);
if (!identityLine) {
    fail('database identity response could not be parsed.');
}

const identity = JSON.parse(identityLine[1]);
if (
    identity.database !== expectedDatabase
    || identity.port !== expectedPort
    || !identity.version.startsWith('8.0.43')
    || !identity.admin
    || !identity.guru
    || identity.students < 3
    || identity.assessments < 1
) {
    fail('database identity or required synthetic V3F fixture checks did not match.');
}

console.log(`Preflight PASS: port ${server.Port} PID ${server.PID}, repository verified; MySQL ${identity.version} on ${expectedHost}:${identity.port}, database ${identity.database}; synthetic fixture markers present.`);

if (publicOnly) {
    const childEnvironment = { ...process.env };
    delete childEnvironment.ELECTRON_RUN_AS_NODE;

    const cypress = spawnSync(process.execPath, ['node_modules/cypress/bin/cypress', 'run', '--spec', 'cypress/e2e/public-access.cy.js'], {
        cwd: root,
        encoding: 'utf8',
        env: childEnvironment,
        stdio: 'inherit',
    });

    process.exitCode = cypress.status ?? 1;
}
