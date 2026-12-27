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
namespace App\Tests\Services\EntityMergers\Mergers;

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\AssociationType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartAssociation;
use App\Entity\Parts\PartCustomState;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Currency;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Services\EntityMergers\Mergers\PartMerger;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PartMergerTest extends KernelTestCase
{

    /** @var PartMerger|null  */
    protected ?PartMerger $merger = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->merger = self::getContainer()->get(PartMerger::class);
    }

    public function testTheNoteOfTheSecuredSupplyStaysWithItsDate(): void
    {
        $create = static fn(?string $date, string $note): Part => (new Part())
            ->setSupplySecuredUntil($date !== null ? new \DateTimeImmutable($date) : null)->setSupplySecuredNote($note);

        //The note of the other part belongs to another date
        $merged = $this->merger->merge($create('2028-01-31', ''), $create('2029-12-31', 'Stock of the partner'));
        $this->assertSame('2028-01-31', $merged->getSupplySecuredUntil()?->format('Y-m-d'));
        $this->assertSame('', $merged->getSupplySecuredNote());

        $merged = $this->merger->merge($create(null, ''), $create('2029-12-31', 'Stock of the partner'));
        $this->assertSame('2029-12-31', $merged->getSupplySecuredUntil()?->format('Y-m-d'));
        $this->assertSame('Stock of the partner', $merged->getSupplySecuredNote());
    }

    public function testTheNoteOfTheLeadTimeStaysWithItsLeadTime(): void
    {
        $create = static fn(?int $weeks, string $note): Part => (new Part())
            ->setManufacturerLeadTimeWeeks($weeks)->setManufacturerLeadTimeNote($note);

        $merged = $this->merger->merge($create(12, ''), $create(30, 'Quotation'));
        $this->assertSame(12, $merged->getManufacturerLeadTimeWeeks());
        $this->assertSame('', $merged->getManufacturerLeadTimeNote());

        $merged = $this->merger->merge($create(null, ''), $create(30, 'Quotation'));
        $this->assertSame(30, $merged->getManufacturerLeadTimeWeeks());
        $this->assertSame('Quotation', $merged->getManufacturerLeadTimeNote());
    }

    public function testMergeOfEntityRelations(): void
    {
        $category = new Category();
        $footprint = new Footprint();
        $manufacturer1 = new Manufacturer();
        $manufacturer2 = new Manufacturer();
        $unit = new MeasurementUnit();
        $customState = new PartCustomState();

        $part1 = (new Part())
            ->setCategory($category)
            ->setManufacturer($manufacturer1);

        $part2 = (new Part())
            ->setFootprint($footprint)
            ->setManufacturer($manufacturer2)
            ->setPartUnit($unit)
            ->setPartCustomState($customState);

        $merged = $this->merger->merge($part1, $part2);
        $this->assertSame($merged, $part1);
        $this->assertSame($category, $merged->getCategory());
        $this->assertSame($footprint, $merged->getFootprint());
        $this->assertSame($manufacturer1, $merged->getManufacturer());
        $this->assertSame($unit, $merged->getPartUnit());
        $this->assertSame($customState, $merged->getPartCustomState());
    }

    public function testMergeOfTags(): void
    {
        $part1 = (new Part())
            ->setTags('tag1,tag2,tag3');

        $part2 = (new Part())
            ->setTags('tag2,tag3,tag4');

        $merged = $this->merger->merge($part1, $part2);
        $this->assertSame($merged, $part1);
        $this->assertSame('tag1,tag2,tag3,tag4', $merged->getTags());
    }

    public function testMergeOfBoolFields(): void
    {
        $part1 = (new Part())
            ->setFavorite(false)
            ->setNeedsReview(true);

        $part2 = (new Part())
            ->setFavorite(true)
            ->setNeedsReview(false);

        $merged = $this->merger->merge($part1, $part2);
        //Favorite and needs review should be true, as it is true in one of the parts
        $this->assertTrue($merged->isFavorite());
        $this->assertTrue($merged->isNeedsReview());
    }

    public function testMergeOfAssociatedPartsAsOther(): void
    {
        //Part1 is associated with part2 and part3:
        $part1 = (new Part())
            ->setName('part1');
        $part2 = (new Part())
            ->setName('part2');
        $part3 = (new Part())
            ->setName('part3');

        $association1 = (new PartAssociation())
            ->setOther($part2)
            ->setType(AssociationType::COMPATIBLE);

        $association2 = (new PartAssociation())
            ->setOther($part2)
            ->setType(AssociationType::SUPERSEDES);

        $association3 = (new PartAssociation())
            ->setOther($part3)
            ->setType(AssociationType::SUPERSEDES);

        $part1->addAssociatedPartsAsOwner($association1);
        $part1->addAssociatedPartsAsOwner($association2);
        $part1->addAssociatedPartsAsOwner($association3);
        //Fill the other side of the association manually, as we have no entity manager
        $part2->getAssociatedPartsAsOther()->add($association1);
        $part2->getAssociatedPartsAsOther()->add($association2);
        $part3->getAssociatedPartsAsOther()->add($association3);

        //Now we merge part2 into part3:
        $merged = $this->merger->merge($part3, $part2);
        $this->assertSame($merged, $part3);

        //Now part1 should have 4 associations, 2 with part2 and 2 with part3
        $this->assertCount(4, $part1->getAssociatedPartsAsOwner());
        $this->assertCount(2, $part1->getAssociatedPartsAsOwner()->filter(fn(PartAssociation $a) => $a->getOther() === $part2));
        $this->assertCount(2, $part1->getAssociatedPartsAsOwner()->filter(fn(PartAssociation $a) => $a->getOther() === $part3));
    }

    /**
     * This test also functions as test for EntityMergerHelperTrait::mergeCollections() so its pretty long.
     * @return void
     */
    public function testMergeOfPartLots(): void
    {
        $lot1 = (new PartLot())->setAmount(2)->setNeedsRefill(true);
        $lot2 = (new PartLot())->setInstockUnknown(true)->setUserBarcode('test');
        $lot3 = (new PartLot())->setDescription('lot3')->setAmount(3);
        $lot4 = (new PartLot())->setDescription('lot4')->setComment('comment');

        $part1 = (new Part())
            ->setName('Part 1')
            ->addPartLot($lot1)
            ->addPartLot($lot2);

        $part2 = (new Part())
            ->setName('Part 2')
            ->addPartLot($lot3)
            ->addPartLot($lot4);

        $merged = $this->merger->merge($part1, $part2);

        $this->assertInstanceOf(Part::class, $merged);
        //We should now have all 4 lots
        $this->assertCount(4, $merged->getPartLots());

        //The existing lots should be the same instance as before
        $this->assertSame($lot1, $merged->getPartLots()->get(0));
        $this->assertSame($lot2, $merged->getPartLots()->get(1));
        //While the new lots should be new instances
        $this->assertNotSame($lot3, $merged->getPartLots()->get(2));
        $this->assertNotSame($lot4, $merged->getPartLots()->get(3));

        //But the new lots, should be assigned to the target part and contain the same info
        $clone3 = $merged->getPartLots()->get(2);
        $clone4 = $merged->getPartLots()->get(3);
        $this->assertInstanceOf(PartLot::class, $clone3);
        $this->assertSame($merged, $clone3->getPart());
        $this->assertInstanceOf(PartLot::class, $clone4);
        $this->assertSame($merged, $clone4->getPart());

    }
    
    public function testMergeOfProjectBomEntries(): void
    {
        $projectA = (new Project())->setName('Project A');
        $projectB = (new Project())->setName('Project B');
        $projectC = (new Project())->setName('Project C');

        $part1 = (new Part())->setName('Part 1');
        $part2 = (new Part())->setName('Part 2');

        //Part 1 is used in project A
        $entryA = (new ProjectBOMEntry())->setQuantity(2.0);
        $projectA->addBomEntry($entryA);
        $part1->addProjectBomEntry($entryA);

        //Part 2 is used in project B and project C
        $entryB = (new ProjectBOMEntry())->setQuantity(3.0);
        $entryC = (new ProjectBOMEntry())->setQuantity(5.0);
        $projectB->addBomEntry($entryB);
        $projectC->addBomEntry($entryC);
        $part2->addProjectBomEntry($entryB);
        $part2->addProjectBomEntry($entryC);

        $merged = $this->merger->merge($part1, $part2);
        $this->assertSame($merged, $part1);

        //The merged part should now be used in all 3 projects
        $this->assertCount(3, $merged->getProjectBomEntries());
        //Project A was already using the target part, so its entry is untouched
        $this->assertSame($entryA, $merged->getProjectBomEntries()->get(0));
        $this->assertCount(1, $projectA->getBomEntries());
        $this->assertSame($entryA, $projectA->getBomEntries()->first());

        //The project B/C BOM entries are not cloned, they are just re-pointed to the target part in place
        $this->assertSame($entryB, $merged->getProjectBomEntries()->get(1));
        $this->assertSame($entryC, $merged->getProjectBomEntries()->get(2));
        $this->assertSame($projectB, $entryB->getProject());
        $this->assertSame($projectC, $entryC->getProject());
        $this->assertSame($merged, $entryB->getPart());
        $this->assertSame($merged, $entryC->getPart());

        //The projects' BOM entry collections are untouched, since the entry itself now just points to the new part
        $this->assertCount(1, $projectB->getBomEntries());
        $this->assertSame($entryB, $projectB->getBomEntries()->first());

        $this->assertCount(1, $projectC->getBomEntries());
        $this->assertSame($entryC, $projectC->getBomEntries()->first());

        //The other part must no longer reference the migrated entries in memory, so a subsequent deletion of it
        //(via the part-deletion listener) doesn't unlink/rename them again
        $this->assertCount(0, $part2->getProjectBomEntries());
    }

    public function testMergeOfProjectBomEntriesSameProjectQuantitiesAreSummed(): void
    {
        $project = (new Project())->setName('Shared project');

        $part1 = (new Part())->setName('Part 1');
        $part2 = (new Part())->setName('Part 2');

        $entry1 = (new ProjectBOMEntry())->setQuantity(2.0)
            ->setName('name1')->setMountnames('U1,U2')->setComment('comment1');
        $entry2 = (new ProjectBOMEntry())->setQuantity(4.0)
            ->setName('name2')->setMountnames('U3,U4')->setComment('comment2');
        $project->addBomEntry($entry1);
        $project->addBomEntry($entry2);
        $part1->addProjectBomEntry($entry1);
        $part2->addProjectBomEntry($entry2);

        $merged = $this->merger->merge($part1, $part2);

        //The old, now-redundant BOM entry should have been removed from the project
        $this->assertCount(1, $project->getBomEntries());
        $this->assertSame($entry1, $project->getBomEntries()->first());

        //Both entries reference the same project, so they should be merged into a single entry with summed quantity
        $this->assertCount(1, $merged->getProjectBomEntries());
        $mergedEntry = $merged->getProjectBomEntries()->get(0);
        $this->assertSame(6.0, $mergedEntry->getQuantity());
        //The names, mountnames and comments should be merged too, so no information is lost
        $this->assertSame('name1 / name2', $mergedEntry->getName());
        $this->assertSame('U1,U2,U3,U4', $mergedEntry->getMountnames());
        $this->assertSame("comment1 / comment2", $mergedEntry->getComment());
    }

    public function testMergeOfAttachmentsWithExternalPath(): void
    {
        $attachmentType = new AttachmentType();

        $existingExternalAttachment = (new PartAttachment())
            ->setName('datasheet')
            ->setAttachmentType($attachmentType)
            ->setExternalPath('https://example.invalid/datasheet.pdf')
            // Simulate the generated local path of a downloaded attachment.
            ->setInternalPath('%MEDIA%/part/1/datasheet-old-random.pdf');

        $existingLocalAttachment = (new PartAttachment())
            ->setName('local-file')
            ->setAttachmentType($attachmentType)
            ->setInternalPath('%MEDIA%/part/1/local-file.pdf');

        $part1 = (new Part())
            ->addAttachment($existingExternalAttachment)
            ->addAttachment($existingLocalAttachment);

        $updatedExternalAttachment = (new PartAttachment())
            ->setName('datasheet')
            ->setAttachmentType($attachmentType)
            ->setExternalPath('https://example.invalid/datasheet.pdf')
            // A different generated path must not create a duplicate.
            ->setInternalPath('%MEDIA%/part/1/datasheet-new-random.pdf');

        $sameLocalAttachment = (new PartAttachment())
            ->setName('local-file')
            ->setAttachmentType($attachmentType)
            ->setInternalPath('%MEDIA%/part/1/local-file.pdf');

        $differentLocalAttachment = (new PartAttachment())
            ->setName('different-local-file')
            ->setAttachmentType($attachmentType)
            ->setInternalPath('%MEDIA%/part/1/different-local-file.pdf');

        $differentNameAttachment = (new PartAttachment())
            ->setName('manual')
            ->setAttachmentType($attachmentType)
            ->setExternalPath('https://example.invalid/datasheet.pdf')
            ->setInternalPath('%MEDIA%/part/1/manual-random.pdf');

        $part2 = (new Part())
            ->addAttachment($updatedExternalAttachment)
            ->addAttachment($sameLocalAttachment)
            ->addAttachment($differentLocalAttachment)
            ->addAttachment($differentNameAttachment);

        $merged = $this->merger->merge($part1, $part2);

        // The matching external and local attachments must not be duplicated.
        $this->assertCount(4, $merged->getAttachments());

        $this->assertSame(
            $existingExternalAttachment,
            $merged->getAttachments()->get(0)
        );
        $this->assertSame(
            $existingLocalAttachment,
            $merged->getAttachments()->get(1)
        );

        // Non-matching attachments must still be added.
        $this->assertSame(
            $differentLocalAttachment->getInternalPath(),
            $merged->getAttachments()->get(2)->getInternalPath()
        );
        $this->assertSame(
            $differentNameAttachment->getExternalPath(),
            $merged->getAttachments()->get(3)->getExternalPath()
        );
    }

    public function testMergeOfAttachmentWithChangedExternalUrlIsNotDuplicated(): void
    {
        //PartAttachment enforces that name + attachment type must be unique per part (see the UniqueEntity
        //constraint), so two attachments can never coexist once they share both, no matter their content. Some
        //providers (e.g. TrustedParts) issue a fresh signed/tracking URL for the very same file on every request,
        //so comparing the external path in addition to name+type would make the merger try to add a second,
        //colliding attachment on every refresh, which fails to persist.
        $attachmentType = new AttachmentType();

        $existingAttachment = (new PartAttachment())
            ->setName('datasheet')
            ->setAttachmentType($attachmentType)
            ->setExternalPath('https://trustedparts.com/productredirect?id=old-token');

        $part1 = (new Part())->addAttachment($existingAttachment);

        $refreshedAttachment = (new PartAttachment())
            ->setName('datasheet')
            ->setAttachmentType($attachmentType)
            ->setExternalPath('https://trustedparts.com/productredirect?id=new-token');

        $part2 = (new Part())->addAttachment($refreshedAttachment);

        $merged = $this->merger->merge($part1, $part2);

        //The two attachments must be merged into one, not kept side by side
        $this->assertCount(1, $merged->getAttachments());
        $this->assertSame($existingAttachment, $merged->getAttachments()->get(0));
        //The stale URL must be refreshed to the new one
        $this->assertSame('https://trustedparts.com/productredirect?id=new-token', $merged->getAttachments()->get(0)->getExternalPath());
    }

    public function testSupports()
    {
        $this->assertFalse($this->merger->supports(new \stdClass(), new \stdClass()));
        $this->assertFalse($this->merger->supports(new \stdClass(), new Part()));
        $this->assertTrue($this->merger->supports(new Part(), new Part()));
    }

    public function testMergeOrderdetailsUpdatesTheAvailableAmount(): void
    {
        $supplier = new Supplier();
        $supplier->setName('TestSupplier');

        $target = new Part();
        $target_orderdetail = new Orderdetail();
        $target_orderdetail->setSupplier($supplier);
        $target_orderdetail->setSupplierpartnr('1234');
        $target_orderdetail->setAvailableAmount(10.0);
        $target->addOrderdetail($target_orderdetail);

        $other = new Part();
        $other_orderdetail = new Orderdetail();
        $other_orderdetail->setSupplier($supplier);
        $other_orderdetail->setSupplierpartnr('1234');
        $other_orderdetail->setAvailableAmount(500.0);
        $other->addOrderdetail($other_orderdetail);

        $merged = $this->merger->merge($target, $other);

        //The stock is volatile, so the newer value has to win here
        $this->assertCount(1, $merged->getOrderdetails());
        $this->assertSame(500.0, $merged->getOrderdetails()->first()->getAvailableAmount());
    }

    public function testMergeOrderdetailsKeepsAvailableAmountIfUnknown(): void
    {
        $supplier = new Supplier();
        $supplier->setName('TestSupplier');

        $target = new Part();
        $target_orderdetail = new Orderdetail();
        $target_orderdetail->setSupplier($supplier);
        $target_orderdetail->setSupplierpartnr('1234');
        $target_orderdetail->setAvailableAmount(10.0);
        $target->addOrderdetail($target_orderdetail);

        $other = new Part();
        $other_orderdetail = new Orderdetail();
        $other_orderdetail->setSupplier($supplier);
        $other_orderdetail->setSupplierpartnr('1234');
        //The other side does not know the stock
        $other->addOrderdetail($other_orderdetail);

        $merged = $this->merger->merge($target, $other);

        //An unknown stock must not overwrite a known one
        $this->assertSame(10.0, $merged->getOrderdetails()->first()->getAvailableAmount());
    }

    public function testMergeOrderdetailsKeepsTheNewerAvailableAmount(): void
    {
        $supplier = new Supplier();
        $supplier->setName('TestSupplier');

        $now = new \DateTimeImmutable();

        $target = new Part();
        $target_orderdetail = new Orderdetail();
        $target_orderdetail->setSupplier($supplier);
        $target_orderdetail->setSupplierpartnr('1234');
        $target_orderdetail->setAvailableAmount(10.0, $now);
        $target->addOrderdetail($target_orderdetail);

        $other = new Part();
        $other_orderdetail = new Orderdetail();
        $other_orderdetail->setSupplier($supplier);
        $other_orderdetail->setSupplierpartnr('1234');
        //The other side knows a stock, but an older one than the target
        $other_orderdetail->setAvailableAmount(500.0, $now->modify('-1 day'));
        $other->addOrderdetail($other_orderdetail);

        $merged = $this->merger->merge($target, $other);

        //An older stock must not overwrite a newer one
        $this->assertSame(10.0, $merged->getOrderdetails()->first()->getAvailableAmount());
        $this->assertEquals($now, $merged->getOrderdetails()->first()->getAvailableAmountUpdatedAt());
    }

    public function testMergeOrderdetailsTakesOverStockAndLeadTimeTogether(): void
    {
        $supplier = new Supplier();
        $supplier->setName('TestSupplier');

        $now = new \DateTimeImmutable();

        $target = new Part();
        $target_orderdetail = new Orderdetail();
        $target_orderdetail->setSupplier($supplier);
        $target_orderdetail->setSupplierpartnr('1234');
        $target_orderdetail->setAvailability(10.0, 14, $now->modify('-1 day'));
        $target->addOrderdetail($target_orderdetail);

        $other = new Part();
        $other_orderdetail = new Orderdetail();
        $other_orderdetail->setSupplier($supplier);
        $other_orderdetail->setSupplierpartnr('1234');
        //The newer retrieval no longer states a lead time, as the supplier has stock again
        $other_orderdetail->setAvailability(500.0, null, $now);
        $other->addOrderdetail($other_orderdetail);

        $merged = $this->merger->merge($target, $other);

        //Stock and lead time were retrieved together, so the newer retrieval replaces both
        $orderdetail = $merged->getOrderdetails()->first();
        $this->assertSame(500.0, $orderdetail->getAvailableAmount());
        $this->assertNull($orderdetail->getLeadTimeDays());
        $this->assertEquals($now, $orderdetail->getAvailableAmountUpdatedAt());
    }

    public function testMergeOrderdetailsTakesOverANewerLeadTimeWithoutStock(): void
    {
        $supplier = new Supplier();
        $supplier->setName('TestSupplier');

        $target = new Part();
        $target_orderdetail = new Orderdetail();
        $target_orderdetail->setSupplier($supplier);
        $target_orderdetail->setSupplierpartnr('1234');
        $target->addOrderdetail($target_orderdetail);

        $other = new Part();
        $other_orderdetail = new Orderdetail();
        $other_orderdetail->setSupplier($supplier);
        $other_orderdetail->setSupplierpartnr('1234');
        $other_orderdetail->setAvailability(null, 84);
        $other->addOrderdetail($other_orderdetail);

        $merged = $this->merger->merge($target, $other);

        $this->assertSame(84, $merged->getOrderdetails()->first()->getLeadTimeDays());
    }

    public function testMergeOrderdetailsTakesOverTheTimeOfTheAvailableAmount(): void
    {
        $supplier = new Supplier();
        $supplier->setName('TestSupplier');

        $retrieved_at = new \DateTimeImmutable('2026-09-01 12:00:00');

        $target = new Part();
        $target_orderdetail = new Orderdetail();
        $target_orderdetail->setSupplier($supplier);
        $target_orderdetail->setSupplierpartnr('1234');
        $target->addOrderdetail($target_orderdetail);

        $other = new Part();
        $other_orderdetail = new Orderdetail();
        $other_orderdetail->setSupplier($supplier);
        $other_orderdetail->setSupplierpartnr('1234');
        $other_orderdetail->setAvailableAmount(500.0, $retrieved_at);
        $other->addOrderdetail($other_orderdetail);

        $merged = $this->merger->merge($target, $other);

        //A stock is only meaningful together with its age, so the time has to travel with the value
        $this->assertSame(500.0, $merged->getOrderdetails()->first()->getAvailableAmount());
        $this->assertEquals($retrieved_at, $merged->getOrderdetails()->first()->getAvailableAmountUpdatedAt());
    }

    /**
     * Builds a price tier, so that the merge tests below read as the data they describe.
     */
    private function pricedetail(float $min_discount_quantity, ?Currency $currency, string $price): Pricedetail
    {
        $pricedetail = new Pricedetail();
        $pricedetail->setMinDiscountQuantity($min_discount_quantity);
        $pricedetail->setPrice(BigDecimal::of($price));
        $pricedetail->setCurrency($currency);

        return $pricedetail;
    }

    /**
     * @return float[] the min discount quantities of the given orderdetail, in the order they were added
     */
    private function quantitiesOf(Orderdetail $orderdetail): array
    {
        return array_map(
            static fn (Pricedetail $pricedetail): float => $pricedetail->getMinDiscountQuantity(),
            $orderdetail->getPricedetails()->toArray()
        );
    }

    public function testMergePricedetailsDoesNotDuplicateATierQuotedInAnotherCurrency(): void
    {
        $supplier = new Supplier();
        $supplier->setName('TestSupplier');

        $usd = new Currency();
        $usd->setIsoCode('USD');

        //The part as it is stored: the provider quoted in USD when it was imported
        $target = new Part();
        $target_orderdetail = new Orderdetail();
        $target_orderdetail->setSupplier($supplier);
        $target_orderdetail->setSupplierpartnr('1234');
        $target_orderdetail->addPricedetail($this->pricedetail(1.0, $usd, '1.50'));
        $target_orderdetail->addPricedetail($this->pricedetail(10.0, $usd, '1.20'));
        $target->addOrderdetail($target_orderdetail);

        //What the provider returns now: the same tiers, but in the base currency
        $other = new Part();
        $other_orderdetail = new Orderdetail();
        $other_orderdetail->setSupplier($supplier);
        $other_orderdetail->setSupplierpartnr('1234');
        $other_orderdetail->addPricedetail($this->pricedetail(1.0, null, '1.40'));
        $other_orderdetail->addPricedetail($this->pricedetail(10.0, null, '1.10'));
        $other->addOrderdetail($other_orderdetail);

        $merged = $this->merger->merge($target, $other);

        //A price tier is unique per orderdetail by its quantity alone (see the UniqueEntity constraint on
        //Pricedetail), so a tier which only differs in its currency must not be added a second time - the
        //part could not be saved afterwards.
        $quantities = $this->quantitiesOf($merged->getOrderdetails()->first());
        $this->assertSame($quantities, array_unique($quantities), 'a quantity must appear at most once');
        $this->assertEqualsCanonicalizing([1.0, 10.0], $quantities);
    }

    public function testMergePricedetailsFillsAnEmptyPriceFromTheOtherCurrency(): void
    {
        $supplier = new Supplier();
        $supplier->setName('TestSupplier');

        $usd = new Currency();
        $usd->setIsoCode('USD');

        //A tier which is known, but has no price yet
        $target = new Part();
        $target_orderdetail = new Orderdetail();
        $target_orderdetail->setSupplier($supplier);
        $target_orderdetail->setSupplierpartnr('1234');
        $target_orderdetail->addPricedetail($this->pricedetail(1.0, null, '0'));
        $target->addOrderdetail($target_orderdetail);

        $other = new Part();
        $other_orderdetail = new Orderdetail();
        $other_orderdetail->setSupplier($supplier);
        $other_orderdetail->setSupplierpartnr('1234');
        $other_orderdetail->addPricedetail($this->pricedetail(1.0, $usd, '2.50'));
        $other->addOrderdetail($other_orderdetail);

        $merged = $this->merger->merge($target, $other);

        //An empty price is filled from the provider - and then the currency it was quoted in has to travel
        //with it, otherwise the amount would be read as the base currency.
        $pricedetail = $merged->getOrderdetails()->first()->getPricedetails()->first();
        $this->assertTrue($pricedetail->getPrice()->isEqualTo('2.50'));
        $this->assertSame($usd, $pricedetail->getCurrency());
    }

    private function parameter(string $name, string $group, string $value_text): PartParameter
    {
        $parameter = new PartParameter();
        $parameter->setName($name);
        $parameter->setGroup($group);
        $parameter->setValueText($value_text);

        return $parameter;
    }

    public function testMergeParametersDoesNotDuplicateAParameterWhoseValueChanged(): void
    {
        $target = new Part();
        $target->addParameter($this->parameter('Voltage', 'Electrical', '5 V'));

        //The provider reports the same parameter, but with another value than the one stored
        $other = new Part();
        $other->addParameter($this->parameter('Voltage', 'Electrical', '6 V'));

        $merged = $this->merger->merge($target, $other);

        //A parameter is unique per element by name and group (see the constraint on AbstractParameter), so a
        //changed value must not produce a second one - the part could not be saved afterwards.
        $this->assertCount(1, $merged->getParameters());
        //As everywhere else in the merge, what the target already has wins
        $this->assertSame('5 V', $merged->getParameters()->first()->getValueText());
    }

    public function testMergeParametersFillsAValueTheTargetDoesNotHave(): void
    {
        $target = new Part();
        $target->addParameter($this->parameter('Voltage', 'Electrical', ''));

        $other = new Part();
        $other_parameter = $this->parameter('Voltage', 'Electrical', '6 V');
        $other_parameter->setValueTypical(6.0);
        $other_parameter->setUnit('V');
        $other->addParameter($other_parameter);

        $merged = $this->merger->merge($target, $other);

        $this->assertCount(1, $merged->getParameters());
        $parameter = $merged->getParameters()->first();
        $this->assertSame('6 V', $parameter->getValueText());
        $this->assertSame(6.0, $parameter->getValueTypical());
        $this->assertSame('V', $parameter->getUnit());
    }

    public function testMergeParametersKeepsTheSameNameInAnotherGroup(): void
    {
        $target = new Part();
        $target->addParameter($this->parameter('Voltage', 'Electrical', '5 V'));

        $other = new Part();
        $other->addParameter($this->parameter('Voltage', 'Absolute maximum', '7 V'));

        $merged = $this->merger->merge($target, $other);

        //The group is part of the identity, so the same name in another group is a different parameter
        $this->assertCount(2, $merged->getParameters());
    }

    public function testMergeAttachmentsDoesNotDuplicateAnAttachmentWhichPointsSomewhereElseNow(): void
    {
        $attachment_type = new AttachmentType();

        $target = (new Part())->addAttachment((new PartAttachment())
            ->setName('Datasheet')
            ->setAttachmentType($attachment_type)
            ->setExternalPath('https://example.invalid/old/datasheet.pdf'));

        //The provider serves the same document under another path now - not just another query string
        $other = (new Part())->addAttachment((new PartAttachment())
            ->setName('Datasheet')
            ->setAttachmentType($attachment_type)
            ->setExternalPath('https://example.invalid/new/datasheet.pdf'));

        $merged = $this->merger->merge($target, $other);

        //A name may exist only once per attachment type on an element, so a second one cannot be added -
        //the part could not be saved afterwards.
        $this->assertCount(1, $merged->getAttachments());
        //The provider is authoritative for where the file is, so the link is refreshed
        $this->assertSame('https://example.invalid/new/datasheet.pdf',
            $merged->getAttachments()->first()->getExternalPath());
    }

    public function testAssociationsBetweenTheMergedPartsAreRemoved(): void
    {
        $target = (new Part())->setName('Target');
        $other = (new Part())->setName('Other');
        $third = (new Part())->setName('Third');

        foreach ([[$target, $other], [$other, $target], [$other, $third]] as [$owner, $associated]) {
            $association = new PartAssociation();
            $association->setType(AssociationType::COMPATIBLE);
            $association->setOther($associated);
            $owner->addAssociatedPartsAsOwner($association);
            $associated->getAssociatedPartsAsOther()->add($association);
        }

        $merged = $this->merger->merge($target, $other);

        //Only the association with the uninvolved part is left
        $associations = $merged->getAssociatedPartsAsOwner()->toArray();
        $this->assertCount(1, $associations);
        $this->assertSame($third, reset($associations)->getOther());
    }
}
