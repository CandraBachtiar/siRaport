import { spawnSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const roles = ['ADMIN', 'GURU', 'WALI'];
const requiredNames = roles.flatMap((role) => [`CYPRESS_${role}_EMAIL`, `CYPRESS_${role}_PASSWORD`]);
const statePath = resolve(process.env.LOCALAPPDATA ?? '', 'RaporKu', 'R11BrowserTesting', 'account-state.dpapi');
const allowedSpecs = new Set([
    'cypress/e2e/authentication.cy.js',
    'cypress/e2e/guru-workspace.cy.js',
    'cypress/e2e/public-access.cy.js',
    'cypress/e2e/report-workspace.cy.js',
]);
const cypressArguments = process.argv.slice(2);

if (cypressArguments.length > 0) {
    if (cypressArguments.length !== 2 || cypressArguments[0] !== '--spec') {
        console.error('Only a fixed local Cypress --spec selection is supported.');
        process.exit(1);
    }

    const selectedSpecs = cypressArguments[1].split(',');
    if (selectedSpecs.some((spec) => !allowedSpecs.has(spec))) {
        console.error('Cypress spec selection must use the repository R11 spec files.');
        process.exit(1);
    }
}

function restoreAccounts() {
    return spawnSync('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', 'cypress/restore-accounts.ps1'], {
        cwd: root,
        encoding: 'utf8',
        stdio: 'inherit',
    });
}

if (process.cwd().toLowerCase() !== root.toLowerCase()) {
    console.error('Browser suite must run from the siRaport repository root.');
    process.exit(1);
}

let userCredentials;
try {
    userCredentials = JSON.parse(spawnSync('powershell.exe', ['-NoProfile', '-Command', `@{ ${requiredNames.map((name) => `${name}=[Environment]::GetEnvironmentVariable('${name}','User')`).join('; ')} } | ConvertTo-Json -Compress`], {
        cwd: root,
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'ignore'],
    }).stdout.trim());
} catch {
    userCredentials = null;
}

if (!userCredentials || requiredNames.some((name) => !userCredentials[name])) {
    console.error('Browser suite stopped: prepare the three synthetic test accounts first. Credential values are withheld.');
    process.exit(1);
}

const stateCheck = spawnSync('powershell.exe', ['-NoProfile', '-Command', `if (Test-Path -LiteralPath '${statePath.replaceAll("'", "''")}') { exit 0 } else { exit 1 }`], {
    cwd: root,
    stdio: 'ignore',
});
if (stateCheck.status !== 0) {
    console.error('Browser suite stopped: encrypted account recovery state is missing.');
    process.exit(1);
}

const preflight = spawnSync(process.execPath, ['cypress/preflight.js', '--verify'], {
    cwd: root,
    encoding: 'utf8',
    stdio: 'inherit',
});
if (preflight.status !== 0) {
    console.error('Browser suite stopped at database/server preflight; no scenario was run.');
    process.exit(preflight.status ?? 1);
}

let suiteStatus = 1;
try {
    const childEnvironment = { ...process.env };
    for (const name of requiredNames) {
        childEnvironment[name] = userCredentials[name];
    }
    delete childEnvironment.ELECTRON_RUN_AS_NODE;
    const cypress = spawnSync(process.execPath, ['node_modules/cypress/bin/cypress', 'run', ...cypressArguments], {
        cwd: root,
        env: childEnvironment,
        stdio: 'inherit',
    });
    suiteStatus = cypress.status ?? 1;
} finally {
    const restore = restoreAccounts();
    if (restore.status !== 0) {
        console.error('Account restoration failed. Encrypted recovery state was retained if restoration did not verify.');
        suiteStatus = 1;
    }
}

process.exit(suiteStatus);
