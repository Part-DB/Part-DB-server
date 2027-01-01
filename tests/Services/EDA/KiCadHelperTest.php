<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Services\EDA;

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Services\EDA\KiCadHelper;
use App\Settings\MiscSettings\KiCadEDASettings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('DB')]
final class KiCadHelperTest extends KernelTestCase
{
    private KiCadHelper $helper;
    private EntityManagerInterface $em;
    private KiCadEDASettings $settings;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->helper = self::getContainer()->get(KiCadHelper::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->settings = self::getContainer()->get(KiCadEDASettings::class);
    }

    /**
     * Part 1 (from fixtures) has no stock lots. Stock should be 0.
     */
    public function testPartWithoutStockHasZeroStock(): void
    {
        $part = $this->em->find(Part::class, 1);
        $result = $this->helper->getKiCADPart($part);

        self::assertArrayHasKey('Stock', $result['fields']);
        self::assertSame('0', $result['fields']['Stock']['value']);
    }

    /**
     * Part 3 (from fixtures) has a lot with amount=1.0 in StorageLocation 1.
     */
    public function testPartWithStockShowsCorrectQuantity(): void
    {
        $part = $this->em->find(Part::class, 3);
        $result = $this->helper->getKiCADPart($part);

        self::assertArrayHasKey('Stock', $result['fields']);
        self::assertSame('1', $result['fields']['Stock']['value']);
    }

    /**
     * Part 3 has a lot with amount > 0 in StorageLocation "Node 1".
     */
    public function testPartWithStorageLocationShowsLocation(): void
    {
        $part = $this->em->find(Part::class, 3);
        $result = $this->helper->getKiCADPart($part);

        self::assertArrayHasKey('Storage Location', $result['fields']);
        self::assertSame('Node 1', $result['fields']['Storage Location']['value']);
    }

    /**
     * Part 1 has no stock lots, so no storage location should be shown.
     */
    public function testPartWithoutStorageLocationOmitsField(): void
    {
        $part = $this->em->find(Part::class, 1);
        $result = $this->helper->getKiCADPart($part);

        self::assertArrayNotHasKey('Storage Location', $result['fields']);
    }

    /**
     * All parts should have a "Part-DB URL" field pointing to the part info page.
     */
    public function testPartDbUrlFieldIsPresent(): void
    {
        $part = $this->em->find(Part::class, 1);
        $result = $this->helper->getKiCADPart($part);

        self::assertArrayHasKey('Part-DB URL', $result['fields']);
        self::assertStringContainsString('/part/1/info', $result['fields']['Part-DB URL']['value']);
    }

    /**
     * Part 1 has no attachments, so the datasheet should fall back to the Part-DB page URL.
     */
    public function testDatasheetFallbackToPartUrlWhenNoAttachments(): void
    {
        $part = $this->em->find(Part::class, 1);
        $result = $this->helper->getKiCADPart($part);

        // With no attachments, datasheet should equal Part-DB URL
        self::assertSame(
            $result['fields']['Part-DB URL']['value'],
            $result['fields']['datasheet']['value']
        );
    }

    /**
     * Part 3 has attachments but none named "datasheet" and none are PDFs,
     * so the datasheet should fall back to the Part-DB page URL.
     */
    public function testDatasheetFallbackWhenNoMatchingAttachments(): void
    {
        $part = $this->em->find(Part::class, 3);
        $result = $this->helper->getKiCADPart($part);

        // "TestAttachment" (url: https://www.foo.bar) and "Test2" (internal: invalid) don't match datasheet patterns
        self::assertSame(
            $result['fields']['Part-DB URL']['value'],
            $result['fields']['datasheet']['value']
        );
    }

    /**
     * Test that an attachment with type name containing "Datasheet" is found.
     */
    public function testDatasheetFoundByAttachmentTypeName(): void
    {
        $category = $this->em->find(Category::class, 1);

        // Create an attachment type named "Datasheets"
        $datasheetType = new AttachmentType();
        $datasheetType->setName('Datasheets');
        $this->em->persist($datasheetType);

        // Create a part with a datasheet attachment
        $part = new Part();
        $part->setName('Part with Datasheet Type');
        $part->setCategory($category);

        $attachment = new PartAttachment();
        $attachment->setName('Component Spec');
        $attachment->setURL('https://example.com/spec.pdf');
        $attachment->setAttachmentType($datasheetType);
        $part->addAttachment($attachment);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('https://example.com/spec.pdf', $result['fields']['datasheet']['value']);
    }

