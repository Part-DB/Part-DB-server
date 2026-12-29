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

namespace App\Tests\Command;

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Part;
use App\Entity\PriceInformations\Currency;
use App\Services\Tools\ExchangeRateUpdater;
use App\Settings\SystemSettings\AttachmentsSettings;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Group('DB')]
final class MaintenanceCommandsTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testExchangeRateUpdateReportsFailures(): void
    {
        $updater = $this->createStub(ExchangeRateUpdater::class);
        $updater->method('update')->willReturnCallback(static function (Currency $currency): Currency {
            if ($currency->getIsoCode() === 'CHF') {
                throw new \RuntimeException('Not supported');
            }
            return $currency->setExchangeRate(BigDecimal::of('0.5'));
        });
        self::getContainer()->set(ExchangeRateUpdater::class, $updater);

        foreach ($this->entityManager->getRepository(Currency::class)->findAll() as $currency) {
            $this->entityManager->remove($currency);
        }
        $this->entityManager->flush();
        $this->createCurrency('CHF');

        $command = 'partdb:currencies:update-exchange-rates';
        //Nothing could be updated
        self::assertSame(Command::FAILURE, $this->executeCommand($command)->getStatusCode());

        //A currency which is not supported by the provider must not let the cronjob fail forever
        $currency = $this->createCurrency('USD');
        self::assertSame(Command::SUCCESS, $this->executeCommand($command)->getStatusCode());

        self::assertSame(Command::FAILURE, $this->executeCommand($command, ['iso_code' => ['USD', 'CHF']])->getStatusCode());
        $tester = $this->executeCommand($command, ['iso_code' => ['USD', 'QQQ']]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('QQQ', $tester->getDisplay());

        $currency->setExchangeRate(BigDecimal::of('2'));
        self::assertSame(Command::SUCCESS, $this->executeCommand($command, ['iso_code' => ['usd']])->getStatusCode());
        self::assertSame(0.5, $currency->getExchangeRate()?->toFloat());
    }

    public function testBBCodeOfFootprintsAndMultipleLinesIsConverted(): void
    {
        $footprint = new Footprint();
        $footprint->setName('BBCode');
        $footprint->setComment('[b]bold[/b]');
        $category = new Category();
        $category->setName('BBCode');
        $category->setComment("[b]first\nsecond[/b]");
        $this->entityManager->persist($footprint);
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        $this->executeCommand('partdb:migrations:convert-bbcode')->assertCommandIsSuccessful();

        self::assertSame('**bold**', $footprint->getComment());
        self::assertStringNotContainsString('[b]', $category->getComment());
        self::assertStringContainsString('second', $category->getComment());
    }

    public function testSVGSanitizationContinuesAfterBrokenFiles(): void
    {
        $command = 'partdb:attachments:sanitize-svg';
        $folder = self::$kernel->getProjectDir().'/public/media/test_sanitize_'.bin2hex(random_bytes(4));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        mkdir($folder);

        try {
            foreach (['empty.svg' => '', 'UPPER.SVG' => $svg, 'last.svg' => $svg] as $name => $content) {
                file_put_contents($folder.'/'.$name, $content);
                $this->createAttachment()->setInternalPath('%MEDIA%/'.basename($folder).'/'.$name);
            }
            $this->entityManager->flush();

            self::assertSame(Command::SUCCESS, $this->executeCommand($command, inputs: ['yes'])->getStatusCode());
            self::assertStringNotContainsString('<script', (string) file_get_contents($folder.'/UPPER.SVG'));
            self::assertStringNotContainsString('<script', (string) file_get_contents($folder.'/last.svg'));
        } finally {
            array_map(unlink(...), glob($folder.'/*'));
            rmdir($folder);
        }
    }

    public function testFailedDownloadsAreReported(): void
    {
        self::getContainer()->get(AttachmentsSettings::class)->allowDownloads = true;
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new MockResponse('', ['http_code' => 404])));
        $this->createAttachment()->setExternalPath('https://example.invalid/file.pdf');
        $this->entityManager->flush();

        self::assertSame(Command::FAILURE, $this->executeCommand('partdb:attachments:download', inputs: ['yes'])->getStatusCode());
    }

    private function createCurrency(string $code): Currency
    {
        $currency = new Currency();
        $currency->setName($code);
        $currency->setIsoCode($code);
        $this->entityManager->persist($currency);
        $this->entityManager->flush();

        return $currency;
    }

    private function createAttachment(): PartAttachment
    {
        $attachment = new PartAttachment();
        $attachment->setName('Test');
        $attachment->setAttachmentType($this->entityManager->getRepository(AttachmentType::class)->findOneBy([]));
        $this->entityManager->getRepository(Part::class)->findOneBy([])->addAttachment($attachment);
        $this->entityManager->persist($attachment);

        return $attachment;
    }

    private function executeCommand(string $name, array $input = [], array $inputs = []): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($name));
        $tester->setInputs($inputs);
        $tester->execute($input);

        return $tester;
    }
}
