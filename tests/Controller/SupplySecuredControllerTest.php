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
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

#[Group('slow')]
#[Group('DB')]
final class SupplySecuredControllerTest extends WebTestCase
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
        $category->setName('Supply secured test');
        $this->em->persist($category);

        $part = new Part();
        $part->setName('Supply secured test part');
        $part->setCategory($category);
        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }

    public function testPartEditFormSavesTheSecuredSupply(): void
    {
        $part = $this->createPart();

        $crawler = $this->client->request('GET', '/en/part/' . $part->getID() . '/edit');
        $this->assertResponseIsSuccessful();
        //Submitted with the save button, as the controller decides by it where to redirect to
        $form = $crawler->filter('[name="part_base[save]"]')->form();
        $form['part_base[supplySecuredUntil]'] = '2029-12-31';
        $form['part_base[supplySecuredNote]'] = 'Own stock of 5000 pcs';
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $this->em->clear();
        $part = $this->em->find(Part::class, $part->getID());
        $this->assertSame('2029-12-31', $part->getSupplySecuredUntil()?->format('Y-m-d'));
        $this->assertSame('Own stock of 5000 pcs', $part->getSupplySecuredNote());

        //Shown on the info page in the sidebar and in the extended information
        $this->client->request('GET', '/en/part/' . $part->getID());
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.badge:contains("Supply secured until")');
        $this->assertAnySelectorTextContains('td', 'Own stock of 5000 pcs');
    }

    public function testExpiredSecuredSupplyIsHighlighted(): void
    {
        $part = $this->createPart();
        $part->setSupplySecuredUntil(new \DateTimeImmutable('2020-01-31', new \DateTimeZone('UTC')));
        $this->em->flush();

        $this->client->request('GET', '/en/part/' . $part->getID());
        $this->assertSelectorExists('.badge.text-bg-warning:contains("Supply secured until")');
    }

    public function testProjectEditFormSavesTheSecuredSupply(): void
    {
        $project = new Project();
        $project->setName('Supply secured test project');
        $this->em->persist($project);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/en/project/' . $project->getID() . '/edit');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="project_admin_form"]')->form([
            'project_admin_form[supplySecuredUntil]' => '2028-06-30',
            'project_admin_form[supplySecuredNote]' => 'Secured by the manufacturing partner',
        ]);
        $this->client->submit($form);
        //The admin pages show the form again after saving
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.is-invalid');

        $this->em->clear();
        $project = $this->em->find(Project::class, $project->getID());
        $this->assertSame('2028-06-30', $project->getSupplySecuredUntil()?->format('Y-m-d'));
        $this->assertSame('Secured by the manufacturing partner', $project->getSupplySecuredNote());

        $this->client->request('GET', '/en/project/' . $project->getID() . '/info');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.badge.text-bg-info', 'Supply secured until');
        $this->assertSelectorTextContains('body', 'Secured by the manufacturing partner');
    }

    public function testANoteWithoutDateIsShownForProjects(): void
    {
        $project = new Project();
        $project->setName('Supply secured note test project');
        $project->setSupplySecuredNote('The stock of the partner is used up');
        $this->em->persist($project);
        $this->em->flush();

        $this->client->request('GET', '/en/project/' . $project->getID() . '/info');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'The stock of the partner is used up');
        $this->assertSelectorNotExists('.badge:contains("Supply secured until")');
    }

    public function testTheSecuredSupplyIsAvailableInTheApi(): void
    {
        $part = $this->createPart();
        $part->setSupplySecuredUntil(new \DateTimeImmutable('2029-12-31', new \DateTimeZone('UTC')));
        $part->setSupplySecuredNote('Note');

        $normalizer = self::getContainer()->get(NormalizerInterface::class);
        $data = $normalizer->normalize($part, 'json', ['groups' => ['part:read']]);
        $this->assertStringStartsWith('2029-12-31', $data['supplySecuredUntil']);
        $this->assertSame('Note', $data['supplySecuredNote']);

        $project = new Project();
        $project->setName('Supply secured API test project');
        $project->setSupplySecuredUntil(new \DateTimeImmutable('2028-06-30', new \DateTimeZone('UTC')));
        $this->em->persist($project);
        $this->em->flush();
        $data = $normalizer->normalize($project, 'json', ['groups' => ['project:read']]);
        $this->assertStringStartsWith('2028-06-30', $data['supplySecuredUntil']);
    }
}
