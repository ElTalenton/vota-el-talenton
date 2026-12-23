<?php

use Symfony\Component\Process\Process;

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $environment
 */
function runSprint2LoadScript(array $arguments = [], array $environment = []): Process
{
    $projectRoot = dirname(__DIR__, 3);
    $process = new Process(
        [PHP_BINARY, $projectRoot.'/tests/Load/sprint2-local-load.php', ...$arguments],
        $projectRoot,
        [
            'PATH' => (string) getenv('PATH'),
            'APP_ENV' => 'testing',
            ...$environment,
        ],
    );
    $process->setTimeout(10);
    $process->run();

    return $process;
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $environment
 */
function runSprint2LoadWrapper(array $arguments = [], array $environment = [], ?string $projectRoot = null): Process
{
    $projectRoot ??= dirname(__DIR__, 3);
    $process = new Process(
        ['bash', $projectRoot.'/tests/Load/run-sprint2-local-load.sh', ...$arguments],
        $projectRoot,
        [
            'PATH' => (string) getenv('PATH'),
            ...$environment,
        ],
    );
    $process->setTimeout(10);
    $process->run();

    return $process;
}

/** @return array{bin: string, log: string, root: string} */
function makeSprint2LoadWrapperFakeCommands(): array
{
    $root = sys_get_temp_dir().'/el-talenton-load-wrapper-test-'.bin2hex(random_bytes(8));
    $bin = $root.'/bin';
    $log = $root.'/commands.log';
    mkdir($bin, 0700, true);

    $databaseClientCommand = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

"$(dirname "$0")/assert-pg-guards"

printf '%s\t%s' "${0##*/}" "$*" >> "$LOAD_WRAPPER_FAKE_LOG"

while IFS= read -r task6_fake_environment_line; do
    case "$task6_fake_environment_line" in
        DB_PASSWORD=*|DB_URL=*|PG*=*)
            printf '\t%s' "$task6_fake_environment_line" >> "$LOAD_WRAPPER_FAKE_LOG"
            ;;
    esac
done < <(/usr/bin/env | LC_ALL=C /usr/bin/sort)

printf '\n' >> "$LOAD_WRAPPER_FAKE_LOG"
BASH;

    $commands = [
        'assert-pg-guards' => <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

task6_fake_mode() {
    stat -f '%Lp' "$1" 2>/dev/null || stat -c '%a' "$1"
}

for task6_fake_guard_file in "${PGPASSFILE:-}" "${PGSERVICEFILE:-}"; do
    [[ -n "$task6_fake_guard_file" ]] || exit 91
    [[ -f "$task6_fake_guard_file" ]] || exit 92
    [[ ! -s "$task6_fake_guard_file" ]] || exit 93
    [[ "$(task6_fake_mode "$task6_fake_guard_file")" == '600' ]] || exit 94
done
BASH,
        'php' => <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

if [[ "${1:-}" == '-r' ]]; then
    case "${2:-}" in
        *'bin2hex(random_bytes(4))'*) printf 'abcdef12' ;;
        *'base64_encode(random_bytes(32))'*) printf 'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=' ;;
        *'bin2hex(random_bytes(32))'*) printf 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' ;;
    esac

    exit 0
fi

"$(dirname "$0")/assert-pg-guards"

printf 'php\t%s' "$*" >> "$LOAD_WRAPPER_FAKE_LOG"

while IFS= read -r task6_fake_environment_line; do
    case "$task6_fake_environment_line" in
        DB_PASSWORD=*|DB_URL=*|PG*=*)
            printf '\t%s' "$task6_fake_environment_line" >> "$LOAD_WRAPPER_FAKE_LOG"
            ;;
    esac
done < <(/usr/bin/env | LC_ALL=C /usr/bin/sort)

printf '\n' >> "$LOAD_WRAPPER_FAKE_LOG"

if [[ "$*" == *'sprint2-local-load.php --preflight'* && "${LOAD_WRAPPER_FAKE_PREFLIGHT_FAIL:-0}" == '1' ]]; then
    exit 64
fi

if [[ "$*" == *'sprint2-local-load.php --execute'* ]]; then
    printf '{"mode":"execute"}\n'