    /**
     * Test that an attachment named "Datasheet" is found (regardless of type).
     */
    public function testDatasheetFoundByAttachmentName(): void
    {
        $category = $this->em->find(Category::class, 1);
        $attachmentType = $this->em->find(AttachmentType::class, 1);

        $part = new Part();
        $part->setName('Part with Named Datasheet');
        $part->setCategory($category);

        $attachment = new PartAttachment();
        $attachment->setName('Datasheet BC547');
        $attachment->setURL('https://example.com/bc547-datasheet.pdf');
        $attachment->setAttachmentType($attachmentType);
        $part->addAttachment($attachment);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('https://example.com/bc547-datasheet.pdf', $result['fields']['datasheet']['value']);
    }

    /**
     * Test that a PDF attachment is used as fallback when no "datasheet" match exists.
     */
    public function testDatasheetFallbackToFirstPdfAttachment(): void
    {
        $category = $this->em->find(Category::class, 1);
        $attachmentType = $this->em->find(AttachmentType::class, 1);

        $part = new Part();
        $part->setName('Part with PDF');
        $part->setCategory($category);

        // Non-PDF attachment first
        $attachment1 = new PartAttachment();
        $attachment1->setName('Photo');
        $attachment1->setURL('https://example.com/photo.jpg');
        $attachment1->setAttachmentType($attachmentType);
        $part->addAttachment($attachment1);

        // PDF attachment second
        $attachment2 = new PartAttachment();
        $attachment2->setName('Specifications');
        $attachment2->setURL('https://example.com/specs.pdf');
        $attachment2->setAttachmentType($attachmentType);
        $part->addAttachment($attachment2);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        // Should find the .pdf file as fallback
        self::assertSame('https://example.com/specs.pdf', $result['fields']['datasheet']['value']);
    }

    /**
     * Test that a "data sheet" variant (with space) is also matched by name.
     */
    public function testDatasheetMatchesDataSheetWithSpace(): void
    {
        $category = $this->em->find(Category::class, 1);
        $attachmentType = $this->em->find(AttachmentType::class, 1);

        $part = new Part();
        $part->setName('Part with Data Sheet');
        $part->setCategory($category);

        $attachment = new PartAttachment();
        $attachment->setName('Data Sheet v1.2');
        $attachment->setURL('https://example.com/data-sheet.pdf');
        $attachment->setAttachmentType($attachmentType);
        $part->addAttachment($attachment);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('https://example.com/data-sheet.pdf', $result['fields']['datasheet']['value']);
    }

    /**
     * Test stock calculation excludes expired lots.
     */
    public function testStockExcludesExpiredLots(): void
    {
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part with Expired Stock');
        $part->setCategory($category);

        // Active lot
        $lot1 = new PartLot();
        $lot1->setAmount(10.0);
        $part->addPartLot($lot1);

        // Expired lot
        $lot2 = new PartLot();
        $lot2->setAmount(5.0);
        $lot2->setExpirationDate(new \DateTimeImmutable('-1 day'));
        $part->addPartLot($lot2);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        // Only the active lot should be counted
        self::assertSame('10', $result['fields']['Stock']['value']);
    }

    /**
     * Test stock calculation excludes lots with unknown stock.
     */
    public function testStockExcludesUnknownLots(): void
    {
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part with Unknown Stock');
        $part->setCategory($category);

        // Known lot
        $lot1 = new PartLot();
        $lot1->setAmount(7.0);
        $part->addPartLot($lot1);

        // Unknown lot
        $lot2 = new PartLot();
        $lot2->setInstockUnknown(true);
        $part->addPartLot($lot2);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('7', $result['fields']['Stock']['value']);
    }

    /**
     * Test stock sums across multiple lots.
     */
    public function testStockSumsMultipleLots(): void
    {
        $category = $this->em->find(Category::class, 1);
        $location1 = $this->em->find(StorageLocation::class, 1);
        $location2 = $this->em->find(StorageLocation::class, 2);

        $part = new Part();
        $part->setName('Part in Multiple Locations');
        $part->setCategory($category);

        $lot1 = new PartLot();
        $lot1->setAmount(15.0);
        $lot1->setStorageLocation($location1);
        $part->addPartLot($lot1);

        $lot2 = new PartLot();
        $lot2->setAmount(25.0);
        $lot2->setStorageLocation($location2);
        $part->addPartLot($lot2);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('40', $result['fields']['Stock']['value']);
        self::assertArrayHasKey('Storage Location', $result['fields']);
        // Both locations should be listed
        self::assertStringContainsString('Node 1', $result['fields']['Storage Location']['value']);
        self::assertStringContainsString('Node 2', $result['fields']['Storage Location']['value']);
    }

