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

namespace App\Entity\Parts;

use App\Repository\PartValueHistoryRepository;
use App\Services\ValueHistory\ValueHistoryMetric;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One value of a part on one day, e.g. the stock a supplier reported or the value of a parameter. The value history
 * of a part is shown as a chart on its info page.
 *
 * There is at most one entry per series and day (UTC), which holds the last value of that day. Depending on the
 * metric, an entry is written for every day the value was retrieved, or only when it changed (then the value is valid
 * until the next entry). A value of null means that the value was not known (anymore) from that day on.
 *
 * The entries are written by the ValueHistoryRecorder (directly in the database, after the changes of a part were
 * written), so this is a plain entity and not part of the event log.
 * @see \App\Services\ValueHistory\ValueHistoryRecorder
 */
#[ORM\Entity(repositoryClass: PartValueHistoryRepository::class)]
#[ORM\Table(name: self::TABLE)]
#[ORM\UniqueConstraint(name: 'part_value_history_series_day', columns: ['part_id', 'metric', 'series', 'day'])]
#[ORM\Index(name: 'part_value_history_idx_day', columns: ['day'])]
class PartValueHistoryEntry
{
    public const TABLE = 'part_value_history';
    /** The maximum length of the series key (it is part of a unique index) */
    public const SERIES_MAX_LENGTH = 190;

    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Part::class)]
    #[ORM\JoinColumn(name: 'part_id', nullable: false, onDelete: 'CASCADE')]
    private Part $part;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: ValueHistoryMetric::class)]
    private ValueHistoryMetric $metric;

    #[ORM\Column(type: Types::STRING, length: self::SERIES_MAX_LENGTH)]
    private string $series;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $label;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $unit;

    /** The day (midnight UTC) */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $day;

    #[ORM\Column(name: 'numeric_value', type: Types::FLOAT, nullable: true)]
    private ?float $value;

    /** When the value was retrieved */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $observed_at;

    public function __construct(Part $part, ValueHistoryMetric $metric, string $series, string $label, ?float $value, string $unit, \DateTimeImmutable $observed_at)
    {
        $this->part = $part;
        $this->metric = $metric;
        $this->series = $series;
        $this->label = $label;
        $this->value = $value;
        $this->unit = $unit;
        $this->observed_at = $observed_at;
        $this->day = self::dayOf($observed_at);
    }

    /**
     * Returns the day (midnight UTC) a value retrieved at the given time belongs to.
     */
    public static function dayOf(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPart(): Part
    {
        return $this->part;
    }

    public function getMetric(): ValueHistoryMetric
    {
        return $this->metric;
    }

    public function getSeries(): string
    {
        return $this->series;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getUnit(): string
    {
        return $this->unit;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getValue(): ?float
    {
        return $this->value;
    }

    public function getObservedAt(): \DateTimeImmutable
    {
        return $this->observed_at;
    }
}
