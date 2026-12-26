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

namespace App\Services\LabelSystem;

use App\Entity\Base\AbstractDBElement;
use App\Entity\LabelSystem\LabelProfile;
use App\Entity\LabelSystem\LabelSupportedElement;
use App\Entity\UserSystem\RemoteClient;
use App\Entity\UserSystem\User;
use App\Message\PrintLabels;
use App\Repository\DBElementRepository;
use App\Services\Misc\RangeParser;
use App\Settings\LabelSystem\PrintAgentSettings;
use Doctrine\ORM\EntityManagerInterface;
use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Entity\RemoteMessage;
use RemoteMessenger\Message\MessageTrackerInterface;
use RemoteMessenger\Stamp\ExpiresAfterStamp;
use RemoteMessenger\Stamp\ToClientStamp;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Sends label print jobs to the print agents a user has registered, and tells what became of them.
 */
final readonly class PrintJobManager
{
    /** A job the agent did not fetch in this time is dropped, so that no labels come out unexpectedly much later */
    public const EXPIRES_AFTER_SECONDS = 3600;

    public function __construct(
        private RemoteClientManagerInterface $clientManager,
        private MessageTrackerInterface $messageTracker,
        private MessageBusInterface $messageBus,
        private EntityManagerInterface $entityManager,
        private RangeParser $rangeParser,
        private Security $security,
        private PrintAgentSettings $settings,
    ) {
    }

    /**
     * Returns the print agents of the current user. The list is empty if print jobs are disabled, or if the user is not
     * allowed to create labels.
     * @return list<RemoteClient>
     */
    public function getAgents(): array
    {
        $user = $this->security->getUser();
        if (!$this->settings->printJobsEnabled || !$user instanceof User || !$this->security->isGranted('@labels.create_labels')) {
            return [];
        }

        $agents = [];
        foreach ($this->clientManager->findByOwner($user) as $client) {
            if ($client instanceof RemoteClient && $client->isApproved() && in_array(PrintLabels::TYPE, $client->getCapabilities(), true)) {
                $agents[] = $client;
            }
        }

        return $agents;
    }

    public function isOnline(RemoteClient $agent): bool
    {
        return $this->clientManager->isOnline($agent);
    }

    /**
     * Returns the printers the agent has reported. Its metadata is free-form, so entries without an ID are ignored.
     * @return list<array{id: string, name: string, media: string, online: bool}>
     */
    public function getPrinters(RemoteClient $agent): array
    {
        $printers = $agent->getMetadata()['printers'] ?? null;
        $result = [];
        foreach (is_array($printers) ? $printers : [] as $printer) {
            if (!is_array($printer) || !is_string($printer['id'] ?? null) || $printer['id'] === '') {
                continue;
            }
            $name = $printer['name'] ?? null;
            $media = $printer['media'] ?? null;
            $result[] = [
                'id' => $printer['id'],
                'name' => is_string($name) && $name !== '' ? $name : $printer['id'],
                'media' => is_string($media) ? $media : '',
                'online' => ($printer['online'] ?? true) === true,
            ];
        }

        return $result;
    }

    /**
     * Sends a print job to the agent.
     * @param  string  $elementIds  The IDs of the elements as range, like in the label generator (e.g. "1, 2, 5-10")
     * @param  string|null  $printer  The ID of one of the agent's printers, or null to let the agent choose
     * @return int The number of elements labels are printed for
     * @throws \InvalidArgumentException If the agent or the printer is not available, or if there are no elements with these IDs
     * @throws AccessDeniedException If the user may not read the profile or one of the elements
     */
    public function print(RemoteClient $agent, LabelProfile $profile, LabelSupportedElement $elementType, string $elementIds, ?string $printer = null): int
    {
        if (!in_array($agent, $this->getAgents(), true)) {
            throw new \InvalidArgumentException('The print agent is not available.');
        }
        if ($printer !== null && !in_array($printer, array_column($this->getPrinters($agent), 'id'), true)) {
            throw new \InvalidArgumentException('The print agent does not have this printer.');
        }

        /** @var DBElementRepository<AbstractDBElement> $repo */
        $repo = $this->entityManager->getRepository($elementType->getEntityClass());
        $elements = $repo->getElementsFromIDArray($this->rangeParser->parse($elementIds));
        if ($elements === []) {
            throw new \InvalidArgumentException('There are no elements with these IDs.');
        }

        //The agent gets the PDF with its owner's token, where this is checked again. But here the user sees the error directly
        foreach ([$profile, ...$elements] as $element) {
            if (!$this->security->isGranted('read', $element)) {
                throw new AccessDeniedException('You are not allowed to read the label profile or one of the elements.');
            }
        }

        $this->messageBus->dispatch(
            new PrintLabels($profile->getID() ?? 0, $elementType, $this->normalizeRange($elementIds), $printer),
            [new ToClientStamp($agent), new ExpiresAfterStamp(self::EXPIRES_AFTER_SECONDS)]
        );

        return count($elements);
    }

    /**
     * Returns the last print jobs of the given agents, newest first.
     * @param  list<RemoteClient>  $agents
     * @return list<RemoteMessage>
     */
    public function getRecentJobs(array $agents, int $limit = 25): array
    {
        $jobs = [];
        foreach ($agents as $agent) {
            foreach ($this->messageTracker->findRecent($agent, $limit) as $message) {
                if ($message->getType() === PrintLabels::TYPE) {
                    $jobs[] = $message;
                }
            }
        }
        usort($jobs, static fn (RemoteMessage $a, RemoteMessage $b): int => $b->getCreatedAt() <=> $a->getCreatedAt());

        return array_slice($jobs, 0, $limit);
    }

    /**
     * Brings the ways the range parser accepts into one form, e.g. "1, 2;;5 - 10" into "1,2,5-10".
     */
    private function normalizeRange(string $range): string
    {
        $parts = explode(',', str_replace(';', ',', (string) preg_replace('/\s+/', '', $range)));

        return implode(',', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }
}