fi
BASH,
        'pg_isready' => $databaseClientCommand,
        'createdb' => $databaseClientCommand,
        'dropdb' => $databaseClientCommand,
    ];

    foreach ($commands as $name => $contents) {
        $path = $bin.'/'.$name;
        file_put_contents($path, $contents);
        chmod($path, 0700);
    }

    return compact('bin', 'log', 'root');
}

/** @param array{bin: string, log: string, root: string} $fake */
function removeSprint2LoadWrapperFakeCommands(array $fake): void
{
    if (! str_starts_with($fake['root'], sys_get_temp_dir().'/el-talenton-load-wrapper-test-')) {
        throw new RuntimeException('Refusing to remove an unexpected load wrapper fixture path.');
    }

    foreach (['assert-pg-guards', 'php', 'pg_isready', 'createdb', 'dropdb'] as $command) {
        unlink($fake['bin'].'/'.$command);
    }

    if (is_file($fake['log'])) {
        unlink($fake['log']);
    }

    rmdir($fake['bin']);
    rmdir($fake['root']);
}

function makeSprint2LoadWrapperFakeProject(bool $withCanonicalConfigCache = false): string
{
    $sourceRoot = dirname(__DIR__, 3);
    $projectRoot = sys_get_temp_dir().'/el-talenton-load-wrapper-project-'.bin2hex(random_bytes(8));
    $scriptDirectory = $projectRoot.'/tests/Load';
    $cacheDirectory = $projectRoot.'/bootstrap/cache';
    mkdir($scriptDirectory, 0700, true);
    mkdir($cacheDirectory, 0700, true);
    copy($sourceRoot.'/tests/Load/run-sprint2-local-load.sh', $scriptDirectory.'/run-sprint2-local-load.sh');
    file_put_contents($scriptDirectory.'/sprint2-local-load.php', '<?php');

    if ($withCanonicalConfigCache) {
        file_put_contents($cacheDirectory.'/config.php', '<?php return [];');
    }

    return $projectRoot;
}

