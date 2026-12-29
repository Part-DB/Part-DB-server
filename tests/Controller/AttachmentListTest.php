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

namespace App\Tests\Controller;

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\AttachmentUpload;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
use App\Services\Attachments\AttachmentManager;
use App\Services\Attachments\AttachmentSubmitHandler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

#[Group('DB')]
final class AttachmentListTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->login('admin');
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function login(string $username): void
    {
        $this->client->loginUser($this->getEntityManager()->getRepository(User::class)->findOneBy(['name' => $username]));
    }

    /**
     * @return array<string, mixed>
     */
    private function requestTable(string $url): array
    {
        $this->client->request('POST', $url, ['_dt' => 'dt', 'draw' => 1, 'start' => 0, 'length' => 100]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function createParts(int $count): void
    {
        $em = $this->getEntityManager();
        $type = $em->getRepository(AttachmentType::class)->findOneBy([]);
        $category = $em->getRepository(Category::class)->findOneBy([]);
        for ($i = 0; $i < $count; $i++) {
            $attachment = (new PartAttachment())->setName('Test '.$i);
            $attachment->setAttachmentType($type);
            $attachment->setURL('https://example.com/'.$i.'.pdf');
            $part = (new Part())->setName('Owner '.$i);
            $part->setCategory($category);
            $part->addAttachment($attachment);
            $em->persist($part);
        }
        $em->flush();
        $em->clear();
    }

    public static function regexListProvider(): \Iterator
    {
        yield 'attachments' => ['/en/attachment/list?attachment_filter[name][operator]=REGEX&attachment_filter[name][value]='];
        yield 'parts' => ['/en/parts?part_filter[name][operator]=REGEX&part_filter[name][value]='];
    }

    #[DataProvider('regexListProvider')]
    public function testInvalidRegexShowsAnError(string $url): void
    {
        $this->createParts(1);
        self::assertGreaterThan(0, $this->requestTable($url.'Test|Owner')['recordsFiltered']);

        $data = $this->requestTable($url.rawurlencode('(['))['data'];
        self::assertCount(1, $data);
        //The reason after the colon depends on the database
        self::assertMatchesRegularExpression('/Invalid regular expression \(regex\): \w+/', (string) json_encode($data));
    }

    public function testElementsAreLoadedWithOneQuery(): void
    {
        $this->createParts(20);

        $this->client->enableProfiler();
        $data = $this->requestTable('/en/attachment/list')['data'];
        self::assertStringContainsString('Owner 19', (string) json_encode($data));

        $queries = $this->client->getProfile()->getCollector('db')->getQueries()['default'];
        $part_queries = array_filter($queries, static fn (array $query): bool => preg_match('/ FROM [`"]?parts[`"]? /', (string) $query['sql']) === 1);
        self::assertCount(1, $part_queries);
    }

    public function testPrivatePicturesAreNotShownWithoutPermission(): void
    {
        $em = $this->getEntityManager();
        $path = (string) tempnam(sys_get_temp_dir(), 'partdb');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $attachment = (new PartAttachment())->setName('Private picture');
        $attachment->setAttachmentType($em->getRepository(AttachmentType::class)->findOneBy([]));
        $em->find(Part::class, 1)->addAttachment($attachment);
        self::getContainer()->get(AttachmentSubmitHandler::class)->handleUpload($attachment,
            new AttachmentUpload(file: new UploadedFile($path, 'picture.png', test: true), private: true));
        $em->persist($attachment);
        $em->find(Part::class, 1)->setMasterPictureAttachment($attachment);

        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setPermissionValue('attachments', 'show_private', false)
            ->setPermissionValue('attachments', 'list_attachments', true)
            ->setPermissionValue('parts', 'read', true);
        $em->flush();
        $file = self::getContainer()->get(AttachmentManager::class)->toAbsoluteInternalFilePath($attachment);
        $url = '/en/attachment/'.$attachment->getID().'/view';

        try {
            foreach (['admin' => true, 'user' => false] as $username => $allowed) {
                $this->login($username);
                $content = (string) json_encode($this->requestTable('/en/attachment/list')['data'], JSON_UNESCAPED_SLASHES);
                self::assertStringContainsString('Private picture', $content);
                self::assertSame($allowed, str_contains($content, $url));
                self::assertSame($allowed, str_contains((string) json_encode($this->requestTable('/en/parts')['data'], JSON_UNESCAPED_SLASHES), $url));

                $crawler = $this->client->request('GET', '/en/part/1/info');
                self::assertResponseIsSuccessful();
                self::assertSame($allowed, $crawler->filter('img[src="'.$url.'"]')->count() > 0);
            }
        } finally {
            (new Filesystem())->remove((string) $file);
        }
    }

    public static function urlNameProvider(): \Iterator
    {
        yield 'no path' => ['https://example.com', 'example.com'];
        yield 'only a slash' => ['https://example.com/', 'example.com'];
        yield 'encoded filename' => ['https://example.com/My%20Data.pdf', 'My Data.pdf'];
    }

    #[DataProvider('urlNameProvider')]
    public function testNameIsDeterminedFromURL(string $url, string $expected): void
    {
        $type = $this->getEntityManager()->getRepository(AttachmentType::class)->findOneBy([])->getID();
        $form = $this->client->request('GET', '/en/part/1/edit')->filter('form[name=part_base]')->form();
        $values = $form->getPhpValues();
        $values['part_base']['save'] = '';
        $values['part_base']['attachments'][0] = ['name' => '', 'attachment_type' => (string) $type, 'url' => $url];
        $this->client->request('POST', '/en/part/1/edit', $values);

        self::assertResponseRedirects();
        self::assertSame([$expected], $this->getEntityManager()->find(Part::class, 1)->getAttachments()->map(
            static fn (PartAttachment $attachment): string => $attachment->getName())->toArray());
    }
}
