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

namespace App\Entity\Base;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Stores until when the supply of an element (a part or the parts of a project) is secured, for example by own stock
 * or by stock held by a manufacturing partner. This is an estimation entered by the user (e.g. the purchasing
 * department), which can be compared with the lead times of the parts to find supply risks in time.
 */
trait SupplySecuredTrait
{
    /**
     * @var \DateTimeImmutable|null The date until which the supply is secured. Null if this is not known.
     */
    #[Groups(['extended', 'full', 'import', 'part:read', 'part:write', 'project:read', 'project:write'])]
    #[ORM\Column(name: 'supply_secured_until', type: Types::DATE_IMMUTABLE, nullable: true)]
    protected ?\DateTimeImmutable $supplySecuredUntil = null;

    /**
     * @var string A note about the secured supply, e.g. on what the estimation is based
     */
    #[Groups(['extended', 'full', 'import', 'part:read', 'part:write', 'project:read', 'project:write'])]
    #[ORM\Column(name: 'supply_secured_note', type: Types::TEXT)]
    #[Assert\Length(max: 2000)]
    protected string $supplySecuredNote = '';

    /**
     * Returns the date until which the supply is secured, or null if this is not known.
     */
    public function getSupplySecuredUntil(): ?\DateTimeImmutable
    {
        return $this->supplySecuredUntil;
    }

    /**
     * Sets the date until which the supply is secured. Only the calendar day (in the timezone of the given value) is
     * stored, as midnight UTC, so that it is the same day in all timezones. Set to null if the supply is not secured.
     * @return $this
     */
    public function setSupplySecuredUntil(?\DateTimeInterface $supplySecuredUntil): self
    {
        if ($supplySecuredUntil !== null) {
            $supplySecuredUntil = new \DateTimeImmutable($supplySecuredUntil->format('Y-m-d'), new \DateTimeZone('UTC'));
        }

        $this->supplySecuredUntil = $supplySecuredUntil;

        return $this;
    }

    /**
     * Returns the note about the secured supply.
     */
    public function getSupplySecuredNote(): string
    {
        return $this->supplySecuredNote;
    }

    /**
     * Sets the note about the secured supply.
     * @return $this
     */
    public function setSupplySecuredNote(?string $supplySecuredNote): self
    {
        $this->supplySecuredNote = $supplySecuredNote ?? '';

        return $this;
    }

    /**
     * Checks if the secured supply has already ended, meaning that the date until which the supply is secured
     * lies in the past. Returns false if no date is set.
     */
    public function isSupplySecuredExpired(?\DateTimeInterface $today = null): bool
    {
        if ($this->supplySecuredUntil === null) {
            return false;
        }

        $today ??= new \DateTimeImmutable('today');

        return $this->supplySecuredUntil->format('Y-m-d') < $today->format('Y-m-d');
    }
}
