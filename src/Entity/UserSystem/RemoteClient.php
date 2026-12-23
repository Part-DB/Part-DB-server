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

namespace App\Entity\UserSystem;

use App\Repository\UserSystem\RemoteClientRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RemoteMessenger\Entity\AbstractRemoteClient;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A program that connects to Part-DB with an API token of its owner and fetches messages for it, e.g. a print agent
 * (see the RemoteMessengerBundle). The client registers itself, so there is no form to create or edit one.
 */
#[ORM\Entity(repositoryClass: RemoteClientRepository::class)]
#[ORM\Table(name: 'remote_clients')]
#[ORM\UniqueConstraint(name: 'remote_clients_owner_uuid', columns: ['id_owner', 'uuid'])]
class RemoteClient extends AbstractRemoteClient
{
    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\GeneratedValue]
    protected int $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_owner', nullable: false, onDelete: 'CASCADE')]
    private ?User $owner = null;

    /**
     * @var bool Other users can send messages to a shared client too. It still acts with the permissions of its owner, who
     *           is the only one to manage it.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $shared = false;

    public function getId(): int
    {
        return $this->id;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(UserInterface $owner): void
    {
        if (!$owner instanceof User) {
            throw new \InvalidArgumentException('The owner of a remote client must be a Part-DB user!');
        }
        $this->owner = $owner;
    }

    public function isShared(): bool
    {
        return $this->shared;
    }

    public function setShared(bool $shared): self
    {
        $this->shared = $shared;

        return $this;
    }

    public function isOwnedBy(UserInterface $user): bool
    {
        return $user instanceof User && $this->owner instanceof User && $user->getID() === $this->owner->getID();
    }
}
