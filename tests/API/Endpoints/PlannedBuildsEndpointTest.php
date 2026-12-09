<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\API\Endpoints;

use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Entity\ProjectSystem\Project;
use App\Tests\API\AuthenticatedApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

final class PlannedBuildsEndpointTest extends AuthenticatedApiTestCase
{
    public function testProjectIsOnlyGivenAsIri(): void
    {
        $client = self::createAuthenticatedClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $plannedBuild = new PlannedBuild();
        $plannedBuild->setName('API planned build');
        $plannedBuild->setProject($entityManager->find(Project::class, 1));
        $plannedBuild->setStatus(PlannedBuildStatus::CANCELLED);
        $entityManager->persist($plannedBuild);
        $entityManager->flush();
        $id = $plannedBuild->getID();

        try {
            $response = $client->request('GET', '/api/planned_builds/'.$id);
            self::assertResponseIsSuccessful();

            //The details of the project need the permission to read projects, so they are not embedded
            self::assertSame('/api/projects/1', $response->toArray()['project']);
        } finally {
            $entityManager->getConnection()->executeStatement('DELETE FROM planned_builds WHERE id = ?', [$id]);
        }
    }
}
