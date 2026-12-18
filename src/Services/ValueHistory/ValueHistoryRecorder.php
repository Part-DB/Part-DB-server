<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Services\ValueHistory;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartValueHistoryEntry;
use App\Settings\BehaviorSettings\ValueHistorySettings;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the current values of a part into its value history.
 *
 * The values are written directly into the database (and not via the entity manager), as this happens after the
 * changes of a part were written (and a flush can not be started there), and to keep it fast for bulk updates.
 *
 * For each series, there is at most one entry per day (UTC), which holds the last value of that day:
 *  - Sampled metrics (the stock and the lead time of the suppliers) get an entry for every day they were retrieved.
 *  - The other metrics only get an entry when the value changed, the value is valid until the next entry.
 *  - If a series has no value anymore (e.g. the parameter was deleted), an entry with null is written, which ends it.
 * @see \App\Tests\Services\ValueHistory\ValueHistoryRecorderTest
 */
class ValueHistoryRecorder
{
    /** Values which differ less than this (relatively) are treated as equal */
    private const EPSILON = 1e-9;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ValueHistoryCollector $collector,
        private readonly ValueHistorySettings $settings,
    ) {
    }

    /**
     * Records the current values of the given part. Entries older than the retention time are deleted.
     * @return int The number of written entries
     */
    public function record(Part $part, ?\DateTimeImmutable $now = null): int
    {
        $metrics = $this->collector->getRecordedMetrics();
        if ($metrics === [] || $part->getID() === null) {
            return 0;
        }
        $now ??= new \DateTimeImmutable();

        $latest = $this->fetchLatest($part->getID());
        $written = 0;
        $seen = [];
        foreach ($this->collector->collect($part) as $sample) {
            $seen[$sample->metric->value][$sample->series] = true;
            $written += $this->write($part->getID(), $sample, $latest[$sample->metric->value][$sample->series] ?? null, $now);
        }

        //Series which have no value anymore are ended (only of the metrics which are still recorded)
        foreach ($metrics as $metric) {
            foreach ($latest[$metric->value] ?? [] as $series => $entry) {
                if ($entry['value'] !== null && !isset($seen[$metric->value][$series])) {
                    $written += $this->write($part->getID(),
                        new ValueHistorySample($metric, (string) $series, $entry['label'], null, $entry['unit']), $entry, $now);
                }
            }
        }

        $this->deleteExpired($part->getID(), $now);

        return $written;
    }

    /**
     * Adds a value from the past (e.g. reconstructed from the event log), if there is no entry for that day yet.
     * @param  array<string, true>  $existing  The existing entries of the part, see fetchExistingDays(). The new entry is added.
     * @param  bool  $dry_run  If true, the entry is only added to $existing, but not written
     * @return bool Whether the entry was added
     */
    public function addPastValue(int $part_id, ValueHistorySample $sample, \DateTimeImmutable $observed_at, array &$existing,
        bool $dry_run = false): bool
    {
        $day = PartValueHistoryEntry::dayOf($observed_at);
        $key = self::existingKey($sample->metric->value, $sample->series, $day);
        if (isset($existing[$key])) {
            return false;
        }
        $existing[$key] = true;
        if (!$dry_run) {
            $this->insert($part_id, $sample, $observed_at);
        }

        return true;
    }

    /**
     * Returns the days for which the given part has entries, for addPastValue().
     * @return array<string, true>
     */
    public function fetchExistingDays(int $part_id): array
    {
        $existing = [];
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT metric, series, day FROM '.PartValueHistoryEntry::TABLE.' WHERE part_id = ?', [$part_id]);
        foreach ($rows as $row) {
            $existing[self::existingKey($row['metric'], $row['series'], $this->toDate($row['day']))] = true;
        }

        return $existing;
    }

    private static function existingKey(string $metric, string $series, \DateTimeImmutable $day): string
    {
        return $metric."\n".$series."\n".PartValueHistoryEntry::dayOf($day)->format('Y-m-d');
    }

    /**
     * @param  array{id: int, day: \DateTimeImmutable, value: ?float, label: string, unit: string}|null  $latest
     * @return int 1 if an entry was written, 0 otherwise
     */
    private function write(int $part_id, ValueHistorySample $sample, ?array $latest, \DateTimeImmutable $now): int
    {
        $observed_at = $sample->observed_at ?? $now;
        $day = PartValueHistoryEntry::dayOf($observed_at);

        if ($latest !== null) {
            if ($latest['day'] > $day) {
                //There is already a newer value
                return 0;
            }

            $same = self::equals($latest['value'], $sample->value) && $latest['label'] === $sample->label && $latest['unit'] === $sample->unit;
            if ($latest['day'] == $day) {
                if ($same) {
                    return 0;
                }
                $this->connection()->update(PartValueHistoryEntry::TABLE,
                    ['numeric_value' => $sample->value, 'label' => self::cut($sample->label, 255), 'unit' => self::cut($sample->unit, 64), 'observed_at' => $observed_at],
                    ['id' => $latest['id']],
                    ['numeric_value' => Types::FLOAT, 'observed_at' => Types::DATETIME_IMMUTABLE]);

                return 1;
            }

            //A value which did not change is only recorded again, if it is a snapshot which was retrieved again
            if (!$sample->metric->isSampled() && self::equals($latest['value'], $sample->value)) {
                return 0;
            }
        }

        try {
            $this->insert($part_id, $sample, $observed_at);
        } catch (UniqueConstraintViolationException) {
            //Written at the same time by another request
            return 0;
        }

        return 1;
    }

    private function insert(int $part_id, ValueHistorySample $sample, \DateTimeImmutable $observed_at): void
    {
        $this->connection()->insert(PartValueHistoryEntry::TABLE, [
            'part_id' => $part_id,
            'metric' => $sample->metric->value,
            'series' => self::cut($sample->series, PartValueHistoryEntry::SERIES_MAX_LENGTH),
            'label' => self::cut($sample->label, 255),
            'unit' => self::cut($sample->unit, 64),
            'day' => PartValueHistoryEntry::dayOf($observed_at),
            'numeric_value' => $sample->value,
            'observed_at' => $observed_at,
        ], [
            'part_id' => Types::INTEGER,
            'day' => Types::DATETIME_IMMUTABLE,
            'numeric_value' => Types::FLOAT,
            'observed_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    /**
     * Returns the latest entry of each series of the given part.
     * @return array<string, array<string, array{id: int, day: \DateTimeImmutable, value: ?float, label: string, unit: string}>>
     */
    private function fetchLatest(int $part_id): array
    {
        $table = PartValueHistoryEntry::TABLE;
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT entry.id, entry.metric, entry.series, entry.label, entry.unit, entry.day, entry.numeric_value FROM $table entry"
            ." WHERE entry.part_id = ? AND entry.day = (SELECT MAX(latest.day) FROM $table latest"
            .' WHERE latest.part_id = entry.part_id AND latest.metric = entry.metric AND latest.series = entry.series)',
            [$part_id]);

        $latest = [];
        foreach ($rows as $row) {
            $latest[$row['metric']][$row['series']] = [
                'id' => (int) $row['id'],
                'day' => PartValueHistoryEntry::dayOf($this->toDate($row['day'])),
                'value' => $row['numeric_value'] === null ? null : (float) $row['numeric_value'],
                'label' => (string) $row['label'],
                'unit' => (string) $row['unit'],
            ];
        }

        return $latest;
    }

    private function deleteExpired(int $part_id, \DateTimeImmutable $now): void
    {
        if ($this->settings->retentionDays <= 0) {
            return;
        }

        $this->connection()->executeStatement('DELETE FROM '.PartValueHistoryEntry::TABLE.' WHERE part_id = ? AND day < ?',
            [$part_id, PartValueHistoryEntry::dayOf($now->modify(sprintf('-%d days', $this->settings->retentionDays)))],
            [Types::INTEGER, Types::DATETIME_IMMUTABLE]);
    }

    private function toDate(mixed $value): \DateTimeImmutable
    {
        $date = $this->connection()->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);
        if (!$date instanceof \DateTimeImmutable) {
            throw new \UnexpectedValueException('Invalid date in the value history');
        }

        return $date;
    }

    private static function equals(?float $a, ?float $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return abs($a - $b) <= self::EPSILON * max(1.0, abs($a), abs($b));
    }

    private static function cut(string $text, int $length): string
    {
        return mb_substr($text, 0, $length);
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}
