<?php

use Symfony\Component\Process\Process;

/**
 * @return array{bin: string, log: string, root: string}
 */
function makePostgresGateFakeCommands(): array
{
    $root = sys_get_temp_dir().'/el-talenton-pg-gate-test-'.bin2hex(random_bytes(8));
    $bin = $root.'/bin';
    $log = $root.'/commands.log';
    mkdir($bin, 0700, true);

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

printf 'php' >> "$GATE_FAKE_LOG"
printf '\t%s' "$@" >> "$GATE_FAKE_LOG"
printf '\tDB_URL_SET=%s\tDB_URL_VALUE=%s\tDB_PASSWORD_SET=%s\tDB_PASSWORD_VALUE=%s\tPGPASSWORD_SET=%s\tPGPASSWORD_VALUE=%s' \
    "${DB_URL+x}" "${DB_URL-}" \
    "${DB_PASSWORD+x}" "${DB_PASSWORD-}" \
    "${PGPASSWORD+x}" "${PGPASSWORD-}" >> "$GATE_FAKE_LOG"
printf '\tDB_HOST=%s\tDB_PORT=%s\tDB_DATABASE=%s\tCACHE_STORE=%s\tQUEUE_CONNECTION=%s\tPGPASSFILE=%s\tPGSERVICEFILE=%s\n' \
    "${DB_HOST:-}" "${DB_PORT:-}" "${DB_DATABASE:-}" "${CACHE_STORE:-}" "${QUEUE_CONNECTION:-}" \
    "${PGPASSFILE:-}" "${PGSERVICEFILE:-}" >> "$GATE_FAKE_LOG"

if [[ "$*" == *'artisan test'* ]]; then
    printf 'Tests: 7 passed (31 assertions)\n'
    exit "${GATE_FAKE_TEST_STATUS:-0}"
fi
BASH,
        'pg_isready' => <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail
"$(dirname "$0")/assert-pg-guards"
printf 'pg_isready\t%s\tPGPASSFILE=%s\tPGSERVICEFILE=%s\n' "$*" "${PGPASSFILE:-}" "${PGSERVICEFILE:-}" >> "$GATE_FAKE_LOG"
BASH,
        'createdb' => <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail
"$(dirname "$0")/assert-pg-guards"
printf 'createdb\t%s\tPGPASSFILE=%s\tPGSERVICEFILE=%s\n' "$*" "${PGPASSFILE:-}" "${PGSERVICEFILE:-}" >> "$GATE_FAKE_LOG"
BASH,
        'dropdb' => <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail
"$(dirname "$0")/assert-pg-guards"
printf 'dropdb\t%s\tPGPASSFILE=%s\tPGSERVICEFILE=%s\n' "$*" "${PGPASSFILE:-}" "${PGSERVICEFILE:-}" >> "$GATE_FAKE_LOG"
exit "${GATE_FAKE_DROP_STATUS:-0}"
BASH,
        'psql' => <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail
"$(dirname "$0")/assert-pg-guards"
printf 'psql\t%s\tPGPASSFILE=%s\tPGSERVICEFILE=%s\n' "$*" "${PGPASSFILE:-}" "${PGSERVICEFILE:-}" >> "$GATE_FAKE_LOG"

if [[ "$*" == *'current_database()'* ]]; then
    if [[ -n "${GATE_FAKE_CURRENT_DATABASE:-}" ]]; then
        printf '%s\n' "$GATE_FAKE_CURRENT_DATABASE"
        exit 0
    fi

    for argument in "$@"; do
        if [[ "$argument" == --dbname=* ]]; then
            printf '%s\n' "${argument#--dbname=}"
            exit 0
        fi
    done
fi

if [[ "$*" == *'pg_database'* ]]; then
    printf 'f\n'
fi
BASH,
    ];

    foreach ($commands as $name => $contents) {
        $path = $bin.'/'.$name;
        file_put_contents($path, $contents);
        chmod($path, 0700);
    }

    return compact('bin', 'log', 'root');
}

/** @param array{bin: string, log: string, root: string} $fake */
function removePostgresGateFakeCommands(array $fake): void
{
    if (! str_starts_with($fake['root'], sys_get_temp_dir().'/el-talenton-pg-gate-test-')) {
        throw new RuntimeException('Refusing to remove an unexpected test fixture path.');
    }

    foreach (['assert-pg-guards', 'php', 'pg_isready', 'createdb', 'dropdb', 'psql'] as $command) {
        $path = $fake['bin'].'/'.$command;

        if (is_file($path)) {
            unlink($path);
        }
    }

    if (is_file($fake['log'])) {
        unlink($fake['log']);
    }

    rmdir($fake['bin']);
    rmdir($fake['root']);
}

