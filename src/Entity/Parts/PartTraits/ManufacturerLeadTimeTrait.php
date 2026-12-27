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

namespace App\Entity\Parts\PartTraits;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The lead time of the manufacturer of a part, as entered by a user (e.g. from a quotation of the manufacturer).
 * If no lead time was entered, the longest lead time stated by the suppliers of the part is used.
 */
trait ManufacturerLeadTimeTrait
{
    /**
     * @var int|null The lead time of the manufacturer in weeks, as entered by a user. Null if it was not entered.
     */
    #[Groups(['extended', 'full', 'import', 'part:read', 'part:write'])]
    #[ORM\Column(name: 'manufacturer_lead_time_weeks', type: Types::INTEGER, nullable: true)]
    #[Assert\Range(min: 0, max: 520)]
    protected ?int $manufacturerLeadTimeWeeks = null;

    /**
     * @var string A note about the lead time of the manufacturer, e.g. on what it is based
     */
    #[Groups(['extended', 'full', 'import', 'part:read', 'part:write'])]
    #[ORM\Column(name: 'manufacturer_lead_time_note', type: Types::TEXT)]
    #[Assert\Length(max: 2000)]
    protected string $manufacturerLeadTimeNote = '';

    /**
     * Returns the lead time of the manufacturer in weeks as entered by a user, or null if it was not entered.
     */
    public function getManufacturerLeadTimeWeeks(): ?int
    {
        return $this->manufacturerLeadTimeWeeks;
    }

    /**
     * Sets the lead time of the manufacturer in weeks. Set to null if it is not known.
     * @return $this
     */
    public function setManufacturerLeadTimeWeeks(?int $manufacturerLeadTimeWeeks): self
    {
        $this->manufacturerLeadTimeWeeks = $manufacturerLeadTimeWeeks;

        return $this;
    }

    /**
     * Returns the note about the lead time of the manufacturer.
     */
    public function getManufacturerLeadTimeNote(): string
    {
        return $this->manufacturerLeadTimeNote;
    }

    /**
     * Sets the note about the lead time of the manufacturer.
     * @return $this
     */
    public function setManufacturerLeadTimeNote(?string $manufacturerLeadTimeNote): self
    {
        $this->manufacturerLeadTimeNote = $manufacturerLeadTimeNote ?? '';

        return $this;
    }

    /**
     * Returns the median of the lead times in days stated by the (not obsolete) suppliers of this part, or null if no
     * supplier stated one. The median is used instead of the longest or the average lead time, as single outliers
     * (like an outdated or placeholder statement of one supplier) would distort those. With an even number of lead
     * times, the mean of the two middle ones is returned.
     */
    public function getSuppliersLeadTimeDays(): ?float
    {
        $days = [];
        foreach ($this->getOrderdetails(true) as $orderdetail) {
            if ($orderdetail->getLeadTimeDays() !== null) {
                $days[] = $orderdetail->getLeadTimeDays();
            }
        }
        if ($days === []) {
            return null;
        }

        sort($days);
        $middle = intdiv(count($days), 2);

        return count($days) % 2 === 1 ? (float) $days[$middle] : ($days[$middle - 1] + $days[$middle]) / 2;
    }

    /**
     * Returns the lead time of the manufacturer in weeks: the entered one, or else the median of the lead times of the
     * suppliers (rounded to one decimal). Null if neither is known.
     */
    public function getEffectiveManufacturerLeadTimeWeeks(): ?float
    {
        if ($this->manufacturerLeadTimeWeeks !== null) {
            return (float) $this->manufacturerLeadTimeWeeks;
        }

        $days = $this->getSuppliersLeadTimeDays();

        return $days === null ? null : round($days / 7, 1);
    }
}
