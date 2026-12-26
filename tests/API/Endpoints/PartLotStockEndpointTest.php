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

namespace App\Tests\API\Endpoints;

use App\DataFixtures\APITokenFixtures;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\LogSystem\PartStockChangeType;
use App\Entity\Parts\Category;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use App\Tests\API\AuthenticatedApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class PartLotStockEndpointTest extends AuthenticatedApiTestCase
{
    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Creates a lot containing 10 pieces
     * @param  callable(PartLot): void|null  $configure
     */
    private function createLot(?callable $configure = null): int
    {
        $em = $this->em();
        $part = (new Part())->setName('Stock test')->setCategory($em->find(Category::class, 1));
        $lot = (new PartLot())->setAmount(10);
        $part->addPartLot($lot);
        $em->persist($part);
        if ($configure !== null) {
            $configure($lot);
        }
        $em->flush();

        return $lot->getID();
    }

    private function change(int $id, string $action, array $data, string $query = '', string $token = APITokenFixtures::TOKEN_EDIT): ResponseInterface
    {
        return self::createAuthenticatedClient($token)->request('POST', "/api/part_lots/$id/$action$query", ['json' => $data]);
    }

    private function assertStock(float $expected, int $id): void
    {
        $em = $this->em();
        $em->clear();
        self::assertSame($expected, $em->find(PartLot::class, $id)->getAmount());
    }

    /**
     * @return PartStockChangedLogEntry[]
     */
    private function getLogEntries(int $id): array
    {
        return array_values(array_filter(
            $this->em()->getRepository(PartStockChangedLogEntry::class)->findBy([], ['id' => 'DESC'], 20),
            static fn (PartStockChangedLogEntry $entry): bool => $entry->getTargetId() === $id
        ));
    }

    public static function changeProvider(): \Iterator
    {
        yield 'withdraw' => ['withdraw', 3, 7.0, PartStockChangeType::WITHDRAW];
        yield 'withdraw everything' => ['withdraw', 10, 0.0, PartStockChangeType::WITHDRAW];
        yield 'withdraw is rounded' => ['withdraw', 2.6, 7.0, PartStockChangeType::WITHDRAW];
        yield 'add' => ['add', 5, 15.0, PartStockChangeType::ADD];
        yield 'stocktake' => ['stocktake', 4, 4.0, PartStockChangeType::STOCKTAKE];
        yield 'stocktake of an empty lot' => ['stocktake', 0, 0.0, PartStockChangeType::STOCKTAKE];
    }

    #[DataProvider('changeProvider')]
    public function testChangeStock(string $action, float $amount, float $expected, PartStockChangeType $type): void
    {
        $id = $this->createLot();

        $data = $this->change($id, $action, ['amount' => $amount, 'comment' => 'Test comment'])->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame('/api/part_lots/'.$id, $data['@id']);
        self::assertEquals($expected, $data['amount']);
        $this->assertStock($expected, $id);

        $log = $this->getLogEntries($id);
        self::assertCount(1, $log);
        self::assertSame($type, $log[0]->getInstockChangeType());
        self::assertSame(10.0, $log[0]->getOldStock());
        self::assertSame($expected, $log[0]->getNewStock());
        self::assertSame('Test comment', $log[0]->getComment());
    }

    public function testCommentCanBeGivenAsQueryParameter(): void
    {
        $id = $this->createLot();
        $this->change($id, 'add', ['amount' => 1], '?_comment=From%20query');
        self::assertResponseIsSuccessful();
        self::assertSame('From query', $this->getLogEntries($id)[0]->getComment());
    }

    public function testFractionalAmounts(): void
    {
        $id = $this->createLot(function (PartLot $lot): void {
            $unit = (new MeasurementUnit())->setIsInteger(false);
            $unit->setName('Stock test unit');
            $this->em()->persist($unit);
            $lot->getPart()->setPartUnit($unit);
        });
        $this->change($id, 'withdraw', ['amount' => 0.7]);
        self::assertResponseIsSuccessful();
        $this->assertStock(9.3, $id);
    }

    public function testStocktakeSetsUnknownStock(): void
    {
        $id = $this->createLot(static fn (PartLot $lot) => $lot->setInstockUnknown(true));

        foreach (['withdraw', 'add'] as $action) {
            $this->change($id, $action, ['amount' => 1]);
            self::assertResponseStatusCodeSame(409);
        }
        self::assertSame([], $this->getLogEntries($id));

        $data = $this->change($id, 'stocktake', ['amount' => 3])->toArray();
        self::assertFalse($data['instock_unknown']);
        self::assertEquals(3, $data['amount']);
        self::assertNotNull($data['last_stocktake_at']);
    }

    public function testNotEnoughStock(): void
    {
        $id = $this->createLot();
        $this->change($id, 'withdraw', ['amount' => 11]);
        self::assertResponseStatusCodeSame(409);
        $this->assertStock(10.0, $id);
        self::assertSame([], $this->getLogEntries($id));
    }

    public function testReservedStockCanNotBeWithdrawn(): void
    {
        $id = $this->createLot(function (PartLot $lot): void {
            $project = (new Project())->setName('Stock test');
            $entry = (new ProjectBOMEntry())->setPart($lot->getPart())->setQuantity(8);
            $project->addBomEntry($entry);
            $build = (new PlannedBuild())->setProject($project);
            $build->setName('Stock test');
            $reservation = new PartLotReservation($build, $entry, $lot, 8);
            $build->addReservation($reservation);
            $this->em()->persist($project);
            $this->em()->persist($build);
        });

        $this->change($id, 'withdraw', ['amount' => 3]);
        self::assertResponseStatusCodeSame(409);
        $this->assertStock(10.0, $id);

        $this->change($id, 'withdraw', ['amount' => 2]);
        self::assertResponseIsSuccessful();
        $this->assertStock(8.0, $id);
    }

    public function testNothingCanBeAddedToFullLocation(): void
    {
        $id = $this->createLot(function (PartLot $lot): void {
            $location = (new StorageLocation())->setIsFull(true);
            $location->setName('Full location');
            $this->em()->persist($location);
            $lot->setStorageLocation($location);
        });
        $this->change($id, 'add', ['amount' => 1]);
        self::assertResponseStatusCodeSame(409);
        $this->assertStock(10.0, $id);
    }

    public static function invalidInputProvider(): \Iterator
    {
        yield 'withdraw nothing' => ['withdraw', ['amount' => 0], 422];
        yield 'withdraw negative amount' => ['withdraw', ['amount' => -1], 422];
        yield 'add negative amount' => ['add', ['amount' => -1], 422];
        yield 'negative stocktake' => ['stocktake', ['amount' => -1], 422];
        yield 'missing amount' => ['stocktake', [], 400];
        yield 'text as amount' => ['add', ['amount' => 'abc'], 400];
    }

    #[DataProvider('invalidInputProvider')]
    public function testInvalidInput(string $action, array $data, int $status): void
    {
        $id = $this->createLot();
        $this->change($id, $action, $data);
        self::assertResponseStatusCodeSame($status);
        $this->assertStock(10.0, $id);
    }

    public static function actionProvider(): \Iterator
    {
        yield ['withdraw'];
        yield ['add'];
        yield ['stocktake'];
    }

    #[DataProvider('actionProvider')]
    public function testPermissions(string $action): void
    {
        $id = $this->createLot();

        //A read-only token is not sufficient
        $this->change($id, $action, ['amount' => 1], token: APITokenFixtures::TOKEN_READONLY);
        self::assertResponseStatusCodeSame(403);

        //Only the respective stock permission is needed, and editing parts is not enough
        $em = $this->em();
        $admin = $em->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $permissions = self::getContainer()->get(PermissionManager::class);
        $permissions->setPermission($admin, 'parts_stock', $action, false);
        $em->flush();
        $this->change($id, $action, ['amount' => 1]);
        self::assertResponseStatusCodeSame(403);
        $this->assertStock(10.0, $id);
    }

    #[DataProvider('actionProvider')]
    public function testStockOfOtherOwnerCanNotBeChanged(string $action): void
    {
        $id = $this->createLot(fn (PartLot $lot) => $lot->setOwner($this->em()->getRepository(User::class)->findOneBy(['name' => 'user'])));
        $this->change($id, $action, ['amount' => 1]);
        self::assertResponseStatusCodeSame(403);
        $this->assertStock(10.0, $id);
    }

    #[DataProvider('actionProvider')]
    public function testUnknownLot(string $action): void
    {
        $this->change(999999, $action, ['amount' => 1]);
        self::assertResponseStatusCodeSame(404);
    }
}
