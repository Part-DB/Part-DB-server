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
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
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
 *  - The other metrics only get an entry when the value (or its unit or label) changed, the value is valid until the
 *    next entry.
 *  - If a series has no value anymore (e.g. the parameter was deleted), an entry with null is written, which ends it.
 * @see \App\Tests\Services\ValueHistory\ValueHistoryRecorderTest
 */
class ValueHistoryRecorder
{
    /** Values which differ less than this (relatively) are treated as equal */
    private const EPSILON = 1e-9;
    /** The maximum lengths of the label and the unit in the database */
    private const LABEL_MAX_LENGTH = 255;
    private const UNIT_MAX_LENGTH = 64;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ValueHistoryCollector $collector,
        private readonly ValueHistorySettings $settings,
    ) {
    }

    /**
     * Records the current values of the given part. Entries older than the retention time are deleted.
     * The part is locked meanwhile: if two requests change different lots of a part at the same time, the one which
     * records last sees the changes of both of them.
     * @return int The number of written entries
     */
    public function record(Part $part, ?\DateTimeImmutable $now = null): int
    {
        $metrics = $this->collector->getRecordedMetrics();
        if ($metrics === [] || $part->getID() === null) {
            return 0;
        }
        $now ??= new \DateTimeImmutable();

        return $this->connection()->transactional(function () use ($part, $metrics, $now): int {
            if ($this->em->contains($part)) {
                $this->em->lock($part, LockMode::PESSIMISTIC_WRITE);
            }

            return $this->recordLocked($part, $metrics, $now);
        });
    }

    /**
     * @param  ValueHistoryMetric[]  $metrics  The recorded metrics
     */
    private function recordLocked(Part $part, array $metrics, \DateTimeImmutable $now): int
    {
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
     * @param  array{id: int, day: \DateTimeImmutable, observed_at: \DateTimeImmutable, value: ?float, label: string, unit: string}|null  $latest
     * @return int 1 if an entry was written, 0 otherwise
     */
    private function write(int $part_id, ValueHistorySample $sample, ?array $latest, \DateTimeImmutable $now): int
    {
        $observed_at = $sample->observed_at ?? $now;
        $day = PartValueHistoryEntry::dayOf($observed_at);

        if ($latest !== null) {
            //The time is stored without fractions of a second
            if ($latest['day'] > $day || $latest['observed_at']->getTimestamp() > $observed_at->getTimestamp()) {
                //There is already a newer value
                return 0;
            }

            //The label and the unit are stored shortened
            $same = self::equals($latest['value'], $sample->value) && $latest['label'] === self::cut($sample->label, self::LABEL_MAX_LENGTH)
                && $latest['unit'] === self::cut($sample->unit, self::UNIT_MAX_LENGTH);
            if ($latest['day'] == $day) {
                if ($same) {
                    return 0;
                }
                $this->connection()->update(PartValueHistoryEntry::TABLE,
                    ['numeric_value' => $sample->value, 'label' => self::cut($sample->label, self::LABEL_MAX_LENGTH), 'unit' => self::cut($sample->unit, self::UNIT_MAX_LENGTH), 'observed_at' => $observed_at],
                    ['id' => $latest['id']],
                    ['numeric_value' => Types::FLOAT, 'observed_at' => Types::DATETIME_IMMUTABLE]);

                return 1;
            }

            //A value which did not change is only recorded again, if it is a snapshot which was retrieved again
            if (!$sample->metric->isSampled() && $same) {
                return 0;
            }
        }

        try {
            //In an own (nested) transaction, as PostgreSQL does not allow to continue a transaction after an error
            $this->connection()->transactional(fn() => $this->insert($part_id, $sample, $observed_at));
        } catch (UniqueConstraintViolationException) {
            //Written at the same time by the import from the event log, which does not lock the part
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
            'label' => self::cut($sample->label, self::LABEL_MAX_LENGTH),
            'unit' => self::cut($sample->unit, self::UNIT_MAX_LENGTH),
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
     * @return array<string, array<string, array{id: int, day: \DateTimeImmutable, observed_at: \DateTimeImmutable, value: ?float, label: string, unit: string}>>
     */
    private function fetchLatest(int $part_id): array
    {
        $table = PartValueHistoryEntry::TABLE;
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT entry.id, entry.metric, entry.series, entry.label, entry.unit, entry.day, entry.observed_at, entry.numeric_value FROM $table entry"
            ." WHERE entry.part_id = ? AND entry.day = (SELECT MAX(latest.day) FROM $table latest"
            .' WHERE latest.part_id = entry.part_id AND latest.metric = entry.metric AND latest.series = entry.series)',
            [$part_id]);

        $latest = [];
        foreach ($rows as $row) {
            $latest[$row['metric']][$row['series']] = [
                'id' => (int) $row['id'],
                'day' => PartValueHistoryEntry::dayOf($this->toDate($row['day'])),
                'observed_at' => $this->toDate($row['observed_at']),
                'value' => $row['numeric_value'] === null ? null : (float) $row['numeric_value'],
                'label' => (string) $row['label'],
                'unit' => (string) $row['unit'],
            ];
        }

        return $latest;
    }

    /**
     * Deletes the entries older than the retention time. A value which is only recorded when it changes is valid until
     * the next entry, so the last entry before the retention time is kept: it holds the value at its start (and maybe
     * still the current one).
     */
    private function deleteExpired(int $part_id, \DateTimeImmutable $now): void
    {
        if ($this->settings->retentionDays <= 0) {
            return;
        }

        $rows = $this->connection()->fetchAllAssociative('SELECT id, metric, series, numeric_value FROM '.PartValueHistoryEntry::TABLE
            .' WHERE part_id = ? AND day < ? ORDER BY day DESC',
            [$part_id, PartValueHistoryEntry::dayOf($now->modify(sprintf('-%d days', $this->settings->retentionDays)))],
            [Types::INTEGER, Types::DATETIME_IMMUTABLE]);

        $expired = [];
        $seen = [];
        foreach ($rows as $row) {
            $newest = !isset($seen[$row['metric']][$row['series']]);
            $seen[$row['metric']][$row['series']] = true;
            //An entry without a value only ends the ones before it, which are deleted too
            if ($newest && $row['numeric_value'] !== null && ValueHistoryMetric::tryFrom($row['metric'])?->isSampled() === false) {
                continue;
            }
            $expired[] = (int) $row['id'];
        }

        foreach (array_chunk($expired, 500) as $ids) {
            $this->connection()->executeStatement('DELETE FROM '.PartValueHistoryEntry::TABLE.' WHERE id IN (?)',
                [$ids], [ArrayParameterType::INTEGER]);
        }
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
