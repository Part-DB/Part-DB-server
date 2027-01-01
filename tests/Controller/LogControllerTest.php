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

namespace App\Tests\Controller;

use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\UserSystem\User;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group("slow")]
#[Group("DB")]
final class LogControllerTest extends WebTestCase
{
    /**
     * Creates a part, renames it (so an edit log entry exists) and returns the part ID and the log entry ID.
     * @return array{int, int}
     */
    private function createEditedPart(KernelBrowser $client): array
    {
        $em = $client->getContainer()->get('doctrine')->getManager();

        $part = new Part();
        $part->setName('Original name');
        $category = $em->find(Category::class, 1);
        self::assertInstanceOf(Category::class, $category);
        $part->setCategory($category);
        $em->persist($part);
        $em->flush();

        $part->setName('Changed name');
        $em->flush();

        $logEntry = $em->getRepository(ElementEditedLogEntry::class)->findOneBy(
            ['target_type' => LogTargetType::PART, 'target_id' => $part->getId()],
            ['id' => 'DESC']
        );
        self::assertNotNull($logEntry, 'Editing the part should have created a log entry');

        return [$part->getId(), $logEntry->getID()];
    }

    private function loginAsAdmin(KernelBrowser $client): void
    {
        $user = $client->getContainer()->get('doctrine')->getManager()
            ->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $client->loginUser($user);
    }

    private function getPartName(KernelBrowser $client, int $partId): string
    {
        $em = $client->getContainer()->get('doctrine')->getManager();
        $em->clear();
        return $em->getRepository(Part::class)->find($partId)->getName();
    }

    public function testUndoWithoutCsrfTokenIsRejected(): void
    {
        //Regression test for GHSA-qqvh-vrm4-3q4x: a forged request without CSRF token must not revert anything
        $client = static::createClient();
        $client->catchExceptions(true);
        $this->loginAsAdmin($client);
        [$partId, $logId] = $this->createEditedPart($client);

        $client->request('POST', '/en/log/undo', ['undo' => $logId, 'redirect_back' => '/en/']);
        self::assertTrue($client->getResponse()->isClientError(), "Request without valid CSRF token must be rejected");
        self::assertSame('Changed name', $this->getPartName($client, $partId));

        $client->request('POST', '/en/log/undo', ['undo' => $logId, '_token' => 'invalid', 'redirect_back' => '/en/']);
        self::assertTrue($client->getResponse()->isClientError(), "Request without valid CSRF token must be rejected");
        self::assertSame('Changed name', $this->getPartName($client, $partId));
    }

    public function testUndoWithValidCsrfTokenWorks(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        [$partId, $logId] = $this->createEditedPart($client);

        //The buttons of the element history lead to the preview, which contains the real token
        $crawler = $client->request('GET', "/en/part/{$partId}/info");
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[method="get"][action$="/log/undo"] input[name="redirect_back"]'));
        $crawler = $client->request('GET', '/en/log/undo', ['undo' => $logId, 'redirect_back' => '/en/']);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('form[action$="/log/undo"] input[name="_token"]')->first()->attr('value');
        self::assertNotEmpty($token);

        $client->request('POST', '/en/log/undo', ['undo' => $logId, '_token' => $token, 'hash' => $crawler->filter('form[action$="/log/undo"] input[name="hash"]')->first()->attr('value'), 'redirect_back' => '/en/']);
        self::assertResponseRedirects();
        self::assertSame('Original name', $this->getPartName($client, $partId));
    }

    /**
     * Sends an undo or revert request for the given log entry, after confirming the preview.
     */
    private function submit(KernelBrowser $client, string $mode, int $logId): void
    {
        $client->getContainer()->get('doctrine')->getManager()->clear();
        $this->loginAsAdmin($client);
        $crawler = $client->request('GET', '/en/log/undo', [$mode => $logId, 'redirect_back' => '/en/']);
        //The preview already shows an error, if this is not possible
        if ($client->getResponse()->isRedirect()) {
            return;
        }
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('form[action$="/log/undo"] input[name="_token"]')->first()->attr('value');
        $client->request('POST', '/en/log/undo', [$mode => $logId, '_token' => $token, 'hash' => $crawler->filter('form[action$="/log/undo"] input[name="hash"]')->first()->attr('value'), 'redirect_back' => '/en/']);
        self::assertResponseRedirects();
    }

