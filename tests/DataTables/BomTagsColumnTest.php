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

namespace App\Tests\DataTables;

use App\DataTables\ProjectBomEntriesDataTable;
use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BomTagsColumnTest extends WebTestCase
{
    public function testBomEntriesShowAndSortByTheTagsOfTheirParts(): void
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        $client->catchExceptions(false);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(Part::class, 1)->setTags('Zeta, Alpha');
        $em->find(Part::class, 2)->setTags('');
        $em->find(Part::class, 3)->setTags('Beta');

        $project = (new Project())->setName('Tag column');
        $em->persist($project);
        $entries = [['Without part', null], ['Part 2', 2], ['Part 3', 3], ['Part 1', 1]];
        foreach ($entries as [$name, $partId]) {
            $entry = (new ProjectBOMEntry())->setName($name)->setQuantity(1);
            if ($partId !== null) {
                $entry->setPart($em->find(Part::class, $partId));
            }
            $project->addBomEntry($entry);
        }
        $em->flush();

        $table = self::getContainer()->get(DataTableFactory::class)
            ->createFromType(ProjectBomEntriesDataTable::class, ['project' => $project]);
        $column = $table->getColumnByName('tags')->getIndex();

        foreach (['asc' => ['Alpha Zeta', 'Beta'], 'desc' => ['Beta', 'Alpha Zeta']] as $direction => $expected) {
            $client->request('POST', sprintf('/en/project/%d/info', $project->getID()),
                ['_dt' => 'dt', 'order' => [['column' => $column, 'dir' => $direction]]]);
            $this->assertResponseIsSuccessful();

            $rows = json_decode((string) $client->getResponse()->getContent(), true)['data'];
            $tags = array_map(
                static fn (array $row): string => trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('</a>', '</a> ', (string) $row['tags'])))),
                $rows
            );
            //Entries without tags (part 2 and the entry without part) are sorted last
            $this->assertSame([...$expected, '', ''], $tags, $direction);
        }

        $this->assertStringContainsString('class="badge', (string) $rows[0]['tags']);
    }
}