function removeSprint2LoadWrapperFakeProject(string $projectRoot): void
{
    if (! str_starts_with($projectRoot, sys_get_temp_dir().'/el-talenton-load-wrapper-project-')) {
        throw new RuntimeException('Refusing to remove an unexpected load wrapper project fixture.');
    }

    foreach ([
        $projectRoot.'/bootstrap/cache/config.php',
        $projectRoot.'/tests/Load/run-sprint2-local-load.sh',
        $projectRoot.'/tests/Load/sprint2-local-load.php',
    ] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    rmdir($projectRoot.'/bootstrap/cache');
    rmdir($projectRoot.'/bootstrap');
    rmdir($projectRoot.'/tests/Load');
    rmdir($projectRoot.'/tests');
    rmdir($projectRoot);
}

it('defaults to a small dry-run plan with a deterministic fictitious dataset', function () {
    $process = runSprint2LoadScript();

    expect($process->isSuccessful())->toBeTrue();

    $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($report)
        ->toMatchArray([
            'mode' => 'plan',
            'dry_run' => true,
            'voters' => 9,
            'concurrency' => 1,
            'rate_per_second' => 1,
        ])
        ->and($report['dataset_sha256'] ?? null)->toBeString()->toHaveLength(64)
        ->and($report['dataset_preview'] ?? null)->toBe([
            'voter-0001@example.test',
            'voter-0002@example.test',
            'voter-0003@example.test',
        ]);
});

it('refuses execution outside local or testing without disclosing inherited values', function () {
    $sentinel = 'do-not-print-this-secret';
    $process = runSprint2LoadScript(['--execute'], [
        'APP_ENV' => 'production',
        'DB_PASSWORD' => $sentinel,
        'VOTING_LOAD_CONFIRM' => 'task6-disposable',
    ]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('Refusing load execution: APP_ENV must be local or testing.')
        ->and($process->getErrorOutput())->not->toContain($sentinel)
        ->and($process->getOutput())->not->toContain($sentinel);
});

it('treats preflight as execution and rejects an unsafe environment', function () {
    $process = runSprint2LoadScript(['--preflight'], [
        'APP_ENV' => 'production',
    ]);

    expect($process->getExitCode())->toBe(64)
        ->and($process->getErrorOutput())->toContain('Refusing load execution: APP_ENV must be local or testing.')
        ->and($process->getOutput())->toBe('');
});

it('refuses execution against a host other than the local postgres socket', function () {
    $process = runSprint2LoadScript(['--execute'], [
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => 'db.example.test',
        'DB_PORT' => '5432',
        'DB_DATABASE' => 'el_talenton_task6_20260814T120000Z_123_abcdef12',
        'DB_USERNAME' => 'local-user',
        'VOTING_LOAD_CONFIRM' => 'task6-disposable',
    ]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('Refusing load execution: PostgreSQL must use the local /tmp socket.');
});

it('refuses execution against a database without the task-owned prefix', function () {
    $process = runSprint2LoadScript(['--execute'], [
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => '/tmp',
        'DB_PORT' => '5432',
        'DB_DATABASE' => 'el_talenton_local',
        'DB_USERNAME' => 'local-user',
        'VOTING_LOAD_CONFIRM' => 'task6-disposable',
    ]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('Refusing load execution: database is not a Task 6 disposable database.');
});

it('requires ephemeral keys and inert local drivers before booting Laravel', function () {
    $process = runSprint2LoadScript(['--execute'], [
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => '/tmp',
        'DB_PORT' => '5432',
        'DB_DATABASE' => 'el_talenton_task6_20260814T120000Z_123_abcdef12',
        'DB_USERNAME' => 'local-user',
        'CACHE_STORE' => 'database',
        'QUEUE_CONNECTION' => 'sync',
        'SESSION_DRIVER' => 'array',
        'MAIL_MAILER' => 'array',
        'APP_KEY' => '',
        'VOTING_IDENTITY_KEY' => '',
        'VOTING_LOAD_CONFIRM' => 'task6-disposable',
    ]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('Refusing load execution: explicit ephemeral keys are required.');
});

it('rejects load settings above the non-aggressive local ceiling', function () {
    $process = runSprint2LoadScript([], [
        'VOTING_LOAD_VOTERS' => '91',
        'VOTING_LOAD_CONCURRENCY' => '7',
        'VOTING_LOAD_RATE_PER_SECOND' => '3',
    ]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('VOTING_LOAD_VOTERS must be an integer from 1 to 90.');
});

it('keeps the database lifecycle wrapper in dry-run mode by default', function () {
    $process = runSprint2LoadWrapper();

    expect($process->isSuccessful())->toBeTrue();

    $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($report)
        ->toMatchArray(['mode' => 'plan', 'dry_run' => true])
        ->and($process->getErrorOutput())->toBe('');
});

it('rejects the canonical Laravel config cache before the load database lifecycle or Artisan', function () {
    $fake = makeSprint2LoadWrapperFakeCommands();
    $projectRoot = makeSprint2LoadWrapperFakeProject(withCanonicalConfigCache: true);

    try {
        $process = runSprint2LoadWrapper(['--execute'], [
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'LOAD_WRAPPER_FAKE_LOG' => $fake['log'],
        ], $projectRoot);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';

        expect($process->getExitCode())->toBe(64)
            ->and($process->getErrorOutput())->toContain('Refusing local load: Laravel configuration cache must be absent.')
            ->and($log)->toBe('');
    } finally {
        removeSprint2LoadWrapperFakeProject($projectRoot);
        removeSprint2LoadWrapperFakeCommands($fake);
    }
});

it('rejects an inherited existing APP_CONFIG_CACHE before the load database lifecycle or Artisan', function () {
    $fake = makeSprint2LoadWrapperFakeCommands();
    $projectRoot = makeSprint2LoadWrapperFakeProject();
    $inheritedCache = $fake['root'].'/inherited-config.php';
    file_put_contents($inheritedCache, '<?php return [];');

    try {
        $process = runSprint2LoadWrapper(['--execute'], [
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'LOAD_WRAPPER_FAKE_LOG' => $fake['log'],
            'APP_CONFIG_CACHE' => $inheritedCache,
        ], $projectRoot);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';

        expect($process->getExitCode())->toBe(64)
            ->and($process->getErrorOutput())->toContain('Refusing local load: Laravel configuration cache must be absent.')
            ->and($process->getErrorOutput())->not->toContain($inheritedCache)
            ->and($log)->toBe('');
    } finally {
        unlink($inheritedCache);
        removeSprint2LoadWrapperFakeProject($projectRoot);
        removeSprint2LoadWrapperFakeCommands($fake);
    }
});

it('replaces inherited libpq routing with valid local-only values before the database lifecycle', function () {
    $fake = makeSprint2LoadWrapperFakeCommands();
    $projectRoot = makeSprint2LoadWrapperFakeProject();
    $inheritedDatabaseEnvironment = [
        'PGDATABASE' => 'inherited-database-sentinel',
        'PGHOST' => 'inherited-host-sentinel',
        'PGHOSTADDR' => '127.0.0.99',
        'PGPORT' => '6543',
        'PGUSER' => 'inherited-user-sentinel',
        'PGPASSWORD' => 'inherited-password-sentinel',
        'PGPASSFILE' => '/inherited/passfile-sentinel',
        'PGSERVICE' => 'inherited-service-sentinel',
        'PGSERVICEFILE' => '/inherited/service-file-sentinel',
        'PGSYSCONFDIR' => '/inherited/system-config-sentinel',
        'PGCHANNELBINDING' => 'inherited-channel-binding-sentinel',
        'PGREQUIREAUTH' => 'inherited-require-auth-sentinel',
        'PGREQUIREPEER' => 'inherited-peer-sentinel',
        'PGSSLMODE' => 'inherited-ssl-mode-sentinel',
        'PGSSLNEGOTIATION' => 'inherited-ssl-negotiation-sentinel',
        'PGSSLCERT' => '/inherited/client-cert-sentinel',
        'PGSSLKEY' => '/inherited/client-key-sentinel',
        'PGSSLROOTCERT' => '/inherited/root-cert-sentinel',
        'PGSSLCRL' => '/inherited/crl-sentinel',
        'PGSSLCRLDIR' => '/inherited/crl-dir-sentinel',
        'PGSSLCERTMODE' => 'inherited-cert-mode-sentinel',
        'PGSSLSNI' => 'inherited-sni-sentinel',
        'PGSSLMINPROTOCOLVERSION' => 'inherited-min-protocol-sentinel',
        'PGSSLMAXPROTOCOLVERSION' => 'inherited-max-protocol-sentinel',
        'PGREQUIRESSL' => 'inherited-require-ssl-sentinel',
        'PGSSLCOMPRESSION' => 'inherited-ssl-compression-sentinel',
        'PGGSSENCMODE' => 'inherited-gss-enc-mode-sentinel',
        'PGKRBSRVNAME' => 'inherited-kerberos-service-sentinel',
        'PGGSSLIB' => 'inherited-gss-lib-sentinel',
        'PGGSSDELEGATION' => 'inherited-gss-delegation-sentinel',
        'PGTARGETSESSIONATTRS' => 'inherited-target-session-sentinel',
        'PGLOADBALANCEHOSTS' => 'inherited-load-balance-sentinel',
    ];

    try {
        $process = runSprint2LoadWrapper(['--execute'], [
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'LOAD_WRAPPER_FAKE_LOG' => $fake['log'],
            ...$inheritedDatabaseEnvironment,
        ], $projectRoot);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';

        expect($process->isSuccessful())->toBeTrue();

        foreach ($inheritedDatabaseEnvironment as $inheritedValue) {
            expect($log)->not->toContain($inheritedValue);
        }

        foreach (['pg_isready', 'createdb', 'dropdb'] as $databaseCommand) {
            $commandLine = collect(explode("\n", (string) $log))
                ->first(fn (string $line): bool => str_starts_with($line, $databaseCommand."\t"));

            expect($commandLine)->toBeString();

            if (! is_string($commandLine)) {
                throw new RuntimeException("Missing fake {$databaseCommand} invocation.");
            }

            expect($commandLine)
                ->toMatch('/\tPGPASSFILE=[^\t]*el-talenton-task6-pgconfig\.[A-Za-z0-9]+/')
                ->toMatch('/\tPGSERVICEFILE=[^\t]*el-talenton-task6-pgconfig\.[A-Za-z0-9]+/')
                ->not->toContain("\tPGPASSWORD=")
                ->not->toContain("\tPGSERVICE=");
        }

        preg_match('/PGPASSFILE=([^\t\n]+)/', (string) $log, $passfileMatch);
        preg_match('/PGSERVICEFILE=([^\t\n]+)/', (string) $log, $servicefileMatch);

        expect($servicefileMatch[1] ?? null)->toBe($passfileMatch[1] ?? null)
            ->and(file_exists($passfileMatch[1] ?? ''))->toBeFalse();

        $phpCommandLines = collect(explode("\n", (string) $log))
            ->filter(fn (string $line): bool => str_starts_with($line, "php\t"));

        expect($phpCommandLines)->toHaveCount(3);

        foreach ($phpCommandLines as $phpCommandLine) {
            expect($phpCommandLine)
                ->toContain("\tDB_PASSWORD=")
                ->toContain("\tDB_URL=")
                ->toContain("\tPGDATABASE=el_talenton_task6_")
                ->toContain("\tPGHOST=/tmp")
                ->toContain("\tPGHOSTADDR=")
                ->toContain("\tPGPORT=5432")
                ->toContain("\tPGPASSWORD=")
                ->toContain("\tPGSSLMODE=disable")
                ->toMatch('/\tPGPASSFILE=[^\t]*el-talenton-task6-pgconfig\.[A-Za-z0-9]+/')
                ->toMatch('/\tPGSERVICEFILE=[^\t]*el-talenton-task6-pgconfig\.[A-Za-z0-9]+/')
                ->not->toContain("\tPGSERVICE=")
                ->not->toContain("\tPGSYSCONFDIR=");
        }
    } finally {
        removeSprint2LoadWrapperFakeProject($projectRoot);
        removeSprint2LoadWrapperFakeCommands($fake);
    }
});

it('preflights the effective runtime before Artisan migration', function () {
    $fake = makeSprint2LoadWrapperFakeCommands();
    $projectRoot = makeSprint2LoadWrapperFakeProject();

    try {
        $process = runSprint2LoadWrapper(['--execute'], [
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'LOAD_WRAPPER_FAKE_LOG' => $fake['log'],
            'LOAD_WRAPPER_FAKE_PREFLIGHT_FAIL' => '1',
        ], $projectRoot);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';

        expect($process->getExitCode())->toBe(64)
            ->and($log)->toContain('sprint2-local-load.php --preflight')
            ->and($log)->not->toContain('artisan migrate')
            ->and($log)->toContain("dropdb\t");
    } finally {
        removeSprint2LoadWrapperFakeProject($projectRoot);
        removeSprint2LoadWrapperFakeCommands($fake);
    }
});

it('passes empty database url and password variables so Dotenv cannot redirect Artisan', function () {
    $fake = makeSprint2LoadWrapperFakeCommands();
    $projectRoot = makeSprint2LoadWrapperFakeProject();
    $sentinel = 'postgresql://foreign-user:foreign-pass@foreign.example.test/foreign_database';

    try {
        $process = runSprint2LoadWrapper(['--execute'], [
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'LOAD_WRAPPER_FAKE_LOG' => $fake['log'],
            'DB_URL' => $sentinel,
            'DB_PASSWORD' => $sentinel,
            'PGPASSWORD' => $sentinel,
        ], $projectRoot);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';
        $artisanLine = collect(explode("\n", (string) $log))
            ->first(fn (string $line): bool => str_starts_with($line, "php\tartisan migrate"));

        expect($process->isSuccessful())->toBeTrue()
            ->and($artisanLine)->toBeString()
            ->and($log)->not->toContain($sentinel);

        if (! is_string($artisanLine)) {
            throw new RuntimeException('Missing fake Artisan migration invocation.');
        }

        expect($artisanLine)
            ->toContain("\tDB_PASSWORD=")
            ->toContain("\tDB_URL=")
            ->toContain("\tPGPASSWORD=");
    } finally {
        removeSprint2LoadWrapperFakeProject($projectRoot);
        removeSprint2LoadWrapperFakeCommands($fake);
    }
});

it('rejects unknown wrapper modes before any database command', function () {
    $process = runSprint2LoadWrapper(['--remote']);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('Usage: run-sprint2-local-load.sh [--plan|--execute]');
});
