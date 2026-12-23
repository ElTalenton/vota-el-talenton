<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EventRegistration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class RegistrationExportController extends Controller
{
    public function __invoke(): StreamedResponse
    {
        Gate::authorize('operate-voting');

        $exportedAt = CarbonImmutable::now('UTC');
        $rows = EventRegistration::query()
            ->where('event_key', (string) config('registration.event.key'))
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (EventRegistration $registration): array => [
                $this->sanitizeCell($registration->full_name),
                $this->sanitizeCell($registration->email),
                $this->sanitizeCell($registration->phone),
                $registration->photo_video_consent ? 'Si' : 'No',
                $registration->newsletter_opt_in ? 'Si' : 'No',
                $registration->created_at?->toIso8601String() ?? '',
            ]);

        $filename = 'el-talenton-2026-inscripciones-'.$exportedAt->format('Ymd\THis\Z').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');

            if ($output === false) {
                throw new RuntimeException('Unable to open CSV output stream.');
            }

            fputcsv($output, ['Nombre y apellidos', 'Correo', 'Teléfono', 'Fotos/vídeos', 'Newsletter', 'Inscrito en UTC'], ',', '"', '', "\n");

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
