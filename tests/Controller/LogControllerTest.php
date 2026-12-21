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

use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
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

        //Load the element history page to start a session and get the real token from the undo form
        $crawler = $client->request('GET', "/en/part/{$partId}/info");
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('form[action$="/log/undo"] input[name="_token"]')->first()->attr('value');
        self::assertNotEmpty($token);

        $client->request('POST', '/en/log/undo', ['undo' => $logId, '_token' => $token, 'redirect_back' => '/en/']);
        self::assertResponseRedirects();
        self::assertSame('Original name', $this->getPartName($client, $partId));
    }

    public function testDetailsOfADeletedCollectionElement(): void
    {
        $client = static::createClient();
        $client->catchExceptions(false);
        $this->loginAsAdmin($client);

        $em = $client->getContainer()->get('doctrine')->getManager();
        $part = $em->find(Part::class, 3);
        $lot = $part->getPartLots()->first();
        self::assertNotFalse($lot);
        $logEntry = new CollectionElementDeleted($part, 'partLots', $lot);
        $em->persist($logEntry);
        $em->flush();

        $client->request('GET', sprintf('/en/log/%d/details', $logEntry->getID()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '#'.$lot->getID());
    }
}
