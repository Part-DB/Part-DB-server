<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\AccessMethod;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
use App\Services\Attachments\AttachmentPathResolver;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * The files of attachments are not part of the log, so they can not be restored by undoing a change.
 */
#[Group("slow")]
#[Group("DB")]
final class LogUndoAttachmentTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var array<string, string> The absolute paths of the files by their names */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        foreach (array_filter($this->files, is_file(...)) as $file) {
            unlink($file);
        }
        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return string The path of the new file, like it is saved in the database
     */
    private function createFile(string $name): string
    {
        $resolver = self::getContainer()->get(AttachmentPathResolver::class);
        $this->files[$name] = $resolver->getMediaPath().'/undo-test-'.uniqid($name, true).'.txt';
        file_put_contents($this->files[$name], $name);

        return $resolver->realPathToPlaceholder($this->files[$name]);
    }

    /**
     * Creates a part with an attachment, whose file and name are changed by another request one hour later.
     *
     * @param  bool  $shared Whether the old file is also used by another attachment, and is therefore kept
     * @param  string|null  $old_url If given, the attachment only had this URL at first, and no file
     * @return array{int, int, int} The IDs of the attachment, the creation of the part, and an entry of the second request
     */
    private function replaceFile(bool $shared = false, ?string $old_url = null): array
    {
        $new = fn(): PartAttachment => (new PartAttachment())->setName('Old')->setAttachmentType($this->em()->find(AttachmentType::class, 1));
        $part = (new Part())->setName('Part')->setCategory($this->em()->find(Category::class, 1));
        $attachment = $new()->setExternalPath($old_url)->setInternalPath($old_url === null ? $this->createFile('old') : null)->setFilename('old.txt');
        $part->addAttachment($attachment);
        if ($shared) {
            $part->addAttachment($new()->setName('Other')->setInternalPath($attachment->getInternalPath()));
        }
        $this->em()->persist($part);
        $this->em()->flush();
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :time')
            ->setParameter('time', new \DateTimeImmutable('-1 hour'), 'datetime_immutable')->execute();
        $last = (int) $this->em()->createQuery('SELECT MAX(l.id) FROM '.AbstractLogEntry::class.' l')->getSingleScalarResult();

        $attachment->setName('New')->setExternalPath(null)->setInternalPath($this->createFile('new'))->setFilename('new.txt');
        $this->em()->flush();
        self::assertSame($shared, $old_url === null && is_file($this->files['old']));
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.request_id = :request, l.access_method = :method WHERE l.id > :id')
            ->setParameter('request', Uuid::v7(), 'uuid')->setParameter('method', AccessMethod::WEB)->setParameter('id', $last)->execute();

        $created = $this->em()->getRepository(ElementCreatedLogEntry::class)
            ->findOneBy(['target_type' => LogTargetType::PART, 'target_id' => $part->getID()])->getID();
        $ids = [$attachment->getID(), $created, $last + 1];
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        return $ids;
    }

    /**
     * @return Crawler The preview, which was confirmed
     */
    private function undo(string $mode, int $created, int $edited): Crawler
    {
        $crawler = match ($mode) {
            'request' => $this->client->request('GET', '/en/log/undo_request', ['entry' => $edited, 'redirect_back' => '/en/']),
            'revert' => $this->client->request('GET', '/en/log/undo', ['revert' => $created, 'redirect_back' => '/en/']),
            'undo' => $this->client->request('GET', '/en/log/undo', ['undo' => $this->em()->getRepository(ElementEditedLogEntry::class)
                ->findOneBy(['target_type' => LogTargetType::ATTACHMENT], ['id' => 'DESC'])->getID(), 'redirect_back' => '/en/']),
        };
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action*="/log/undo"] button')->form());
        self::assertResponseRedirects();
        $this->em()->clear();

        return $crawler;
    }

    #[TestWith(['request', 'log.undo.request.skipped.file_missing'])]
    #[TestWith(['revert', 'log.undo.file_kept'])]
    #[TestWith(['undo', 'log.undo.file_kept'])]
    public function testCurrentFileIsKeptIfTheOldOneWasDeleted(string $mode, string $message): void
    {
        [$id, $created, $edited] = $this->replaceFile();

        $preview = $this->undo($mode, $created, $edited);

        self::assertFileExists($this->files['new']);
        $attachment = $this->em()->find(PartAttachment::class, $id);
        self::assertSame(['Old', 'new.txt'], [$attachment->getName(), $attachment->getFilename()]);
        self::assertStringEndsWith(basename($this->files['new']), $attachment->getInternalPath());
        self::assertStringContainsString(self::getContainer()->get('translator')->trans($message, locale: 'en'), $preview->text());
    }

    /**
     * The attachment had no file in between, which must not be the result of the revert.
     */
    public function testCurrentFileIsKeptAfterMultipleChanges(): void
    {
        [$id, $created, $edited] = $this->replaceFile();
        $attachment = $this->em()->find(PartAttachment::class, $id);
        $attachment->setExternalPath('https://example.com/link.txt')->setInternalPath(null)->setFilename(null);
        $this->em()->flush();
        $attachment->setExternalPath(null)->setInternalPath($this->createFile('newest'))->setFilename('newest.txt');
        $this->em()->flush();
        $this->em()->clear();

        $this->undo('revert', $created, $edited);

        self::assertFileExists($this->files['newest']);
        $attachment = $this->em()->find(PartAttachment::class, $id);
        self::assertSame(['Old', 'newest.txt', null], [$attachment->getName(), $attachment->getFilename(), $attachment->getExternalPath()]);
        self::assertStringEndsWith(basename($this->files['newest']), $attachment->getInternalPath());
    }

    #[TestWith(['request'])]
    #[TestWith(['revert'])]
    #[TestWith(['undo'])]
    public function testOldFileIsUsedAgainIfItStillExists(string $mode): void
    {
        [$id, $created, $edited] = $this->replaceFile(shared: true);

        $this->undo($mode, $created, $edited);

        self::assertFileExists($this->files['old']);
        $attachment = $this->em()->find(PartAttachment::class, $id);
        self::assertSame(['Old', 'old.txt'], [$attachment->getName(), $attachment->getFilename()]);
        self::assertStringEndsWith(basename($this->files['old']), $attachment->getInternalPath());
    }

    /**
     * The attachment has all of its old data again, as it had no file before.
     */
    #[TestWith(['request'])]
    #[TestWith(['revert'])]
    #[TestWith(['undo'])]
    public function testUploadToLinkIsUndone(string $mode): void
    {
        [$id, $created, $edited] = $this->replaceFile(old_url: 'https://example.com/old.txt');

        $this->undo($mode, $created, $edited);

        $attachment = $this->em()->find(PartAttachment::class, $id);
        self::assertSame(['https://example.com/old.txt', null], [$attachment->getExternalPath(), $attachment->getInternalPath()]);
    }
}
