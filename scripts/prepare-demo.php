<?php

declare(strict_types=1);

use App\Enums\PopularVoteResultStatus;
use App\Models\PopularVoteResult;
use App\Models\PopularVoteResultEntry;
use App\Models\Project;
use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Results\PublishPopularVoteResult;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__);
$database = getenv('DB_DATABASE') ?: '';
$demoRoot = $root.'/.demo';
$demoPath = realpath($demoRoot);

if (getenv('VOTA_RELEVO_DEMO') !== 'true'
    || $demoPath !== $demoRoot
    || ! preg_match('#^'.preg_quote($demoRoot, '#').'/run\.[a-zA-Z0-9]{6}/vota-demo\.sqlite$#D', $database)
    || realpath($database) !== $database
    || ! is_file($database)
    || filesize($database) !== 0
    || is_link($database)
    || is_file($root.'/.env')
    || is_file($root.'/.env.local')
    || is_file($root.'/bootstrap/cache/config.php')) {
    fwrite(STDERR, "Se requiere un archivo SQLite desechable y vacío, sin entorno heredado.\n");

    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('local')
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== $database
    || (string) config('database.connections.sqlite.url') !== ''
    || config('mail.default') !== 'array'
    || config('mail.mailers.verification.transport') !== 'array') {
    fwrite(STDERR, "La configuración activa no es la de la demo aislada.\n");

    exit(1);
}

if (Artisan::call('migrate', ['--force' => true]) !== 0
    || Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]) !== 0) {
    fwrite(STDERR, Artisan::output());

    exit(1);
}

DB::transaction(function (): void {
    $distribution = [
        'gran-canaria-ruta-sonora' => 60,
        'la-gomera-alisios' => 17,
        'tenerife-pyroscan' => 6,
        'fuerteventura-alisiomed' => 6,
        'lanzarote-islas-infinitas' => 4,
        'la-palma-octava-modular' => 3,
        'el-hierro-mi-campo' => 2,
        'la-graciosa-viva' => 1,
        'repesca-gran-canaria-latido' => 1,
    ];
    $now = CarbonImmutable::now('UTC');
    $window = VotingWindow::query()->where('event_key', config('voting.window.event_key'))->firstOrFail();
    $window->forceFill(['opens_at' => $now->subHours(2), 'closes_at' => $now->subHour()])->save();
    $actor = User::factory()->create([
        'name' => 'Actor sintético sin acceso administrativo',
        'email' => 'fixture@example.test',
        'password' => bin2hex(random_bytes(32)),
        'is_admin' => false,
    ]);
    $projects = Project::query()->whereIn('slug', array_keys($distribution))->get()->keyBy('slug');
    if ($projects->count() !== count($distribution)) {
        throw new RuntimeException('Falta una candidatura en la semilla sintética.');
    }

    $result = PopularVoteResult::query()->create([
        'voting_window_id' => $window->id,
        'status' => PopularVoteResultStatus::Decided,
        'winner_project_id' => $projects->get(array_key_first($distribution))->id,
        'total_valid_votes' => array_sum($distribution),
        'window_closed_at' => $window->closes_at,
        'computed_at' => $now,
        'computed_by_user_id' => $actor->id,
        'is_published' => false,
    ]);
    foreach ($distribution as $slug => $count) {
        $project = $projects->get($slug);
        PopularVoteResultEntry::query()->create([
            'popular_vote_result_id' => $result->id,
            'project_id' => $project->id,
            'vote_count' => $count,
            'project_name_snapshot' => $project->project_name,
            'team_name_snapshot' => $project->team_name,
            'island_snapshot' => $project->island,
            'slug_snapshot' => $project->slug,
        ]);
    }
    app(PublishPopularVoteResult::class)->execute($result, $actor);
});

echo "Demostración sintética preparada: 9 candidaturas, voto cerrado y cero votos, verificaciones o mensajes reales.\n";