    /**
     * Test that the Stock field visibility is "False" (not visible in schematic by default).
     */
    public function testStockFieldIsNotVisible(): void
    {
        $part = $this->em->find(Part::class, 1);
        $result = $this->helper->getKiCADPart($part);

        self::assertSame('False', $result['fields']['Stock']['visible']);
    }

    /**
     * Test that a parameter with eda_visibility=true appears in the KiCad fields.
     */
    public function testParameterWithEdaVisibilityAppearsInFields(): void
    {
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part with Exported Parameter');
        $part->setCategory($category);

        $param = new PartParameter();
        $param->setName('Voltage Rating');
        $param->setValueTypical(3.3);
        $param->setUnit('V');
        $param->setEdaVisibility(true);
        $part->addParameter($param);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertArrayHasKey('Voltage Rating', $result['fields']);
        self::assertSame('3.3 V', $result['fields']['Voltage Rating']['value']);
        //Without an explicit symbol visibility the field defaults to not being shown in the symbol
        self::assertSame('False', $result['fields']['Voltage Rating']['visible']);
    }

    /**
     * Test that a parameter with eda_symbol_visibility=true is marked visible in the symbol.
     */
    public function testParameterWithSymbolVisibilityIsVisibleInSymbol(): void
    {
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part with Symbol-Visible Parameter');
        $part->setCategory($category);

        $param = new PartParameter();
        $param->setName('Voltage Rating');
        $param->setValueTypical(3.3);
        $param->setUnit('V');
        $param->setEdaVisibility(true);
        $param->setEdaSymbolVisibility(true);
        $part->addParameter($param);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertArrayHasKey('Voltage Rating', $result['fields']);
        self::assertSame('3.3 V', $result['fields']['Voltage Rating']['value']);
        self::assertSame('True', $result['fields']['Voltage Rating']['visible']);
    }

    /**
     * Test that a parameter with eda_visibility=false does NOT appear in the KiCad fields.
     */
    public function testParameterWithoutEdaVisibilityDoesNotAppear(): void
    {
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part with Non-exported Parameter');
        $part->setCategory($category);

        $param = new PartParameter();
        $param->setName('Internal Note');
        $param->setValueText('for testing only');
        $param->setEdaVisibility(false);
        $part->addParameter($param);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertArrayNotHasKey('Internal Note', $result['fields']);
    }

    /**
     * Test that a parameter with eda_visibility=null (system default) does NOT appear in the KiCad fields.
     */
    public function testParameterWithNullEdaVisibilityDoesNotAppear(): void
    {
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part with Default Parameter');
        $part->setCategory($category);

        $param = new PartParameter();
        $param->setName('Default Param');
        $param->setValueText('some value');
        // eda_visibility is null by default
        $part->addParameter($param);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertArrayNotHasKey('Default Param', $result['fields']);
    }

    /**
     * Test that an exported parameter named "description" does NOT overwrite the hardcoded description field.
     */
    public function testExportedParameterDoesNotOverwriteHardcodedField(): void
    {
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part with Conflicting Parameter');
        $part->setDescription('The real description');
        $part->setCategory($category);

        $param = new PartParameter();
        $param->setName('description');
        $param->setValueText('should not overwrite');
        $param->setEdaVisibility(true);
        $part->addParameter($param);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        // The hardcoded description should win
        self::assertSame('The real description', $result['fields']['description']['value']);
    }

    /**
     * Test that orderdetails without explicit eda_visibility are all exported (backward compat).
     */
    public function testOrderdetailsExportedWhenNoEdaVisibilitySet(): void
    {
        $category = $this->em->find(Category::class, 1);

        $supplier = new Supplier();
        $supplier->setName('TestSupplier');
        $this->em->persist($supplier);

        $part = new Part();
        $part->setName('Part with Supplier');
        $part->setCategory($category);

        $od = new Orderdetail();
        $od->setSupplier($supplier);
        $od->setSupplierpartnr('TS-001');
        // eda_visibility is null (default)
        $part->addOrderdetail($od);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        // Should export since no explicit flags are set (backward compat)
        self::assertArrayHasKey('TestSupplier SPN', $result['fields']);
        self::assertSame('TS-001', $result['fields']['TestSupplier SPN']['value']);
        // KiCost field should also be present
        self::assertArrayHasKey('testsupplier#', $result['fields']);
        self::assertSame('TS-001', $result['fields']['testsupplier#']['value']);
    }

