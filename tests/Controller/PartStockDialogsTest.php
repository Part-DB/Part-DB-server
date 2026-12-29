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

use App\Entity\Parts\Category;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\LogSystem\EventCommentType;
use App\Settings\SystemSettings\HistorySettings;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tests the stock dialogs and the shown stock and order information on the info pages of parts and projects.
 */
#[Group('slow')]
#[Group('DB')]
final class PartStockDialogsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->client->loginUser($this->em->getRepository(User::class)->findOneBy(['name' => 'admin']));
    }

    public function testFullLotIsNotPreselectedAsMoveTarget(): void
    {
        $location = (new StorageLocation())->setName('Full location')->setIsFull(true);
        $this->em->persist($location);
        $part = $this->createPart();
        $full = $this->addLot($part, 5)->setStorageLocation($location);
        $source = $this->addLot($part, 5);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/en/part/'.$part->getID().'/info');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#modal_target_radio_'.$full->getID().'[disabled]');
        self::assertSelectorNotExists('input[name="target_id"][disabled][checked]');

        //If no target was selected, a proper message has to be shown and nothing must be moved
        $this->client->request('POST', '/en/part/'.$part->getID().'/add_withdraw', [
            '_csfr' => $crawler->filter('#withdraw-modal input[name="_csfr"]')->attr('value'),
            'lot_id' => $source->getID(),
            'action' => 'move',
            'amount' => '1',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertStringContainsString('No target', (string) $this->client->getResponse()->getContent());

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertSame(5.0, $em->find(PartLot::class, $source->getID())->getAmount());
    }

    public function testRequiredComments(): void
    {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $settingsManager->get(HistorySettings::class);
        $settings->enforceComments = [EventCommentType::PART_STOCK_OPERATION, EventCommentType::DATASTRUCTURE_DELETE];
        $settingsManager->save($settings);

        $part = $this->createPart();
        $this->addLot($part, 5);
        $entry = $this->createProjectWith($part);
        $this->em->flush();

        $this->client->request('GET', '/en/part/'.$part->getID().'/info');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#withdraw-modal input[name="comment"][required]');
        self::assertSelectorExists('#stocktake-modal input[name="comment"][required]');

        $this->client->request('GET', '/en/project/'.$entry->getProject()->getID().'/bom/'.$entry->getID().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#delete_log_comment[required]');
    }

    public function testSupplierLinkWithoutPartNumberHasText(): void
    {
        $part = $this->createPart();
        $orderdetail = (new Orderdetail())
            ->setSupplier($this->em->getRepository(Supplier::class)->findOneBy([]))
            ->setSupplierProductUrl('https://shop.example.com/item');
        $part->addOrderdetail($orderdetail);
        $this->em->flush();

        $this->client->request('GET', '/en/part/'.$part->getID().'/info');
        self::assertSelectorTextSame('a[href="https://shop.example.com/item"]', $part->getName());
    }

    public function testStockIsShownWithUnit(): void
    {
        $unit = (new MeasurementUnit())->setName('Meter')->setUnit('m')->setIsInteger(false);
        $this->em->persist($unit);

        $part = $this->createPart()->setPartUnit($unit);
        $this->addLot($part, 2.5)->setExpirationDate(new \DateTimeImmutable('-1 year'));
        $this->addLot($part, 7.5);
        $project = $this->createProjectWith($part)->getProject();
        $project->setBuildPart($part);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/en/part/'.$part->getID().'/info');
        self::assertMatchesRegularExpression('/\(\+2\.50\s*m\)/u', $crawler->text());

        $this->client->request('GET', '/en/project/'.$project->getID().'/info');
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextSame('a[href="/en/part/'.$part->getID().'/info"]', '7.50 m');
    }

    private function createPart(): Part
    {
        $part = (new Part())->setName('Dialog test part')
            ->setCategory($this->em->getRepository(Category::class)->findOneBy([]));
        $this->em->persist($part);

        return $part;
    }

    private function addLot(Part $part, float $amount): PartLot
    {
        $lot = new PartLot();
        $part->addPartLot($lot);
        $lot->setAmount($amount);

        return $lot;
    }

    private function createProjectWith(Part $part): ProjectBOMEntry
    {
        $entry = (new ProjectBOMEntry())->setPart($part)->setQuantity(1);
        $project = (new Project())->setName('Dialog test project');
        $project->addBomEntry($entry);
        $this->em->persist($project);

        return $entry;
    }
}
