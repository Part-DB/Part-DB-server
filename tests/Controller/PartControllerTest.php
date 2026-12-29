<?php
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

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Settings\MiscSettings\IpnSuggestSettings;
use App\Entity\InfoProviderSystem\BulkImportJobStatus;
use App\Entity\InfoProviderSystem\BulkInfoProviderImportJob;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\InfoProviderSystem\DTOs\BulkSearchResponseDTO;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

#[Group("slow")]
#[Group("DB")]
final class PartControllerTest extends WebTestCase
{
    use CsrfTokenTestTrait;

    public function testShowPart(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $partRepository = $entityManager->getRepository(Part::class);
        $part = $partRepository->find(1);

        if (!$part) {
            $this->markTestSkipped('Test part with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/' . $part->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testShowPartDisplaysIpnInMainInfo(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $part = $entityManager->getRepository(Part::class)->find(1);
        if (!$part) {
            $this->markTestSkipped('Test part with ID 1 not found in fixtures');
        }

        $part->setIpn('101109.100');
        $entityManager->flush();

        $client->request('GET', '/en/part/' . $part->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#part-info-ipn', '101109.100');

        $part->setIpn(null);
        $entityManager->flush();

        $client->request('GET', '/en/part/' . $part->getId());
        $this->assertSelectorNotExists('#part-info-ipn');
    }

    public function testShowPartWithTimestamp(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $partRepository = $entityManager->getRepository(Part::class);
        $part = $partRepository->find(1);

        if (!$part) {
            $this->markTestSkipped('Test part with ID 1 not found in fixtures');
        }

        $timestamp = time();
        $client->request('GET', "/en/part/{$part->getId()}/info/{$timestamp}");

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testEditPart(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $partRepository = $entityManager->getRepository(Part::class);
        $part = $partRepository->find(1);

        if (!$part) {
            $this->markTestSkipped('Test part with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/' . $part->getId() . '/edit');

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertSelectorExists('form[name="part_base"]');
    }

    public function testEditPartWithBulkJob(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $partRepository = $entityManager->getRepository(Part::class);
        $part = $partRepository->find(1);

        $userRepository = $entityManager->getRepository(User::class);
        $user = $userRepository->findOneBy(['name' => 'admin']);

        if (!$part || !$user) {
            $this->markTestSkipped('Required test data not found in fixtures');
        }

        // Create a bulk job
        $job = new BulkInfoProviderImportJob();
        $job->setCreatedBy($user);
        $job->setPartIds([$part->getId()]);
        $job->setStatus(BulkImportJobStatus::IN_PROGRESS);
        $job->setSearchResults(new BulkSearchResponseDTO([]));

        $entityManager->persist($job);
        $entityManager->flush();

        $client->request('GET', '/en/part/' . $part->getId() . '/edit?jobId=' . $job->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        // Clean up
        $entityManager->remove($job);
        $entityManager->flush();
    }



    public function testNewPart(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $client->request('GET', '/en/part/new');

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertSelectorExists('form[name="part_base"]');
    }

    public function testNewPartWithCategory(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $categoryRepository = $entityManager->getRepository(Category::class);
        $category = $categoryRepository->find(1);

        if (!$category) {
            $this->markTestSkipped('Test category with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/new?category=' . $category->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testNewPartWithFootprint(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $footprintRepository = $entityManager->getRepository(Footprint::class);
        $footprint = $footprintRepository->find(1);

        if (!$footprint) {
            $this->markTestSkipped('Test footprint with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/new?footprint=' . $footprint->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testNewPartWithManufacturer(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $manufacturerRepository = $entityManager->getRepository(Manufacturer::class);
        $manufacturer = $manufacturerRepository->find(1);

        if (!$manufacturer) {
            $this->markTestSkipped('Test manufacturer with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/new?manufacturer=' . $manufacturer->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testNewPartWithStorageLocation(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $storageLocationRepository = $entityManager->getRepository(StorageLocation::class);
        $storageLocation = $storageLocationRepository->find(1);

        if (!$storageLocation) {
            $this->markTestSkipped('Test storage location with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/new?storelocation=' . $storageLocation->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testNewPartWithSupplier(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $supplierRepository = $entityManager->getRepository(Supplier::class);
        $supplier = $supplierRepository->find(1);

        if (!$supplier) {
            $this->markTestSkipped('Test supplier with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/new?supplier=' . $supplier->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testClonePart(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $partRepository = $entityManager->getRepository(Part::class);
        $part = $partRepository->find(1);

        if (!$part) {
            $this->markTestSkipped('Test part with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/' . $part->getId() . '/clone');

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertSelectorExists('form[name="part_base"]');
    }

    public function testMergeParts(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $categoryRepository = $entityManager->getRepository(Category::class);
        $category = $categoryRepository->find(1);

        if (!$category) {
            $this->markTestSkipped('Test category with ID 1 not found in fixtures');
        }

        // Create two test parts
        $targetPart = new Part();
        $targetPart->setName('Same <Target>');
        $targetPart->setCategory($category);

        $otherPart = new Part();
        $otherPart->setName('Same <Other>');
        $otherPart->setCategory($category);

        $entityManager->persist($targetPart);
        $entityManager->persist($otherPart);
        $entityManager->flush();

        $crawler = $client->request('GET', "/en/part/{$targetPart->getId()}/merge/{$otherPart->getId()}");

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertSelectorExists('form[name="part_base"]');

        $mergeController = $crawler->filter('[data-delete-title-html="true"]');
        self::assertCount(1, $mergeController);

        $confirmationTitle = (string) $mergeController->attr('data-delete-title');
        self::assertStringContainsString('<b>Same &lt;Other&gt; (ID: ' . $otherPart->getId() . ')</b>', $confirmationTitle);
        self::assertStringContainsString('<b>Same &lt;Target&gt; (ID: ' . $targetPart->getId() . ')</b>', $confirmationTitle);

        $confirmationMessage = (string) $mergeController->attr('data-delete-message');
        self::assertStringContainsString('<b>Same &lt;Other&gt; (ID: ' . $otherPart->getId() . ')</b>', $confirmationMessage);

        // Clean up
        $entityManager->remove($targetPart);
        $entityManager->remove($otherPart);
        $entityManager->flush();
    }





    public function testMergePartsWithProjectBomEntriesSubmitsWithoutError(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $categoryRepository = $entityManager->getRepository(Category::class);
        $category = $categoryRepository->find(1);

        if (!$category) {
            $this->markTestSkipped('Test category with ID 1 not found in fixtures');
        }

        $targetPart = new Part();
        $targetPart->setName('BOM Merge Target');
        $targetPart->setCategory($category);

        $otherPart = new Part();
        $otherPart->setName('BOM Merge Other');
        $otherPart->setCategory($category);

        $entityManager->persist($targetPart);
        $entityManager->persist($otherPart);

        $projectB = new Project();
        $projectB->setName('BOM Merge Project B');
        $projectC = new Project();
        $projectC->setName('BOM Merge Project C');
        $entityManager->persist($projectB);
        $entityManager->persist($projectC);

        $entryB = (new ProjectBOMEntry())->setQuantity(3.0);
        $projectB->addBomEntry($entryB);
        $otherPart->addProjectBomEntry($entryB);
        $entityManager->persist($entryB);

        $entryC = (new ProjectBOMEntry())->setQuantity(5.0);
        $projectC->addBomEntry($entryC);
        $otherPart->addProjectBomEntry($entryC);
        $entityManager->persist($entryC);

        $entityManager->flush();

        $targetId = $targetPart->getId();
        $otherId = $otherPart->getId();
        $projectBId = $projectB->getId();
        $projectCId = $projectC->getId();

        $crawler = $client->request('GET', "/en/part/{$targetId}/merge/{$otherId}");
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        $form = $crawler->filter('button[name="part_base[save]"]')->form();
        $client->submit($form);

        //The submission must succeed (redirect to the edited part), not throw a DB integrity exception
        $this->assertResponseRedirects();

        //Requesting the client may reset the entity manager, so fetch a fresh reference for the assertions/cleanup
        $entityManager = $client->getContainer()->get('doctrine')->getManager();

        $this->assertNull($entityManager->getRepository(Part::class)->find($otherId));

        $mergedPart = $entityManager->getRepository(Part::class)->find($targetId);
        self::assertNotNull($mergedPart);
        self::assertCount(2, $mergedPart->getProjectBomEntries());

        // Clean up
        $entityManager->remove($mergedPart);
        $entityManager->remove($entityManager->getRepository(Project::class)->find($projectBId));
        $entityManager->remove($entityManager->getRepository(Project::class)->find($projectCId));
        $entityManager->flush();
    }

    public function testMergePartsUsedInSameProjectSubmitsWithoutError(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $categoryRepository = $entityManager->getRepository(Category::class);
        $category = $categoryRepository->find(1);

        if (!$category) {
            $this->markTestSkipped('Test category with ID 1 not found in fixtures');
        }

        $targetPart = new Part();
        $targetPart->setName('BOM Merge Target Same Project');
        $targetPart->setCategory($category);

        $otherPart = new Part();
        $otherPart->setName('BOM Merge Other Same Project');
        $otherPart->setCategory($category);

        $entityManager->persist($targetPart);
        $entityManager->persist($otherPart);

        $project = new Project();
        $project->setName('BOM Merge Shared Project');
        $entityManager->persist($project);

        $entry1 = (new ProjectBOMEntry())->setQuantity(2.0);
        $project->addBomEntry($entry1);
        $targetPart->addProjectBomEntry($entry1);
        $entityManager->persist($entry1);

        $entry2 = (new ProjectBOMEntry())->setQuantity(4.0);
        $project->addBomEntry($entry2);
        $otherPart->addProjectBomEntry($entry2);
        $entityManager->persist($entry2);

        $entityManager->flush();

        $targetId = $targetPart->getId();
        $otherId = $otherPart->getId();
        $projectId = $project->getId();
        $entry2Id = $entry2->getId();

        $crawler = $client->request('GET', "/en/part/{$targetId}/merge/{$otherId}");
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        $form = $crawler->filter('button[name="part_base[save]"]')->form();
        $client->submit($form);

        //The submission must succeed (redirect to the edited part), not throw a DB integrity exception
        $this->assertResponseRedirects();

        //Requesting the client may reset the entity manager, so fetch a fresh reference for the assertions/cleanup
        $entityManager = $client->getContainer()->get('doctrine')->getManager();

        $this->assertNull($entityManager->getRepository(Part::class)->find($otherId));
        $this->assertNull($entityManager->getRepository(ProjectBOMEntry::class)->find($entry2Id));

        $mergedPart = $entityManager->getRepository(Part::class)->find($targetId);
        self::assertNotNull($mergedPart);
        self::assertCount(1, $mergedPart->getProjectBomEntries());
        self::assertSame(6.0, $mergedPart->getProjectBomEntries()->first()->getQuantity());

        // Clean up
        $entityManager->remove($mergedPart);
        $entityManager->remove($entityManager->getRepository(Project::class)->find($projectId));
        $entityManager->flush();
    }

    public function testWithdrawAddMoveToNewLotDoesNotThrow(): void
    {
        // Regression test for a bug where moving stock to a newly created lot (target_id=new)
        // caused a DBAL exception, because "new" was passed straight to EntityManager::find()
        // instead of being recognized as the "create a new lot" sentinel.
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();

        $category = $entityManager->getRepository(Category::class)->find(1);
        $storageLocation = $entityManager->getRepository(StorageLocation::class)->find(1);
        if (!$category || !$storageLocation) {
            $this->markTestSkipped('Required test data not found in fixtures');
        }

        // Create a part with a single lot that we can move stock away from
        $part = new Part();
        $part->setName('Move to new lot test part');
        $part->setCategory($category);

        $sourceLot = new PartLot();
        $sourceLot->setAmount(10);
        $sourceLot->setStorageLocation($storageLocation);
        $part->addPartLot($sourceLot);

        $entityManager->persist($part);
        $entityManager->flush();

        $partId = $part->getId();
        $sourceLotId = $sourceLot->getId();

        // Load the part page first, both to start a session (the CSRF token storage needs one)
        // and to grab the real CSRF token the withdraw/move form would submit.
        $crawler = $client->request('GET', "/en/part/{$partId}");
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $token = (string) $crawler->filter('input[name="_csfr"]')->first()->attr('value');

        $client->request('POST', "/en/part/{$partId}/add_withdraw", [
            'lot_id' => $sourceLotId,
            'target_id' => 'new',
            'amount' => '4',
            'action' => 'move',
            //The real form always submits this field (even when empty), so mirror that here
            'comment' => '',
            'part_lot' => [
                'storage_location' => $storageLocation->getId(),
            ],
            '_csfr' => $token,
        ]);

        // Must not crash with a DB exception (this used to be a 500 error) and instead redirect back to the part page
        $this->assertResponseRedirects();

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();

        $refreshedPart = $entityManager->getRepository(Part::class)->find($partId);
        self::assertNotNull($refreshedPart);
        self::assertCount(2, $refreshedPart->getPartLots(), 'A new part lot should have been created');

        $lots = $refreshedPart->getPartLots();
        $originLot = $lots->filter(static fn (PartLot $lot) => $lot->getId() === $sourceLotId)->first();
        $newLot = $lots->filter(static fn (PartLot $lot) => $lot->getId() !== $sourceLotId)->first();

        self::assertNotFalse($originLot);
        self::assertNotFalse($newLot);
        self::assertSame(6.0, $originLot->getAmount());
        self::assertSame(4.0, $newLot->getAmount());

        // Clean up
        foreach ($refreshedPart->getPartLots() as $lot) {
            $entityManager->remove($lot);
        }
        $entityManager->remove($refreshedPart);
        $entityManager->flush();
    }

    public static function openRedirectProvider(): \Iterator
    {
        yield ['https://evil.example/phish'];
        yield ['https:/evil.example/phish'];
        yield ['https:///evil.example/phish'];
        yield ['//evil.example/phish'];
    }

    #[DataProvider('openRedirectProvider')]
    public function testWithdrawDoesNotRedirectToExternalUrl(string $redirect): void
    {
        //Regression test for an open redirect via the _redirect parameter. The redirect also happens for an
        //amount of zero, so we can test it without modifying anything.
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $client->request('POST', '/en/part/3/add_withdraw', [
            '_csfr' => $this->createCsrfToken($client, 'part_withraw3'),
            'lot_id' => $this->getLotIdOfPart($client, 3),
            'amount' => '0',
            '_redirect' => $redirect,
        ]);

        $this->assertResponseRedirects('/en/part/3/info');
    }

    public function testWithdrawRedirectsToLocalUrl(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $client->request('POST', '/en/part/3/add_withdraw', [
            '_csfr' => $this->createCsrfToken($client, 'part_withraw3'),
            'lot_id' => $this->getLotIdOfPart($client, 3),
            'amount' => '0',
            '_redirect' => '/en/parts?page=2',
        ]);

        $this->assertResponseRedirects('/en/parts?page=2');
    }

    public function testAccessControlForUnauthorizedUser(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'noread');

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $partRepository = $entityManager->getRepository(Part::class);
        $part = $partRepository->find(1);

        if (!$part) {
            $this->markTestSkipped('Test part with ID 1 not found in fixtures');
        }

        $client->request('GET', '/en/part/' . $part->getId());

        // Should either be forbidden or redirected to error page
        $this->assertTrue(
            $client->getResponse()->getStatusCode() === Response::HTTP_FORBIDDEN ||
            $client->getResponse()->isRedirect()
        );
    }

    public function testWithdrawWithInvalidCsrfTokenIsRejected(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $client->request('POST', '/en/part/1/add_withdraw', ['_csfr' => 'invalid']);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('CSRF Token invalid', (string) $client->getResponse()->getContent());
    }

    private function getLotIdOfPart($client, int $partId): int
    {
        $part = $client->getContainer()->get('doctrine')->getManager()->find(Part::class, $partId);
        $lot = $part?->getPartLots()->first();
        self::assertInstanceOf(PartLot::class, $lot);

        return $lot->getID();
    }

    /**
     * The merged part takes over unique values of the other part, which still has them in the database until it is deleted
     */
    public function testMergeTakesOverIpnAndBuiltProject(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');
        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        [$target, $other] = $this->createPartsToMerge($entityManager);

        $other->setIpn('MERGE-IPN-1');
        $other->getEdaInfo()->setKicadSymbol('Device:R');
        $project = new Project();
        $project->setName('Merge Built Project');
        $project->setBuildPart($other);
        $entityManager->persist($project);
        $entityManager->flush();
        [$targetId, $otherId, $projectId] = [$target->getID(), $other->getID(), $project->getID()];
        $entityManager->clear();

        $crawler = $client->request('GET', "/en/part/{$targetId}/merge/{$otherId}");
        $this->assertResponseIsSuccessful();
        $client->submit($crawler->filter('button[name="part_base[save]"]')->form());
        $this->assertResponseRedirects();

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $this->assertNull($entityManager->find(Part::class, $otherId));
        $merged = $entityManager->find(Part::class, $targetId);
        $this->assertSame('MERGE-IPN-1', $merged->getIpn());
        $this->assertSame('Device:R', $merged->getEdaInfo()->getKicadSymbol());
        $this->assertSame($targetId, $entityManager->find(Project::class, $projectId)?->getBuildPart()?->getID());
    }

    public function testMergeTakesOverLotsWithBarcodes(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');
        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        [$target, $other] = $this->createPartsToMerge($entityManager);
        $other->addPartLot((new PartLot())->setAmount(3)->setUserBarcode('MERGE-BARCODE-1'));
        $entityManager->flush();
        [$targetId, $otherId, $lotId] = [$target->getID(), $other->getID(), $other->getPartLots()->first()->getID()];
        $entityManager->clear();

        $crawler = $client->request('GET', "/en/part/{$targetId}/merge/{$otherId}");
        $client->submit($crawler->filter('button[name="part_base[save]"]')->form());
        $this->assertResponseRedirects();

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $this->assertNull($entityManager->find(Part::class, $otherId));
        $lots = $entityManager->getRepository(PartLot::class)->findBy(['user_barcode' => 'MERGE-BARCODE-1']);
        $this->assertCount(1, $lots);
        $this->assertSame($targetId, $lots[0]->getPart()?->getID());

        //The barcode must still be known, when the deleted lot is restored later
        $log = $entityManager->getRepository(ElementDeletedLogEntry::class)
            ->findOneBy(['target_type' => LogTargetType::PART_LOT, 'target_id' => $lotId]);
        $this->assertSame('MERGE-BARCODE-1', $log?->getOldData()['user_barcode'] ?? null);
    }

    public function testMergeStillRejectsTheBarcodeOfAThirdPart(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');
        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        [$target, $other, $third] = $this->createPartsToMerge($entityManager);
        $other->addPartLot((new PartLot())->setAmount(1)->setUserBarcode('MERGE-BARCODE-2'));
        $third->addPartLot((new PartLot())->setAmount(1)->setUserBarcode('MERGE-BARCODE-2'));
        $entityManager->flush();
        [$targetId, $otherId] = [$target->getID(), $other->getID()];
        $entityManager->clear();

        $crawler = $client->request('GET', "/en/part/{$targetId}/merge/{$otherId}");
        $client->submit($crawler->filter('button[name="part_base[save]"]')->form());
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testMergeStillRejectsTheIpnOfAThirdPart(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');
        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        [$target, $other, $third] = $this->createPartsToMerge($entityManager);
        $third->setIpn('MERGE-IPN-2');
        $entityManager->flush();
        [$targetId, $otherId] = [$target->getID(), $other->getID()];
        $entityManager->clear();

        $crawler = $client->request('GET', "/en/part/{$targetId}/merge/{$otherId}");
        $form = $crawler->filter('button[name="part_base[save]"]')->form();
        $form['part_base[ipn]'] = 'MERGE-IPN-2';
        $client->submit($form);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $this->assertNotNull($entityManager->find(Part::class, $otherId));
    }

    public function testMergeOfTwoBuildPartsIsRefused(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');
        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        [$target, $other] = $this->createPartsToMerge($entityManager);
        foreach ([$target, $other] as $part) {
            $project = new Project();
            $project->setName('Project of '.$part->getName());
            $project->setBuildPart($part);
            $entityManager->persist($project);
        }
        $entityManager->flush();

        $client->request('GET', "/en/part/{$target->getID()}/merge/{$other->getID()}");
        $this->assertResponseRedirects("/en/part/{$target->getID()}/info");
        $client->followRedirect();
        $this->assertStringContainsString('both represent the builds of a', (string) $client->getResponse()->getContent());
    }

    public function testMergeOfBuildPartUsedInItsOwnProjectIsRefused(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');
        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        [$target, $other] = $this->createPartsToMerge($entityManager);
        $project = new Project();
        $project->setName('Merge Own Project');
        $project->setBuildPart($other);
        $entry = (new ProjectBOMEntry())->setQuantity(1.0);
        $project->addBomEntry($entry);
        $target->addProjectBomEntry($entry);
        $entityManager->persist($project);
        $entityManager->flush();
        [$targetId, $otherId] = [$target->getID(), $other->getID()];
        $entityManager->clear();

        foreach ([[$targetId, $otherId], [$otherId, $targetId]] as [$a, $b]) {
            $client->request('GET', "/en/part/{$a}/merge/{$b}");
            $this->assertResponseRedirects("/en/part/{$a}/info");
        }
    }

    /**
     * @return Part[]
     */
    private function createPartsToMerge(EntityManagerInterface $entityManager): array
    {
        $category = $entityManager->find(Category::class, 1);
        $parts = [];
        foreach (['Merge Target', 'Merge Other', 'Merge Third'] as $name) {
            $part = new Part();
            $part->setName($name);
            $part->setCategory($category);
            $entityManager->persist($part);
            $parts[] = $part;
        }
        $entityManager->flush();

        return $parts;
    }

    private function loginAsUser($client, string $username): void
    {
        $entityManager = $client->getContainer()->get('doctrine')->getManager();
        $userRepository = $entityManager->getRepository(User::class);
        $user = $userRepository->findOneBy(['name' => $username]);

        if (!$user) {
            $this->markTestSkipped("User {$username} not found");
        }

        $client->loginUser($user);
    }

    public function testPartCanNotBeMergedWithItself(): void
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        $id = static::getContainer()->get('doctrine')->getRepository(Part::class)->findOneBy([])->getID();

        $client->request('GET', "/en/part/$id/merge/$id");
        self::assertResponseRedirects("/en/part/$id/info");

        $client->request('POST', "/en/part/$id/merge/$id");
        self::assertResponseRedirects("/en/part/$id/info");
        self::assertNotNull(static::getContainer()->get('doctrine')->getRepository(Part::class)->find($id));
    }

    public function testClonedPartWithIpnAndBarcodeCanBeSaved(): void
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        $em = static::getContainer()->get('doctrine')->getManager();
        $part = (new Part())->setName('Clone source')->setIpn('CLONE-1')
            ->setCategory($em->getRepository(Category::class)->findOneBy([]));
        $part->addPartLot((new PartLot())->setUserBarcode('CLONE-BARCODE'));
        $em->persist($part);
        $em->flush();
        $id = $part->getID();

        $crawler = $client->request('GET', "/en/part/$id/clone");
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('button[name="part_base[save]"]')->form());
        self::assertResponseRedirects();

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $parts = $em->getRepository(Part::class)->findBy(['name' => 'Clone source'], ['id' => 'ASC']);
        self::assertCount(2, $parts);
        self::assertSame(['CLONE-1', null], [$parts[0]->getIpn(), $parts[1]->getIpn()]);
        self::assertSame('CLONE-BARCODE', $parts[0]->getPartLots()->first()->getUserBarcode());
        self::assertNull($parts[1]->getPartLots()->first()->getUserBarcode());
    }

    public function testClonedPartKeepsIpnIfSuffixIsAppended(): void
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        $client->disableReboot();
        $em = static::getContainer()->get('doctrine')->getManager();
        $part = (new Part())->setName('Clone source')->setIpn('CLONE-1')
            ->setCategory($em->getRepository(Category::class)->findOneBy([]));
        $em->persist($part);
        $em->flush();
        static::getContainer()->get(IpnSuggestSettings::class)->autoAppendSuffix = true;

        $crawler = $client->request('GET', '/en/part/'.$part->getID().'/clone');
        self::assertSame('CLONE-1', $crawler->filter('[name="part_base[ipn]"]')->attr('value'));
    }

    public function testEditPartWithoutButtonNameRedirects(): void
    {
        $client = static::createClient();
        $this->loginAsUser($client, 'admin');

        $form = $client->request('GET', '/en/part/1/edit')->filter('form[name="part_base"]')->form();
        //The values do not contain a button, e.g. like when a script submits the form
        $client->request('POST', $form->getUri(), $form->getPhpValues());

        $this->assertResponseRedirects('/en/part/1/edit');
    }
}
