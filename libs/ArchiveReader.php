<?php

declare(strict_types=1);

namespace SAEF\StorageHeater;

use RuntimeException;

/** Read-only adapter. Deliberately contains no archive configuration or correction API. */
final class ArchiveReader
{
    public function __construct(private int $archive, private int $historyStart)
    {
        if ($archive <= 0 || $historyStart <= 0 || !IPS_InstanceExists($archive) || IPS_GetInstance($archive)['ModuleInfo']['ModuleID'] !== '{43192F0B-135B-4CE7-A0A7-1475603F3060}') {
            throw new RuntimeException('Invalid archive configuration.');
        }
    }

    public function hours(int $id, int $from, int $to, bool $counter = false): array
    {
        $this->validate($id, $counter ? 1 : 0);
        if ($from < $this->historyStart || $to <= $from || $to - $from > 48 * 3600 || $to > time()) {
            throw new RuntimeException('Archive window outside approved history.');
        }
        $rows = AC_GetAggregatedValues($this->archive, $id, 0, $from, $to - 1, 49);
        $values = Forecast::hourly($rows, $from, $to);
        if ($counter && min($values) < 0) {
            throw new RuntimeException('Negative counter delta.');
        }
        return $values;
    }

    public static function kilowattDivisor(string $unit): int
    {
        return match ($unit) {
            'W' => 1000,
            'kW' => 1,
            default => throw new RuntimeException('Invalid archive power unit; expected kW or W.'),
        };
    }

    /** Hourly means indexed by timestamp, always in kW. */
    public function powerHours(int $id, int $from, int $to, string $unit): array
    {
        $divisor = self::kilowattDivisor($unit);
        $hours = $this->hours($id, $from, $to);
        return $divisor === 1 ? $hours : array_map(static fn(float $value): float => $value / $divisor, $hours);
    }

    /** Normalize the carry-in and each subsequent sample before freezing powerTail. */
    public function powerChanges(int $id, int $from, int $to, string $unit): array
    {
        $divisor = self::kilowattDivisor($unit);
        $rows = $this->changes($id, $from, $to, true);
        if ($divisor !== 1) {
            foreach ($rows as &$row) {
                $row['Value'] = Forecast::number($row['Value'] ?? null, 'archive power') / $divisor;
            }
            unset($row);
        }
        return $rows;
    }

    public function duty(int $id, int $from, int $to): array
    {
        $this->validate($id, 0);
        if (IPS_GetVariable($id)['VariableType'] !== VARIABLETYPE_BOOLEAN || $from < $this->historyStart || $to > time() || $to <= $from || $to - $from > 48 * 3600) {
            throw new RuntimeException('Invalid boolean archive window.');
        }
        // Read enough predecessors to detect a tie even exactly at the window boundary.
        $seed = AC_GetLoggedValues($this->archive, $id, $this->historyStart, $from, 2);
        if (!is_array($seed) || !is_int($seed[0]['TimeStamp'] ?? null) || $seed[0]['TimeStamp'] > $from) {
            throw new RuntimeException('Missing boolean carry-in.');
        }
        $at = $seed[0]['TimeStamp'];
        if (isset($seed[1]) && $seed[1]['TimeStamp'] === $at) {
            $seed = AC_GetLoggedValues($this->archive, $id, $at, $at, 2000);
            if (
                !is_array($seed) || count($seed) < 2 || count($seed) >= 2000
                || array_unique(array_column($seed, 'TimeStamp')) !== [$at]
            ) {
                throw new RuntimeException('Incomplete boolean carry-in group.');
            }
        } else {
            $seed = [$seed[0]];
        }
        $rows = $to - $from === 1 ? [] : AC_GetLoggedValues($this->archive, $id, $from + 1, $to - 1, 2000);
        if (!is_array($rows) || count($rows) >= 2000) {
            throw new RuntimeException('Incomplete or saturated boolean archive.');
        }
        return Forecast::duty(array_merge($seed, $rows), $from, $to);
    }

    /** Bounded changed-only samples, optionally with one carry-in for state-like sources. */
    public function changes(int $id, int $from, int $to, bool $carry = false): array
    {
        $this->validate($id, 0);
        if ($from < $this->historyStart || $to <= $from || $to - $from > 48 * 3600 || $to > time()) {
            throw new RuntimeException('Invalid raw measurement window.');
        }
        $rows = AC_GetLoggedValues($this->archive, $id, $from, $to, 2000);
        if (!is_array($rows) || count($rows) >= 2000) {
            throw new RuntimeException('Incomplete or saturated measurement archive.');
        }
        if ($carry) {
            $seed = AC_GetLoggedValues($this->archive, $id, $this->historyStart, $from - 1, 1);
            if (!is_array($seed) || count($seed) !== 1) {
                throw new RuntimeException('Missing measurement carry-in.');
            }
            $rows = array_merge($seed, $rows);
        }
        return $rows;
    }

    private function validate(int $id, int $type): void
    {
        if ($id <= 0 || !IPS_VariableExists($id) || !AC_GetLoggingStatus($this->archive, $id) || AC_GetAggregationType($this->archive, $id) !== $type) {
            throw new RuntimeException('Archive source missing or aggregation type incompatible.');
        }
    }
}
