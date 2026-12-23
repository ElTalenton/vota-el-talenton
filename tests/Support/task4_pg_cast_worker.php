<?php

use App\Models\VotingWindow;
use App\Voting\Casting\CastVote;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DB::setDefaultConnection('pgsql');
$backendPid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;

fwrite(STDOUT, 'READY:'.$backendPid."\n");
fflush(STDOUT);

try {
    $input = json_decode(trim((string) fgets(STDIN)), true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    fwrite(STDOUT, "ERROR:input\n");
    exit(2);
}

if (trim((string) fgets(STDIN)) !== 'GO') {
    fwrite(STDOUT, "ERROR:barrier\n");
    exit(2);
}

try {
    $window = VotingWindow::query()->findOrFail((int) $input[0]);
    $result = app(CastVote::class)->execute(
        $window,
        (string) $input[1],
        (string) $input[2],
        (string) $input[3],
    );
    fwrite(STDOUT, 'RESULT:'.$result->status->value."\n");
} catch (Throwable) {
    fwrite(STDOUT, "ERROR:worker_failure\n");
    exit(1);
}
