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
use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

#[Group('slow')]
#[Group('DB')]
final class ManufacturerLeadTimeControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $admin = $this->em->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $this->client->loginUser($admin);
    }

    private function createPart(): Part
    {
        $category = new Category();
        $category->setName('Lead time test');
        $this->em->persist($category);

        $part = new Part();
        $part->setName('Lead time test part');
        $part->setCategory($category);
        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }

    public function testPartEditFormSavesTheLeadTime(): void
    {
        $part = $this->createPart();

        $crawler = $this->client->request('GET', '/en/part/' . $part->getID() . '/edit');
        $this->assertResponseIsSuccessful();
        //Submitted with the save button, as the controller decides by it where to redirect to
        $form = $crawler->filter('[name="part_base[save]"]')->form();
        $form['part_base[manufacturerLeadTimeWeeks]'] = '26';
        $form['part_base[manufacturerLeadTimeNote]'] = 'Quotation of the manufacturer';
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $this->em->clear();
        $part = $this->em->find(Part::class, $part->getID());
        $this->assertSame(26, $part->getManufacturerLeadTimeWeeks());
        $this->assertSame('Quotation of the manufacturer', $part->getManufacturerLeadTimeNote());

        //Shown in the extended information on the info page
        $this->client->request('GET', '/en/part/' . $part->getID());
        $this->assertResponseIsSuccessful();
        $this->assertAnySelectorTextContains('td', '26 weeks');
        $this->assertAnySelectorTextContains('td', 'Quotation of the manufacturer');
    }

    public function testNegativeLeadTimeIsRejected(): void
    {
        $part = $this->createPart();

        $crawler = $this->client->request('GET', '/en/part/' . $part->getID() . '/edit');
        $form = $crawler->filter('[name="part_base[save]"]')->form();
        $form['part_base[manufacturerLeadTimeWeeks]'] = '-1';
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->em->clear();
        $this->assertNull($this->em->find(Part::class, $part->getID())->getManufacturerLeadTimeWeeks());
    }

    public function testTheLeadTimeIsAvailableInTheApi(): void
    {
        $part = $this->createPart();
        $part->setManufacturerLeadTimeWeeks(12)->setManufacturerLeadTimeNote('Note');

        $data = self::getContainer()->get(NormalizerInterface::class)->normalize($part, 'json', ['groups' => ['part:read']]);
        $this->assertSame(12, $data['manufacturerLeadTimeWeeks']);
        $this->assertSame('Note', $data['manufacturerLeadTimeNote']);
    }

    public function testBomTableShowsLeadTimeAndSecuredSupply(): void
    {
        $part = $this->createPart();
        $part->setManufacturerLeadTimeWeeks(40);
        $part->setSupplySecuredUntil(new \DateTimeImmutable('2029-12-31', new \DateTimeZone('UTC')));

        $project = new Project();
        $project->setName('Lead time BOM test');
        $project->addBomEntry((new ProjectBOMEntry())->setPart($part)->setQuantity(2));
        //An entry without a part must not break the columns of the part
        $project->addBomEntry((new ProjectBOMEntry())->setName('Unlinked')->setQuantity(1));
        $this->em->persist($project);
        $this->em->flush();

        $this->client->request('POST', '/en/project/' . $project->getID() . '/info',
            ['_dt' => 'dt', 'draw' => 1, 'start' => 0, 'length' => 10]);
        $this->assertResponseIsSuccessful();
        $rows = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
        $this->assertCount(2, $rows);

        $leadTimes = array_map(static fn (array $row): string => trim(strip_tags((string) $row['manufacturerLeadTime'])), $rows);
        $this->assertContains('40 wk.', $leadTimes);
        $this->assertContains('', $leadTimes);
        $dates = implode(' ', array_column($rows, 'supplySecuredUntil'));
        $this->assertStringContainsString('2029', $dates);
    }
}
