<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Tests\Services\Parts;

use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\UserSystem\User;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Services\Parts\PartsTableActionHandler;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class PartsTableActionHandlerTest extends WebTestCase
{
    private PartsTableActionHandler $service;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(PartsTableActionHandler::class);
    }

    public function testExportActionsRedirectToExportController(): void
    {
        // Mock a Part entity with required properties
        $part = $this->createStub(Part::class);
        $part->method('getId')->willReturn(1);
        $part->method('getName')->willReturn('Test Part');

        $selected_parts = [$part];

        // Test each export format, focusing on our new xlsx format
        $formats = ['json', 'csv', 'xml', 'yaml', 'xlsx'];

        foreach ($formats as $format) {
            $action = "export_{$format}";
            $result = $this->service->handleAction($action, $selected_parts, 1, '/test');

            $this->assertInstanceOf(RedirectResponse::class, $result);
            $this->assertStringContainsString('parts/export', $result->getTargetUrl());
            $this->assertStringContainsString("format={$format}", $result->getTargetUrl());
        }
    }

    public function testExportKeepsTheSubmittedForm(): void
    {
        $part = $this->createStub(Part::class);
        $part->method('getId')->willReturn(42);

        $result = $this->service->handleAction('export_csv', [$part], 1, '/test');

        //The IDs of many parts are too long for a URL, so the browser has to send the submitted form with the IDs again
        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame(307, $result->getStatusCode());
        $this->assertStringNotContainsString('ids=', $result->getTargetUrl());
    }

    public function testExportCsvEscaped(): void
    {
        $result = $this->service->handleAction('export_csv_escaped', [], 1, '/test');
        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('format=csv_escaped', $result->getTargetUrl());
    }

    public function testUnknownActionWithEmptyPartsReturnsNull(): void
    {
        // The unknown-action switch only runs inside the foreach loop, so an
        // empty parts list means the loop body never executes and no exception is thrown.
        $result = $this->service->handleAction('unknown_action_xyz', [], null, '/test');
        $this->assertNull($result);
    }

    public static function missingTargetProvider(): \Iterator
    {
        yield 'no category' => ['change_category', null];
        yield 'deleted category' => ['change_category', 99999];
        yield 'deleted footprint' => ['change_footprint', 99999];
        yield 'deleted storage location' => ['change_location', 99999];
    }

    #[DataProvider('missingTargetProvider')]
    public function testMissingTargetIsReported(string $action, ?int $target): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'admin']);
        self::getContainer()->get('security.token_storage')->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));

        $category = new Category();
        $footprint = new Footprint();
        $part = (new Part())->setCategory($category)->setFootprint($footprint);

        $errors = [];
        $this->assertNull($this->service->handleAction($action, [$part], $target, null, $errors));

        $this->assertCount(1, $errors);
        $this->assertSame($part, $errors[0]['part']);
        $this->assertSame($category, $part->getCategory());
        $this->assertSame($footprint, $part->getFootprint());
        $this->assertCount(0, $part->getPartLots());

        //Removing an optional value on purpose still works
        $errors = [];
        $this->service->handleAction('change_footprint', [$part], null, null, $errors);
        $this->assertSame([], $errors);
        $this->assertNull($part->getFootprint());
    }

    public function testTargetTypeIsNotLookedUpWithoutPermission(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $user->getPermissions()->setPermissionValue('footprints', 'read', false);
        self::getContainer()->get('security.token_storage')->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));

        $part = (new Part())->setCategory(new Category());

        //A missing target must not be reported differently from an existing one, so the IDs can not be probed
        $denied = 0;
        foreach ([99999, $em->getRepository(Footprint::class)->findOneBy([])?->getID()] as $target) {
            try {
                $this->service->handleAction('change_footprint', [$part], $target, null);
                $this->fail('The action must be denied');
            } catch (AccessDeniedException) {
                ++$denied;
            }
        }
        $this->assertSame(2, $denied);

        //The permission is restored, as the entity is shared with other tests
        $em->clear();
    }
}