    /**
     * Test that only orderdetails with eda_visibility=true are exported when explicit flags exist.
     */
    public function testOrderdetailsFilteredByExplicitEdaVisibility(): void
    {
        $category = $this->em->find(Category::class, 1);

        $supplier1 = new Supplier();
        $supplier1->setName('VisibleSupplier');
        $this->em->persist($supplier1);

        $supplier2 = new Supplier();
        $supplier2->setName('HiddenSupplier');
        $this->em->persist($supplier2);

        $part = new Part();
        $part->setName('Part with Mixed Visibility');
        $part->setCategory($category);

        $od1 = new Orderdetail();
        $od1->setSupplier($supplier1);
        $od1->setSupplierpartnr('VIS-001');
        $od1->setEdaVisibility(true);
        $part->addOrderdetail($od1);

        $od2 = new Orderdetail();
        $od2->setSupplier($supplier2);
        $od2->setSupplierpartnr('HID-001');
        $od2->setEdaVisibility(false);
        $part->addOrderdetail($od2);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        // Visible supplier should be exported
        self::assertArrayHasKey('VisibleSupplier SPN', $result['fields']);
        self::assertSame('VIS-001', $result['fields']['VisibleSupplier SPN']['value']);

        // Hidden supplier should NOT be exported
        self::assertArrayNotHasKey('HiddenSupplier SPN', $result['fields']);
    }

    /**
     * Test that manufacturer fields (manf, manf#) are always exported.
     */
    public function testManufacturerFieldsExported(): void
    {
        $category = $this->em->find(Category::class, 1);

        $manufacturer = new Manufacturer();
        $manufacturer->setName('Acme Corp');
        $this->em->persist($manufacturer);

        $part = new Part();
        $part->setName('Acme Widget');
        $part->setCategory($category);
        $part->setManufacturer($manufacturer);
        $part->setManufacturerProductNumber('ACM-1234');

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        self::assertArrayHasKey('manf', $result['fields']);
        self::assertSame('Acme Corp', $result['fields']['manf']['value']);
        self::assertArrayHasKey('manf#', $result['fields']);
        self::assertSame('ACM-1234', $result['fields']['manf#']['value']);
        self::assertArrayHasKey('Manufacturer', $result['fields']);
        self::assertArrayHasKey('MPN', $result['fields']);
    }

    /**
     * Test that a parameter with empty name is not exported even with eda_visibility=true.
     */
    public function testParameterWithEmptyNameIsSkipped(): void
    {
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part with Empty Param Name');
        $part->setCategory($category);

        $param = new PartParameter();
        $param->setName('');
        $param->setValueText('some value');
        $param->setEdaVisibility(true);
        $part->addParameter($param);

        $this->em->persist($part);
        $this->em->flush();

        $result = $this->helper->getKiCADPart($part);

        // Empty-named parameter should not appear
        self::assertArrayNotHasKey('', $result['fields']);
    }

    public function testReferencePrefixIsInheritedFromAncestorCategory(): void
    {
        $part = $this->em->find(Part::class, 1);
        $part->getEdaInfo()->setReferencePrefix(null);

        $parent = (new Category())->setName('Connectors');
        $parent->getEdaInfo()->setReferencePrefix('J');

        $child = (new Category())->setName('D-sub');
        $child->setParent($parent);

        $part->setCategory($child);

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('J', $result['fields']['reference']['value']);
    }

    public function testNearestCategoryWithPrefixWins(): void
    {
        $part = $this->em->find(Part::class, 1);
        $part->getEdaInfo()->setReferencePrefix(null);

        $parent = (new Category())->setName('Connectors');
        $parent->getEdaInfo()->setReferencePrefix('J');

        $child = (new Category())->setName('D-sub');
        $child->getEdaInfo()->setReferencePrefix('X');
        $child->setParent($parent);

        $part->setCategory($child);

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('X', $result['fields']['reference']['value']);
    }

    public function testPartReferencePrefixOverridesCategory(): void
    {
        $part = $this->em->find(Part::class, 1);
        $part->getEdaInfo()->setReferencePrefix('C');

        $parent = (new Category())->setName('Connectors');
        $parent->getEdaInfo()->setReferencePrefix('J');

        $child = (new Category())->setName('D-sub');
        $child->setParent($parent);

        $part->setCategory($child);

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('C', $result['fields']['reference']['value']);
    }

    public function testReferencePrefixFallsBackToUWhenNothingIsSet(): void
    {
        $part = $this->em->find(Part::class, 1);
        $part->getEdaInfo()->setReferencePrefix(null);

        $parent = (new Category())->setName('Connectors');

        $child = (new Category())->setName('D-sub');
        $child->setParent($parent);

        $part->setCategory($child);

        $result = $this->helper->getKiCADPart($part);

        self::assertSame('U', $result['fields']['reference']['value']);
    }

