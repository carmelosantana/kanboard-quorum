<?php
namespace Kanboard\Plugin\Quorum\Model;

use DateTimeImmutable;
use DateTimeZone;

/** Time arithmetic and ranking that need no database. */
final class Slots
{
    /** Poll lengths in minutes. */
    public const LENGTHS = [15, 30, 45, 60, 90, 120, 180, 240, 480];
    public const DEFAULT_LENGTH = 60;
    public const MAX = 12;
    /** Times one poll may store, counting past and withdrawn ones. */
    public const STORED = 48;
    public const ANSWERS = ['yes', 'maybe', 'no'];

    public static function zone(string $name): DateTimeZone
    {
        try {
            return new DateTimeZone($name !== '' ? $name : 'UTC');
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
    }

    /**
     * Turns submitted date and time rows into sorted UTC timestamps, or null with errors.
     *
     * A row with both fields empty is skipped. Errors are keyed "times" or "time.<row index>".
     *
     * @param list<array{date?:mixed,time?:mixed}> $rows
     * @param list<int> $existing timestamps already on the poll
     */
    public static function parse(mixed $rows, string $zone, int $now, array &$errors, array $existing = [],
        int $min = 1): ?array
    {
        $tz = self::zone($zone);
        $found = [];
        if (!is_array($rows) || count($rows) > 40) {
            $errors['times'] = 'Enter up to '.self::MAX.' times.';
            return null;
        }
        $bad = false;
        foreach (array_values($rows) as $i => $row) {
            $date = is_array($row) && is_string($row['date'] ?? null) ? trim($row['date']) : '';
            $time = is_array($row) && is_string($row['time'] ?? null) ? trim($row['time']) : '';
            if ($date === '' && $time === '') {
                continue;
            }
            $key = 'time.'.$i;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !preg_match('/^\d{2}:\d{2}$/D', $time)) {
                $errors[$key] = 'Enter both a date and a time.';
                $bad = true;
                continue;
            }
            $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, $tz);
            $warnings = DateTimeImmutable::getLastErrors();
            if (!$local || ($warnings && ($warnings['warning_count'] || $warnings['error_count']))) {
                $errors[$key] = 'Enter a real date and time.';
                $bad = true;
                continue;
            }
            if ($local->format('Y-m-d H:i') !== $date.' '.$time) {
                $errors[$key] = 'This time does not exist in '.$tz->getName().' because the clocks change. Pick another.';
                $bad = true;
                continue;
            }
            $ts = $local->getTimestamp();
            // When clocks go back the wall time happens twice; PHP picks the later one, people mean the first.
            foreach ([3600, 1800] as $shift) {
                if ((new DateTimeImmutable('@'.($ts - $shift)))->setTimezone($tz)->format('Y-m-d H:i') === $date.' '.$time) {
                    $ts -= $shift;
                    break;
                }
            }
            if ($ts <= $now) {
                $errors[$key] = 'Pick a time in the future.';
                $bad = true;
            } elseif (in_array($ts, $found, true)) {
                $errors[$key] = 'This time is listed twice.';
                $bad = true;
            } elseif (in_array($ts, $existing, true)) {
                $errors[$key] = 'This time is already on the poll.';
                $bad = true;
            } else {
                $found[] = $ts;
            }
        }
        if (!$bad && (count($found) < $min || count($found) + count($existing) > self::MAX)) {
            $errors['times'] = $min > 0 && !$found
                ? 'Add at least one date and time.'
                : 'A poll can hold up to '.self::MAX.' times.';
        }
        if ($bad || isset($errors['times'])) {
            return null;
        }
        sort($found);
        return $found;
    }

    /**
     * The id of the time most people can make: yes plus maybe, then yes, then earliest. Null when no open time has a
     * yes or maybe.
     *
     * @param list<array{id:int,starts_at:int,yes:int,maybe:int,withdrawn:bool,past:bool}> $options
     */
    public static function best(array $options): ?int
    {
        $best = null;
        foreach ($options as $o) {
            if ($o['withdrawn'] || $o['past'] || $o['yes'] + $o['maybe'] === 0) {
                continue;
            }
            if ($best === null || [$o['yes'] + $o['maybe'], $o['yes'], -$o['starts_at']]
                > [$best['yes'] + $best['maybe'], $best['yes'], -$best['starts_at']]) {
                $best = $o;
            }
        }
        return $best['id'] ?? null;
    }

    public static function iso(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /** "Tue 14 Jan 2031" and "14:00" in a zone. */
    public static function local(int $ts, string $zone, string $timeFormat = 'H:i'): array
    {
        $at = (new DateTimeImmutable('@'.$ts))->setTimezone(self::zone($zone));
        return [$at->format('D j M Y'), $at->format($timeFormat), $at->format('Y-m-d')];
    }

    public static function lengthLabel(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' min';
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        return ($hours === 1 ? '1 hour' : $hours.' hours').($rest ? ' '.$rest.' min' : '');
    }
}
