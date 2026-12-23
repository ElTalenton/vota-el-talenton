<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Admin\ArchivedResultsUnavailable;
use App\Voting\Admin\VotingMetricsRepository;
use App\Voting\Verification\SecurityEventRecorder;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class VoteExportController extends Controller
{
    public function __construct(
        private readonly VotingMetricsRepository $metrics,
        private readonly SecurityEventRecorder $events,
    ) {}

    public function __invoke(): StreamedResponse
    {
        Gate::authorize('access-admin');
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $snapshot = $this->metrics->snapshot();
        } catch (ArchivedResultsUnavailable $exception) {
            abort(409, $exception->getMessage());
        }

        if (! config('app.vota_results_read_only')) {
            $window = VotingWindow::query()
                ->whereKey($snapshot->windowId)
                ->where('event_key', (string) config('voting.window.event_key'))
                ->sole();
            $this->events->recordVoteExported($window, $actor->id);
        }
        $rows = [];

        foreach ($snapshot->projects as $project) {
            $rows[] = [
                $this->sanitizeCell($project->projectName),
                (string) $project->validVotes,
                number_format($project->percentageTenths / 10, 1, '.', ''),
                (string) $snapshot->totalValidVotes,
                $snapshot->capturedAtUtc->toIso8601String(),
            ];
        }

        $filename = 'el-talenton-2026-votos-'.$snapshot->capturedAtUtc->format('Ymd\THis\Z').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');

            if ($output === false) {
                throw new RuntimeException('Unable to open CSV output stream.');
            }

            fputcsv($output, ['Candidatura', 'Recuento', 'Porcentaje', 'Total', 'Exportado en UTC'], ',', '"', '', "\n");

            foreach ($rows as $row) {
                fputcsv($output, $row, ',', '"', '', "\n");
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store, max-age=0, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => 'Thu, 01 Jan 1970 00:00:00 GMT',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function sanitizeCell(string $value): string
    {
        $sanitized = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        if (! is_string($sanitized)) {
            $sanitized = '';
        }

        if (preg_match('/^\s*[=+\-@]/u', $sanitized) === 1) {
            return "'".$sanitized;
        }

        return $sanitized;
    }
}