    /**
     * Category 1 (from fixtures) has a KiCad symbol set, so its parts are visible to the EDA.
     * The listing must carry the fields, so KiCad does not have to request each part separately.
     */
    public function testCategoryPartsListingContainsFields(): void
    {
        $category = $this->em->find(Category::class, 1);

        $result = $this->helper->getCategoryParts($category);

        self::assertNotEmpty($result);
        foreach ($result as $part) {
            self::assertArrayHasKey('fields', $part);
            self::assertIsArray($part['fields']);
            //Every part gets at least these, either from itself or from its category
            self::assertArrayHasKey('reference', $part['fields']);
            self::assertArrayHasKey('value', $part['fields']);
            self::assertArrayHasKey('footprint', $part['fields']);
            self::assertArrayHasKey('symbolIdStr', $part);
        }
    }

    /**
     * The category listing is cached and only invalidated by entity changes.
     * Changing a setting that affects the exported fields must not serve a stale listing.
     */
    public function testCategoryPartsCacheIsInvalidatedBySettingsChange(): void
    {
        /** @var KiCadEDASettings $settings */
        $settings = self::getContainer()->get(KiCadEDASettings::class);
        $category = $this->em->find(Category::class, 1);

        $part = new Part();
        $part->setName('Part for cache test');
        $part->setCategory($category);
        $param = new PartParameter();
        $param->setName('CacheTestParam');
        $param->setValueText('42');
        $param->setEdaVisibility(null);
        $part->addParameter($param);
        $this->em->persist($part);
        $this->em->flush();

        $findFields = fn(array $listing): array => array_values(array_filter($listing, fn($p) => (int) $p['id'] === $part->getId()))[0]['fields'];

        $settings->defaultParameterVisibility = false;
        $before = $findFields($this->helper->getCategoryParts($category));
        self::assertArrayNotHasKey('CacheTestParam', $before);

        // No entity changed, only the setting: the cached listing must not be reused
        $settings->defaultParameterVisibility = true;
        $after = $findFields($this->helper->getCategoryParts($category));
        self::assertArrayHasKey('CacheTestParam', $after);
        self::assertSame('42', $after['CacheTestParam']['value']);
    }

    /**
     * Creates a part that has data for every optional field group (stock, supplier, KiCost, part info, tags).
     */
    private function createPartWithAllFieldGroups(): Part
    {
        $category = $this->em->find(Category::class, 1);
        $location = $this->em->find(StorageLocation::class, 1);

        $manufacturer = new Manufacturer();
        $manufacturer->setName('Switch Corp');
        $this->em->persist($manufacturer);

        $supplier = new Supplier();
        $supplier->setName('SwitchSupplier');
        $this->em->persist($supplier);

        $part = new Part();
        $part->setName('Part with all field groups');
        $part->setCategory($category);
        $part->setManufacturer($manufacturer);
        $part->setManufacturerProductNumber('SW-1234');
        $part->setTags('tag1,tag2');
        $part->setMass(1.5);

        $lot = new PartLot();
        $lot->setAmount(5);
        $lot->setStorageLocation($location);
        $part->addPartLot($lot);

        $orderdetail = new Orderdetail();
        $orderdetail->setSupplier($supplier);
        $orderdetail->setSupplierpartnr('SUP-999');
        $part->addOrderdetail($orderdetail);

        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }

    /**
     * With the default settings every field group is exported.
     */
    public function testAllFieldGroupsExportedByDefault(): void
    {
        $part = $this->createPartWithAllFieldGroups();
        $fields = $this->helper->getKiCADPart($part)['fields'];

        self::assertArrayHasKey('Stock', $fields);
        self::assertArrayHasKey('Storage Location', $fields);
        self::assertArrayHasKey('SwitchSupplier SPN', $fields);
        self::assertArrayHasKey('manf', $fields);
        self::assertArrayHasKey('manf#', $fields);
        self::assertArrayHasKey('switchsupplier#', $fields);
        self::assertArrayHasKey('Category', $fields);
        self::assertArrayHasKey('Mass', $fields);
        self::assertArrayHasKey('keywords', $fields);
        self::assertSame('tag1,tag2', $fields['keywords']['value']);
    }

    public function testStockFieldsCanBeDisabled(): void
    {
        $this->settings->exportStockFields = false;
        $part = $this->createPartWithAllFieldGroups();
        $fields = $this->helper->getKiCADPart($part)['fields'];

        self::assertArrayNotHasKey('Stock', $fields);
        self::assertArrayNotHasKey('Storage Location', $fields);
        // Other groups are unaffected
        self::assertArrayHasKey('SwitchSupplier SPN', $fields);
        self::assertArrayHasKey('manf#', $fields);
    }

