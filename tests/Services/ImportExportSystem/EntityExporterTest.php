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
namespace App\Tests\Services\ImportExportSystem;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Services\ImportExportSystem\EntityExporter;
use Brick\Math\BigDecimal;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use PhpOffice\PhpSpreadsheet\IOFactory;

final class EntityExporterTest extends WebTestCase
{
    /**
     * @var EntityExporter
     */
    protected $service;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(EntityExporter::class);
    }

    private function getEntities(): array
    {
        $entity1 = (new Category())->setName('Entity%1')->setComment('Test');
        $entity1_1 = (new Category())->setName('Entity 1.1')->setParent($entity1);
        $entity2 = (new Category())->setName('Entity 2');

        return [$entity1, $entity1_1, $entity2];
    }

    public function testExportStructuralEntities(): void
    {
        $entities = $this->getEntities();

        $json_without_children = $this->service->exportEntities($entities, ['format' => 'json', 'level' => 'simple']);
        $this->assertJsonStringEqualsJsonString('[{"name":"Entity%1","type":"category","full_name":"Entity%1"},{"name":"Entity 1.1","type":"category","full_name":"Entity%1->Entity 1.1"},{"name":"Entity 2","type":"category","full_name":"Entity 2"}]',
            $json_without_children);

        $json_with_children = $this->service->exportEntities($entities,
            ['format' => 'json', 'level' => 'simple', 'include_children' => true]);
        $this->assertJsonStringEqualsJsonString('[{"children":[{"children":[],"name":"Entity 1.1","type":"category","full_name":"Entity%1->Entity 1.1"}],"name":"Entity%1","type":"category","full_name":"Entity%1"},{"children":[],"name":"Entity 1.1","type":"category","full_name":"Entity%1->Entity 1.1"},{"children":[],"name":"Entity 2","type":"category","full_name":"Entity 2"}]',
            $json_with_children);
    }

    public function testExportEntityFromRequest(): void
    {
        $entities = $this->getEntities();

        $request = new Request();
        $request->request->set('format', 'json');
        $request->request->set('level', 'simple');
        $response = $this->service->exportEntityFromRequest($entities, $request);

        $this->assertJson($response->getContent());

        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertNotEmpty($response->headers->get('Content-Disposition'));
    }

    public function testExportToExcel(): void
    {
        $entities = $this->getEntities();

        $xlsxData = $this->service->exportEntities($entities, ['format' => 'xlsx', 'level' => 'simple']);
        $this->assertNotEmpty($xlsxData);

        $tempFile = tempnam(sys_get_temp_dir(), 'test_export') . '.xlsx';
        file_put_contents($tempFile, $xlsxData);
        
        $spreadsheet = IOFactory::load($tempFile);
        $worksheet = $spreadsheet->getActiveSheet();
        
        $this->assertSame('name', $worksheet->getCell('A1')->getValue());
        $this->assertSame('full_name', $worksheet->getCell('B1')->getValue());
        
        $this->assertSame('Entity%1', $worksheet->getCell('A2')->getValue());
        $this->assertSame('Entity%1', $worksheet->getCell('B2')->getValue());
        
        unlink($tempFile);
    }

    public function testExportToExcelKeepsLineBreaksInsideCells(): void
    {
        $entity1 = (new Category())->setName('First')->setComment("line 1\nline 2");
        //A quoted value ending in a backslash must not be read as an escaped quote (the CSV encoder uses no escape character)
        $entity2 = (new Category())->setName('Second')->setComment('see C:\\temp dir\\');
        $entity3 = (new Category())->setName('Third')->setComment('single line');

        $xlsxData = $this->service->exportEntities([$entity1, $entity2, $entity3], ['format' => 'xlsx', 'level' => 'full']);

        $tempFile = tempnam(sys_get_temp_dir(), 'test_multiline');
        file_put_contents($tempFile, $xlsxData);

        $spreadsheet = IOFactory::load($tempFile);
        $worksheet = $spreadsheet->getActiveSheet();
        unlink($tempFile);

        //The header row, one row per entity and nothing else
        $this->assertSame(4, $worksheet->getHighestRow());

        $header = $worksheet->rangeToArray('A1:' . $worksheet->getHighestColumn() . '1')[0];
        $nameColumn = array_search('name', $header, true);
        $commentColumn = array_search('comment', $header, true);
        $this->assertNotFalse($nameColumn);
        $this->assertNotFalse($commentColumn);

        $this->assertSame('First', $worksheet->getCell([$nameColumn + 1, 2])->getValue());
        $this->assertSame("line 1\nline 2", $worksheet->getCell([$commentColumn + 1, 2])->getValue());
        $this->assertSame('Second', $worksheet->getCell([$nameColumn + 1, 3])->getValue());
        $this->assertSame('see C:\\temp dir\\', $worksheet->getCell([$commentColumn + 1, 3])->getValue());
        $this->assertSame('Third', $worksheet->getCell([$nameColumn + 1, 4])->getValue());
        $this->assertSame('single line', $worksheet->getCell([$commentColumn + 1, 4])->getValue());
    }

    public function testExportExcelFormulaInjectionPrevention(): void
    {
        // Values starting with formula characters must be stored as plain strings, not evaluated formulas
        $entity = (new Category())->setName('=1+1')->setComment('@SUM(A1)');

        $xlsxData = $this->service->exportEntities([$entity], ['format' => 'xlsx', 'level' => 'simple']);
        $this->assertNotEmpty($xlsxData);

        $tempFile = tempnam(sys_get_temp_dir(), 'test_formula') . '.xlsx';
        file_put_contents($tempFile, $xlsxData);

        $spreadsheet = IOFactory::load($tempFile);
        $worksheet = $spreadsheet->getActiveSheet();

        // The formula-prefixed name must be stored as a plain string, not a formula
        $cell = $worksheet->getCell('A2');
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
        $this->assertSame('=1+1', $cell->getValue());

        unlink($tempFile);
    }

    public function testExportCsvFormulaEscaping(): void
    {
        $entity = (new Category())->setName('=1+1')->setComment('-12V');

        //By default the values are exported as they are
        $csv = $this->service->exportEntities([$entity], ['format' => 'csv', 'level' => 'extended']);
        $this->assertStringContainsString('=1+1;', $csv);
        $this->assertStringNotContainsString("'=1+1", $csv);

        //With the option enabled, formula characters get prefixed with a '
        $csv = $this->service->exportEntities([$entity], ['format' => 'csv', 'level' => 'full', 'csv_escape_formulas' => true]);
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringContainsString("'-12V", $csv);
    }

    public function testExportCsvFormulaEscapingFromRequest(): void
    {
        $entity = (new Category())->setName('=1+1');

        $request = new Request();
        $request->request->set('format', 'csv_escaped');
        $request->request->set('level', 'simple');
        $response = $this->service->exportEntityFromRequest([$entity], $request);

        $this->assertStringContainsString("'=1+1", $response->getContent());
        $this->assertStringContainsString('.csv', $response->headers->get('Content-Disposition'));
    }

    public function testExportExcelNotAffectedByCsvFormulaEscaping(): void
    {
        $entity = (new Category())->setName('=1+1');

        $xlsxData = $this->service->exportEntities([$entity], ['format' => 'xlsx', 'level' => 'simple', 'csv_escape_formulas' => true]);

        $tempFile = tempnam(sys_get_temp_dir(), 'test_formula') . '.xlsx';
        file_put_contents($tempFile, $xlsxData);
        $worksheet = IOFactory::load($tempFile)->getActiveSheet();

        //Excel cells are typed, so no escaping is needed there
        $this->assertSame('=1+1', $worksheet->getCell('A2')->getValue());

        unlink($tempFile);
    }

    public function testExportExcelFromRequest(): void
    {
        $entities = $this->getEntities();

        $request = new Request();
        $request->request->set('format', 'xlsx');
        $request->request->set('level', 'simple');
        $response = $this->service->exportEntityFromRequest($entities, $request);

        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('export_Category_simple.xlsx', (string) $response->headers->get('Content-Disposition'));
    }

    public function testExportToExcelOnlyConvertsNumberFields(): void
    {
        $part = (new Part())->setName('0603')->setManufacturerProductNumber('1E3')->setMass(1.5)->setNeedsReview(true);
        $part->addPartLot((new PartLot())->setAmount(25));
        $orderdetail = (new Orderdetail())->setSupplierpartnr('12345678901234567890');
        $orderdetail->addPricedetail((new Pricedetail())->setPrice(BigDecimal::of('0.25')));
        $part->addOrderdetail($orderdetail);
        //The second row must use its own types
        $part2 = (new Part())->setName('42');

        $tempFile = tempnam(sys_get_temp_dir(), 'test_types');
        file_put_contents($tempFile, $this->service->exportEntities([$part, $part2], ['format' => 'xlsx', 'level' => 'full']));
        $worksheet = IOFactory::load($tempFile)->getActiveSheet();
        unlink($tempFile);

        $rows = $worksheet->toArray(null, false, false);
        $row = array_combine($rows[0], $rows[1]);

        $this->assertSame('0603', $row['name']);
        $this->assertSame('1E3', $row['manufacturer_product_number']);
        $this->assertSame('12345678901234567890', $row['orderdetails.0.supplierpartnr']);
        $this->assertSame('42', array_combine($rows[0], $rows[2])['name']);

        //Real numbers can still be used for calculations
        $this->assertEqualsWithDelta(1.5, $row['mass'], 1e-9);
        $this->assertIsNumeric($row['partLots.0.amount']);
        $this->assertIsNotString($row['partLots.0.amount']);
        $this->assertEqualsWithDelta(0.25, $row['orderdetails.0.pricedetails.0.price'], 1e-9);
        $this->assertIsNotString($row['orderdetails.0.pricedetails.0.price']);
        $this->assertSame(1, $row['needs_review']);
    }
}
