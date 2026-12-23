<?php

use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Results\CalculatePopularVoteResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DB::setDefaultConnection('pgsql');
CarbonImmutable::setTestNow('2026-08-31 18:00:00 UTC');

fwrite(STDOUT, "READY\n");
fflush(STDOUT);

if (trim((string) fgets(STDIN)) !== 'GO') {
    fwrite(STDOUT, "ERROR:barrier\n");
    exit(2);
}

try {
    $result = app(CalculatePopularVoteResult::class)->execute(
        VotingWindow::query()->findOrFail((int) $argv[1]),
        User::query()->findOrFail((int) $argv[2]),
    );
    fwrite(STDOUT, 'RESULT:'.$result->id."\n");
} catch (Throwable) {
    fwrite(STDOUT, "ERROR:worker_failure\n");
    exit(1);
}