    private function assertErrorFlash(KernelBrowser $client): void
    {
        self::assertSame(['log.undo.missing_data'], $client->getRequest()->getSession()->getFlashBag()->get('error'));
    }

    /**
     * Creates a part with a lot, one hour ago, and changes both now.
     * @return array{Part, PartLot}
     */
    private function createPartWithLot(KernelBrowser $client): array
    {
        $em = $client->getContainer()->get('doctrine')->getManager();
        $lastId = (int) $em->createQuery('SELECT MAX(l.id) FROM '.AbstractLogEntry::class.' l')->getSingleScalarResult();

        $part = new Part();
        $part->setName('Original name');
        $part->setCategory($em->find(Category::class, 1));
        $lot = new PartLot();
        $lot->setDescription('Original lot');
        $part->addPartLot($lot);
        $em->persist($part);
        $em->flush();

        $em->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :timestamp WHERE l.id > :id')
            ->setParameter('timestamp', new \DateTimeImmutable('-1 hour'), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $lastId)
            ->execute();

        $part->setName('Changed name');
        $lot->setDescription('Changed lot');
        $em->flush();

        return [$part, $lot];
    }

    public static function creationProvider(): \Iterator
    {
        yield 'part' => [LogTargetType::PART];
        yield 'lot' => [LogTargetType::PART_LOT];
    }

    #[DataProvider('creationProvider')]
    public function testRevertToCreationKeepsLots(LogTargetType $type): void
    {
        $client = static::createClient();
        [$part, $lot] = $this->createPartWithLot($client);
        $em = $client->getContainer()->get('doctrine')->getManager();
        $entry = $em->getRepository(ElementCreatedLogEntry::class)->findOneBy([
            'target_type' => $type,
            'target_id' => $type === LogTargetType::PART ? $part->getID() : $lot->getID(),
        ]);

        $this->submit($client, 'revert', $entry->getID());

        //Reverting a lot must not revert the part it belongs to
        self::assertSame($type === LogTargetType::PART ? 'Original name' : 'Changed name', $this->getPartName($client, $part->getID()));
        $lot = $client->getContainer()->get('doctrine')->getManager()->find(PartLot::class, $lot->getID());
        self::assertSame('Original lot', $lot?->getDescription());
    }

    public function testUndoDeletionWithoutDataShowsError(): void
    {
        $client = static::createClient();
        [$part] = $this->createPartWithLot($client);
        $em = $client->getContainer()->get('doctrine')->getManager();
        $entry = new CollectionElementDeleted($part, 'partLots', $part->getPartLots()->first());
        $entry->setTimestamp(new \DateTimeImmutable());
        $em->persist($entry);
        $em->remove($part->getPartLots()->first());
        $em->flush();
        $em->createQuery('DELETE FROM '.ElementDeletedLogEntry::class.' l')->execute();

        $this->submit($client, 'undo', $entry->getID());

        $this->assertErrorFlash($client);
    }

    public function testUndoWithDeletedCategoryShowsError(): void
    {
        $client = static::createClient();
        [$partId] = $this->createEditedPart($client);
        $em = $client->getContainer()->get('doctrine')->getManager();
        $entry = new ElementEditedLogEntry($em->find(Part::class, $partId));
        $entry->setOldData(['category' => ['@id' => 999999]]);
        $em->persist($entry);
        $em->flush();

        $this->submit($client, 'undo', $entry->getID());

        $this->assertErrorFlash($client);
        self::assertSame('Changed name', $this->getPartName($client, $partId));
    }
}
