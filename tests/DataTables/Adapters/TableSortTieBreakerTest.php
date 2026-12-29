<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);
namespace App\Validator\Constraints;
namespace App\Tests\DataTables\Adapters;

use App\DataTables\AttachmentDataTable;
use App\DataTables\PartsDataTable;
use App\DataTables\PlannedBuildsDataTable;
use App\DataTables\ProjectBomEntriesDataTable;
use App\Entity\ProjectSystem\Project;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\Adapter\Doctrine\Event\ORMAdapterQueryEvent;
use Omines\DataTablesBundle\Adapter\Doctrine\ORMAdapterEvents;
use Omines\DataTablesBundle\DataTableFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

#[Group('DB')]
final class TableSortTieBreakerTest extends KernelTestCase
{
    public static function sortProvider(): \Iterator
    {
        yield 'parts' => [PartsDataTable::class, 'lastModified', 'desc', '/last_?modified DESC, part\.id DESC$/i'];
        yield 'joined column' => [PartsDataTable::class, 'category', 'asc', '/category\.name\)? ASC, part\.id ASC$/'];
        //The name is used for parts without an SI value, so the ID must come after it
        yield 'SI value' => [PartsDataTable::class, 'si_value', 'asc', '/NATSORT\(part\.name\) ASC, part\.id ASC$/'];
        yield 'BOM entries' => [ProjectBomEntriesDataTable::class, 'name', 'asc', '/ASC, bom_entry\.id ASC$/'];
        yield 'attachments' => [AttachmentDataTable::class, 'name', 'desc', '/NATSORT\(attachment\.name\) DESC, attachment\.id DESC$/'];
        yield 'planned builds' => [PlannedBuildsDataTable::class, 'addedDate', 'desc', '/DESC, planned_build\.id DESC$/'];
    }

    /**
     * Without a defined order of rows with equal values, they could be skipped or repeated on the next page.
     */
    #[DataProvider('sortProvider')]
    public function testSortingHasATieBreaker(string $type, string $column, string $direction, string $expected): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'admin']);
        self::getContainer()->get('security.token_storage')->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));

        $options = $type === ProjectBomEntriesDataTable::class ? ['project' => $em->getRepository(Project::class)->findOneBy([])] : [];
        $table = self::getContainer()->get(DataTableFactory::class)->createFromType($type, $options);
        $dql = null;
        $table->addEventListener(ORMAdapterEvents::PRE_QUERY, static function (ORMAdapterQueryEvent $event) use (&$dql): void {
            $dql = $event->getQuery()->getDQL();
        });

        $table->handleRequest(Request::create('/', 'POST', [
            '_dt' => $table->getName(), 'draw' => 1, 'start' => 0, 'length' => 10,
            'order' => [['column' => $table->getColumnByName($column)->getIndex(), 'dir' => $direction]],
        ]));
        $table->getResponse();

        self::assertMatchesRegularExpression($expected, (string) $dql);
    }
}