    public function testSupplierFieldsCanBeDisabledIndependentlyOfKicostFields(): void
    {
        $this->settings->exportSupplierFields = false;
        $part = $this->createPartWithAllFieldGroups();
        $fields = $this->helper->getKiCADPart($part)['fields'];

        self::assertArrayNotHasKey('SwitchSupplier SPN', $fields);
        // KiCost supplier field is still exported, as it is controlled by its own switch
        self::assertArrayHasKey('switchsupplier#', $fields);
        self::assertSame('SUP-999', $fields['switchsupplier#']['value']);
    }

    public function testKicostFieldsCanBeDisabledIndependentlyOfSupplierFields(): void
    {
        $this->settings->exportKicostFields = false;
        $part = $this->createPartWithAllFieldGroups();
        $fields = $this->helper->getKiCADPart($part)['fields'];

        self::assertArrayNotHasKey('manf', $fields);
        self::assertArrayNotHasKey('manf#', $fields);
        self::assertArrayNotHasKey('switchsupplier#', $fields);
        // The regular supplier and manufacturer fields stay
        self::assertArrayHasKey('SwitchSupplier SPN', $fields);
        self::assertArrayHasKey('Manufacturer', $fields);
        self::assertArrayHasKey('MPN', $fields);
    }

    public function testPartInfoFieldsCanBeDisabled(): void
    {
        $this->settings->exportPartInfoFields = false;
        $part = $this->createPartWithAllFieldGroups();
        $fields = $this->helper->getKiCADPart($part)['fields'];

        self::assertArrayNotHasKey('Category', $fields);
        self::assertArrayNotHasKey('Mass', $fields);
        // Fields needed by KiCad itself and for identification are always present
        self::assertArrayHasKey('Part-DB ID', $fields);
        self::assertArrayHasKey('Part-DB URL', $fields);
        self::assertArrayHasKey('MPN', $fields);
        self::assertArrayHasKey('description', $fields);
    }

    public function testTagsAsKeywordsCanBeDisabled(): void
    {
        $this->settings->exportTagsAsKeywords = false;
        $part = $this->createPartWithAllFieldGroups();
        $fields = $this->helper->getKiCADPart($part)['fields'];

        self::assertArrayNotHasKey('keywords', $fields);
    }

    /**
     * The new export switches must also be part of the cache fingerprint.
     */
    public function testCategoryPartsCacheIsInvalidatedByExportSettingsChange(): void
    {
        $category = $this->em->find(Category::class, 1);

        $before = $this->helper->getCategoryParts($category);
        self::assertNotEmpty($before);
        self::assertArrayHasKey('Stock', $before[0]['fields']);

        $this->settings->exportStockFields = false;
        $after = $this->helper->getCategoryParts($category);
        self::assertArrayNotHasKey('Stock', $after[0]['fields']);
    }

