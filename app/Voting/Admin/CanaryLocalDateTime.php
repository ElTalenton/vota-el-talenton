<?php

namespace App\Voting\Admin;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class CanaryLocalDateTime
{
    public const TIMEZONE = 'Atlantic/Canary';

    public function resolve(string $wallTime): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $wallTime)) {
            throw new InvalidArgumentException('La fecha y hora no tiene el formato requerido.');
        }

        $naive = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $wallTime,
            new DateTimeZone('UTC'),
        );
        $errors = DateTimeImmutable::getLastErrors();

        if (
            ! $naive instanceof DateTimeImmutable
            || $naive->format('Y-m-d\TH:i') !== $wallTime
            || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            throw new InvalidArgumentException('La fecha y hora no tiene el formato requerido.');
        }

        $zone = new DateTimeZone(self::TIMEZONE);
        $naiveTimestamp = $naive->getTimestamp();
        $transitions = $zone->getTransitions($naiveTimestamp - 172800, $naiveTimestamp + 172800);
        $offsets = [];

        foreach ($transitions as $transition) {
            $offsets[(int) $transition['offset']] = true;
        }

        $candidates = [];

        foreach (array_keys($offsets) as $offset) {
            $candidate = CarbonImmutable::createFromTimestampUTC($naiveTimestamp - $offset);

            if ($candidate->setTimezone($zone)->format('Y-m-d\TH:i') === $wallTime) {
                $candidates[$candidate->getTimestamp()] = $candidate;
            }
        }

        if ($candidates === []) {
            throw new InvalidArgumentException('La hora indicada no existe en Canarias por el cambio horario.');
        }

        if (count($candidates) > 1) {
            throw new InvalidArgumentException('La hora indicada es ambigua en Canarias por el cambio horario.');
        }

        return array_values($candidates)[0]->utc();
    }

    public function format(?CarbonInterface $instant): ?string
    {
        return $instant?->setTimezone(self::TIMEZONE)->format('Y-m-d\TH:i');
    }
}
