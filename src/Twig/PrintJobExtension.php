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

namespace App\Twig;

use App\Entity\UserSystem\RemoteClient;
use App\Entity\UserSystem\User;
use App\Services\LabelSystem\PrintJobManager;
use RemoteMessenger\Entity\RemoteMessage;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Attribute\AsTwigFunction;

final class PrintJobExtension implements ResetInterface
{
    /** @var list<RemoteClient>|null Kept for the request, as a page can contain many label menus */
    private ?array $agents = null;

    public function __construct(private readonly PrintJobManager $printJobManager)
    {
    }

    /**
     * Returns the print agents the current user can send labels to.
     * @return list<RemoteClient>
     */
    #[AsTwigFunction("print_agents")]
    public function printAgents(): array
    {
        return $this->agents ??= $this->printJobManager->getAgents();
    }

    /**
     * Returns the printers of a print agent.
     * @return list<array{id: string, name: string, media: string, online: bool}>
     */
    #[AsTwigFunction("print_agent_printers")]
    public function printAgentPrinters(RemoteClient $agent): array
    {
        return $this->printJobManager->getPrinters($agent);
    }

    #[AsTwigFunction("print_agent_online")]
    public function printAgentOnline(RemoteClient $agent): bool
    {
        return $this->printJobManager->isOnline($agent);
    }

    /**
     * Returns the user who has sent a print job, or null if they do not exist anymore.
     */
    #[AsTwigFunction("print_job_sender")]
    public function printJobSender(RemoteMessage $job): ?User
    {
        return $this->printJobManager->getSender($job);
    }

    public function reset(): void
    {
        $this->agents = null;
    }
}