function makePostgresGateFakeProject(bool $withCanonicalConfigCache = false): string
{
    $sourceRoot = dirname(__DIR__, 3);
    $projectRoot = sys_get_temp_dir().'/el-talenton-pg-gate-project-'.bin2hex(random_bytes(8));
    $scriptDirectory = $projectRoot.'/tests/Integration/Postgres';
    $cacheDirectory = $projectRoot.'/bootstrap/cache';
    mkdir($scriptDirectory, 0700, true);
    mkdir($cacheDirectory, 0700, true);
    copy($sourceRoot.'/tests/Integration/Postgres/run-gate.sh', $scriptDirectory.'/run-gate.sh');

    if ($withCanonicalConfigCache) {
        file_put_contents($cacheDirectory.'/config.php', '<?php return [];');
    }

    return $projectRoot;
}

function removePostgresGateFakeProject(string $projectRoot): void
{
    if (! str_starts_with($projectRoot, sys_get_temp_dir().'/el-talenton-pg-gate-project-')) {
        throw new RuntimeException('Refusing to remove an unexpected PostgreSQL Gate project fixture.');
    }

    foreach ([$projectRoot.'/bootstrap/cache/config.php', $projectRoot.'/tests/Integration/Postgres/run-gate.sh'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    rmdir($projectRoot.'/bootstrap/cache');
    rmdir($projectRoot.'/bootstrap');
    rmdir($projectRoot.'/tests/Integration/Postgres');
    rmdir($projectRoot.'/tests/Integration');
    rmdir($projectRoot.'/tests');
    rmdir($projectRoot);
}

/**
 * @param  array<string, string>  $environment
 */
function runPostgresGate(array $environment = [], array $arguments = [], ?string $projectRoot = null): Process
{
    $projectRoot ??= dirname(__DIR__, 3);
    $process = new Process(
        ['bash', $projectRoot.'/tests/Integration/Postgres/run-gate.sh', ...$arguments],
        $projectRoot,
        $environment,
    );
    $process->setTimeout(15);
    $process->run();

    return $process;
}

it('runs the disposable PostgreSQL lifecycle with secrets removed and exact cleanup', function () {
    $fake = makePostgresGateFakeCommands();

    try {
        $sentinel = 'must-not-leak-from-gate';
        $process = runPostgresGate([
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'GATE_FAKE_LOG' => $fake['log'],
            'DB_URL' => $sentinel,
            'DB_PASSWORD' => $sentinel,
            'PGPASSWORD' => $sentinel,
            'PGPASSFILE' => '/inherited/passfile-sentinel',
            'PGSERVICEFILE' => '/inherited/service-file-sentinel',
        ]);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';
        preg_match('/PGPASSFILE=([^\t\n]+)/', (string) $log, $passfileMatch);
        preg_match('/PGSERVICEFILE=([^\t\n]+)/', (string) $log, $servicefileMatch);

        expect($process->isSuccessful())->toBeTrue()
            ->and($process->getOutput())->toContain('Tests: 7 passed (31 assertions)')
            ->and($process->getOutput().$process->getErrorOutput().$log)->not->toContain($sentinel)
            ->and($log)->toContain("pg_isready\t--host=/tmp --port=5432")
            ->and($log)->toMatch('/createdb\\t.*--host=\\/tmp.*--port=5432.*--no-password.*--template=template0.*el_talenton_task6_/')
            ->and($log)->toContain("php\tartisan\tmigrate\t--database=pgsql\t--force\t--no-interaction")
            ->and($log)->toContain("php\tartisan\ttest\ttests/Integration/Postgres/PostgresGateSchemaTest.php\ttests/Integration/Postgres/RegistrationGateTest.php\ttests/Feature/Voting/VerificationPostgresConcurrencyTest.php\ttests/Feature/Voting/VotePostgresConcurrencyTest.php\ttests/Feature/Voting/PopularVoteResultPostgresConcurrencyTest.php\ttests/Feature/Voting/FinalEventResultTest.php\t--colors=never")
            ->and($log)->toContain("DB_URL_SET=x\tDB_URL_VALUE=\tDB_PASSWORD_SET=x\tDB_PASSWORD_VALUE=\tPGPASSWORD_SET=x\tPGPASSWORD_VALUE=")
            ->and($log)->toContain("DB_HOST=/tmp\tDB_PORT=5432\tDB_DATABASE=el_talenton_task6_")
            ->and($passfileMatch[1] ?? null)->toMatch('/el-talenton-task6-pgconfig\.[A-Za-z0-9]+$/')
            ->and($servicefileMatch[1] ?? null)->toBe($passfileMatch[1] ?? null)
            ->and(file_exists($passfileMatch[1] ?? ''))->toBeFalse()
            ->and(substr_count($log, "\tPGPASSFILE="))->toBeGreaterThanOrEqual(8)
            ->and(substr_count($log, "\tPGSERVICEFILE="))->toBeGreaterThanOrEqual(8)
            ->and($log)->toMatch('/dropdb\\t.*--host=\\/tmp.*--port=5432.*--no-password.*--force.*el_talenton_task6_/')
            ->and(substr_count($log, "dropdb\t"))->toBe(1)
            ->and($log)->not->toContain('\\l');
    } finally {
        removePostgresGateFakeCommands($fake);
    }
});

it('rejects the canonical Laravel config cache before touching PostgreSQL or Artisan', function () {
    $fake = makePostgresGateFakeCommands();
    $projectRoot = makePostgresGateFakeProject(withCanonicalConfigCache: true);

    try {
        $process = runPostgresGate([
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'GATE_FAKE_LOG' => $fake['log'],
        ], projectRoot: $projectRoot);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';

        expect($process->getExitCode())->toBe(64)
            ->and($process->getErrorOutput())->toContain('Refusing PostgreSQL Gate: Laravel configuration cache must be absent.')
            ->and($log)->toBe('');
    } finally {
        removePostgresGateFakeProject($projectRoot);
        removePostgresGateFakeCommands($fake);
    }
});

it('rejects an inherited existing APP_CONFIG_CACHE before touching PostgreSQL or Artisan', function () {
    $fake = makePostgresGateFakeCommands();
    $inheritedCache = $fake['root'].'/inherited-config.php';
    file_put_contents($inheritedCache, '<?php return [];');

    try {
        $process = runPostgresGate([
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'GATE_FAKE_LOG' => $fake['log'],
            'APP_CONFIG_CACHE' => $inheritedCache,
        ]);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';

        expect($process->getExitCode())->toBe(64)
            ->and($process->getErrorOutput())->toContain('Refusing PostgreSQL Gate: Laravel configuration cache must be absent.')
            ->and($process->getErrorOutput())->not->toContain($inheritedCache)
            ->and($log)->toBe('');
    } finally {
        unlink($inheritedCache);
        removePostgresGateFakeCommands($fake);
    }
});

it('preserves a failing test status while still cleaning its exact database', function () {
    $fake = makePostgresGateFakeCommands();

    try {
        $process = runPostgresGate([
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'GATE_FAKE_LOG' => $fake['log'],
            'GATE_FAKE_TEST_STATUS' => '23',
            'GATE_FAKE_DROP_STATUS' => '17',
        ]);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';

        expect($process->getExitCode())->toBe(23)
            ->and(substr_count($log, "dropdb\t"))->toBe(1)
            ->and($log)->toMatch('/dropdb\\t.*el_talenton_task6_/');
    } finally {
        removePostgresGateFakeCommands($fake);
    }
});

it('aborts before migrations when PostgreSQL reports a different current database', function () {
    $fake = makePostgresGateFakeCommands();

    try {
        $process = runPostgresGate([
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'GATE_FAKE_LOG' => $fake['log'],
            'GATE_FAKE_CURRENT_DATABASE' => 'foreign_database',
        ]);
        $log = is_file($fake['log']) ? file_get_contents($fake['log']) : '';

        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getErrorOutput())->toContain('Refusing PostgreSQL Gate: connected database does not match the disposable target.')
            ->and($log)->not->toContain("artisan\tmigrate")
            ->and(substr_count($log, "dropdb\t"))->toBe(1);
    } finally {
        removePostgresGateFakeCommands($fake);
    }
});

it('rejects arguments before touching PostgreSQL', function () {
    $fake = makePostgresGateFakeCommands();

    try {
        $process = runPostgresGate([
            'PATH' => $fake['bin'].':'.((string) getenv('PATH')),
            'GATE_FAKE_LOG' => $fake['log'],
        ], ['--remote']);

        expect($process->getExitCode())->toBe(64)
            ->and($process->getErrorOutput())->toContain('Usage: run-gate.sh')
            ->and(file_exists($fake['log']) ? file_get_contents($fake['log']) : '')->toBe('');
    } finally {
        removePostgresGateFakeCommands($fake);
    }
});