    /**
     * Changes of the elements that belong to a part must be visible in the cached listing directly.
     */
    public function testCategoryPartsCacheIsInvalidatedByRelatedElements(): void
    {
        $category = $this->em->find(Category::class, 1);
        $location = (new StorageLocation())->setName('Old location');
        $supplier = (new Supplier())->setName('OldSupplier');
        $manufacturer = (new Manufacturer())->setName('Old manufacturer');
        $type = (new AttachmentType())->setName('Old type');
        $lot = (new PartLot())->setAmount(5)->setStorageLocation($location);
        $orderdetail = (new Orderdetail())->setSupplier($supplier)->setSupplierpartnr('OLD-SPN');
        $parameter = (new PartParameter())->setName('CacheParameter')->setValueText('old')->setEdaVisibility(true);
        $attachment = (new PartAttachment())->setName('File')->setAttachmentType($type)->setExternalPath('https://example.invalid/old');
        $part = (new Part())->setName('Cached part')->setCategory($category)->setManufacturer($manufacturer)->setTags('OldTag');
        $part->addPartLot($lot)->addOrderdetail($orderdetail)->addParameter($parameter)->addAttachment($attachment);
        foreach ([$location, $supplier, $manufacturer, $type, $part] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $field = function (string $name) use ($category, $part): ?string {
            foreach ($this->helper->getCategoryParts($category) as $entry) {
                if ($entry['id'] === (string) $part->getID()) {
                    return $entry['fields'][$name]['value'] ?? null;
                }
            }
            self::fail('The part is missing in the listing');
        };

        $changes = [
            ['Stock', '5', '7', static fn () => $lot->setAmount(7)],
            ['Storage Location', 'Old location', 'New location', static fn () => $location->setName('New location')],
            ['OldSupplier SPN', 'OLD-SPN', 'NEW-SPN', static fn () => $orderdetail->setSupplierpartnr('NEW-SPN')],
            ['NewSupplier SPN', null, 'NEW-SPN', static fn () => $supplier->setName('NewSupplier')],
            ['Manufacturer', 'Old manufacturer', 'New manufacturer', static fn () => $manufacturer->setName('New manufacturer')],
            ['CacheParameter', 'old', 'new', static fn () => $parameter->setValueText('new')],
            ['keywords', 'OldTag', 'NewTag', static fn () => $part->getTagEntities()->first()->setName('NewTag')],
            ['keywords', 'NewTag', 'OtherTag', static fn () => $part->setTags('OtherTag')],
            //Only the assignment changes here, as the tag exists already
            ['keywords', 'OtherTag', 'NewTag', static fn () => $part->setTags('NewTag')],
        ];
        foreach ($changes as [$name, $old, $new, $change]) {
            self::assertSame($old, $field($name), $name);
            $change();
            $this->em->flush();
            self::assertSame($new, $field($name), $name);
        }

        //The type decides, whether the attachment is a datasheet
        self::assertStringNotContainsString('example.invalid', (string) $field('datasheet'));
        $type->setName('Datasheet');
        $this->em->flush();
        self::assertSame('https://example.invalid/old', $field('datasheet'));
        $attachment->setExternalPath('https://example.invalid/new');
        $this->em->flush();
        self::assertSame('https://example.invalid/new', $field('datasheet'));
    }

    public function testCategoryPartsCacheEndsWhenALotExpires(): void
    {
        $category = $this->em->find(Category::class, 1);
        $lot = (new PartLot())->setAmount(5)->setExpirationDate(new \DateTimeImmutable('+2 seconds'));
        $part = (new Part())->setName('Expiring part')->setCategory($category)->addPartLot($lot);
        $this->em->persist($part);
        $this->em->flush();

        $stock = fn (): string => array_column($this->helper->getCategoryParts($category), 'fields', 'id')[$part->getID()]['Stock']['value'];
        self::assertSame('5', $stock());
        sleep(3);
        self::assertSame('0', $stock());
    }

    public function testCategoriesCacheIsInvalidatedByFootprintChange(): void
    {
        $category = (new Category())->setName('Only visible by footprint');
        $footprint = (new Footprint())->setName('Footprint without EDA info');
        $part = (new Part())->setName('Part')->setCategory($category)->setFootprint($footprint);
        foreach ([$category, $footprint, $part] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        self::assertNotContains('Only visible by footprint', array_column($this->helper->getCategories(), 'name'));
        $footprint->getEdaInfo()->setKicadFootprint('Package_SO:SOIC-8');
        $this->em->flush();
        self::assertContains('Only visible by footprint', array_column($this->helper->getCategories(), 'name'));
    }

    private function createVisiblePart(string $name, Category $category): Part
    {
        $part = (new Part())->setName($name)->setCategory($category);
        $part->getEdaInfo()->setKicadSymbol('Device:R');
        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }

    /**
     * KiCad shows only one of multiple parts with the same name (issue #1522)
     */
    public function testPartsWithSameNameGetUniqueNames(): void
    {
        $category = $this->em->find(Category::class, 1);
        $otherCategory = (new Category())->setName('Other');
        $this->em->persist($otherCategory);

        $hidden = $this->createVisiblePart('0402_0R', $category);
        $hidden->getEdaInfo()->setVisibility(false);
        $first = $this->createVisiblePart('0402_0R', $category);
        $second = $this->createVisiblePart('0402_0R', $category);
        $third = $this->createVisiblePart('0402_0R', $otherCategory);
        $numeric1 = $this->createVisiblePart('1206', $category);
        $numeric2 = $this->createVisiblePart('1206', $category);
        $unique = $this->createVisiblePart('0402_1R', $category);

        $expected = [
            $first->getID() => '0402_0R',
            $second->getID() => '0402_0R (#'.$second->getID().')',
            $numeric1->getID() => '1206',
            $numeric2->getID() => '1206 (#'.$numeric2->getID().')',
            $unique->getID() => '0402_1R',
        ];
        $names = fn (Category $category): array => array_column($this->helper->getCategoryParts($category), 'name', 'id');
        self::assertEquals($expected, array_intersect_key($names($category), $expected));
        self::assertSame([$third->getID() => '0402_0R (#'.$third->getID().')'], $names($otherCategory));

        //The details must have the same name, but the value does not change
        $details = $this->helper->getKiCADPart($second);
        self::assertSame($expected[$second->getID()], $details['name']);
        self::assertSame('0402_0R', $details['fields']['value']['value']);
        self::assertSame('0402_0R', $this->helper->getKiCADPart($first)['name']);

        //The next one takes over the name
        $first->setName('Renamed');
        $this->em->flush();
        self::assertSame('0402_0R', $names($category)[$second->getID()]);
    }

    public function testGeneratedNamesDoNotCollideWithNamesOfOtherParts(): void
    {
        $category = $this->em->find(Category::class, 1);
        $first = $this->createVisiblePart('Collision', $category);
        $second = $this->createVisiblePart('Collision', $category);
        //This part already has the name, that the second one would get
        $other = $this->createVisiblePart('Collision (#'.$second->getID().')', $category);

        $names = array_column($this->helper->getCategoryParts($category), 'name', 'id');

        self::assertSame('Collision', $names[$first->getID()]);
        self::assertSame('Collision (#'.$second->getID().')', $names[$other->getID()]);
        self::assertSame('Collision (#'.$second->getID().') 2', $names[$second->getID()]);
        self::assertSame($names[$second->getID()], $this->helper->getKiCADPart($second)['name']);
    }

    public function testParametersDoNotOverwriteKicadFields(): void
    {
        $part = $this->createVisiblePart('Parameters', $this->em->find(Category::class, 1));
        foreach (['Value', 'DESCRIPTION', 'Reference', 'Keywords', 'Tolerance'] as $name) {
            $part->addParameter((new PartParameter())->setName($name)->setValueText('parameter')->setEdaVisibility(true));
        }

        $fields = $this->helper->getKiCADPart($part)['fields'];
        foreach (['Value', 'DESCRIPTION', 'Reference', 'Keywords'] as $name) {
            self::assertArrayNotHasKey($name, $fields);
        }
        self::assertSame('Parameters', $fields['value']['value']);
        self::assertSame('parameter', $fields['Tolerance']['value']);

        //There is no conflict, if the field is not exported
        $this->settings->exportTagsAsKeywords = false;
        self::assertSame('parameter', $this->helper->getKiCADPart($part)['fields']['Keywords']['value']);
    }

    public function testKicostFieldPrefersCurrentOrderdetail(): void
    {
        $supplier = (new Supplier())->setName('LCSC');
        $this->em->persist($supplier);
        $part = $this->createVisiblePart('KiCost', $this->em->find(Category::class, 1));
        foreach ([['OLD', true], ['CURRENT', false], ['OTHER', false], ['OLD2', true]] as [$number, $obsolete]) {
            $part->addOrderdetail((new Orderdetail())->setSupplier($supplier)->setSupplierPartNr($number)->setObsolete($obsolete));
        }

        self::assertSame('CURRENT', $this->helper->getKiCADPart($part)['fields']['lcsc#']['value']);
    }

    public function testDatasheetIsFoundByTranslatedName(): void
    {
        $part = $this->createVisiblePart('Datasheet', $this->em->find(Category::class, 1));
        foreach (['Anleitung' => 'manual', 'Datenblatt' => 'datasheet'] as $name => $file) {
            $type = (new AttachmentType())->setName($name);
            $part->addAttachment((new PartAttachment())->setName('File')->setAttachmentType($type)->setExternalPath("https://example.invalid/$file.pdf"));
        }

        self::assertSame('https://example.invalid/datasheet.pdf', $this->helper->getKiCADPart($part)['fields']['datasheet']['value']);
    }

    public function testCachedUrlsDependOnTheAddress(): void
    {
        $category = $this->em->find(Category::class, 1);
        $part = $this->createVisiblePart('URL', $category);
        $context = self::getContainer()->get('router')->getContext();

        foreach (['partdb.internal', 'partdb.example.com'] as $host) {
            $context->setHost($host);
            $fields = array_column($this->helper->getCategoryParts($category), 'fields', 'id')[$part->getID()];
            self::assertStringContainsString('//'.$host.'/', $fields['Part-DB URL']['value']);
        }
    }

    public function testEmptyTextsMeanNotSet(): void
    {
        $category = (new Category())->setName('With symbol');
        $category->getEdaInfo()->setKicadSymbol('Device:C')->setReferencePrefix('');
        $part = (new Part())->setName('Empty')->setCategory($category);
        $part->getEdaInfo()->setKicadSymbol('')->setKicadFootprint('')->setValue('')->setReferencePrefix('');
        $this->em->persist($category);
        $this->em->persist($part);
        $this->em->flush();

        self::assertNull($part->getEdaInfo()->getKicadSymbol());
        $result = $this->helper->getKiCADPart($part);
        self::assertSame('Device:C', $result['symbolIdStr']);
        self::assertSame('Empty', $result['fields']['value']['value']);
        self::assertSame('U', $result['fields']['reference']['value']);

        $part->getEdaInfo()->setValue('0');
        self::assertSame('0', $part->getEdaInfo()->getValue());
    }
}
