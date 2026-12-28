<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2020 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Tests\Services\ImportExportSystem;

use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\Attachments\AttachmentContainingDBElement;
use App\Entity\Attachments\AttachmentType;
use App\Entity\LabelSystem\LabelProfile;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\Project;
use App\Entity\UserSystem\User;
use App\Services\ImportExportSystem\EntityImporter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\HttpFoundation\File\File;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use App\Entity\UserSystem\Group as UserGroup;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[Group('DB')]
final class EntityImporterTest extends WebTestCase
{
    /**
     * @var EntityImporter
     */
    protected $service;

    protected function setUp(): void
    {
        //Get a service instance.
        self::bootKernel();
        $this->service = self::getContainer()->get(EntityImporter::class);
    }

    public function testMassCreationResults(): void
    {
        $errors = [];
        $results = $this->service->massCreation('', AttachmentType::class, null, $errors);
        $this->assertEmpty($results);
        $this->assertEmpty($errors);

        $errors = [];
        $lines = "Test 1\nTest 2   \nTest 3";
        $results = $this->service->massCreation($lines, AttachmentType::class, null, $errors);
        $this->assertCount(0, $errors);
        $this->assertCount(3, $results);
        //Check type
        $this->assertInstanceOf(AttachmentType::class, $results[0]);
        //Check names
        $this->assertSame('Test 1', $results[0]->getName());
        $this->assertSame('Test 2', $results[1]->getName());
        //Check parent
        $this->assertNull($results[0]->getMasterPictureAttachment());

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $parent = $em->find(AttachmentType::class, 1);
        $results = $this->service->massCreation($lines, AttachmentType::class, $parent, $errors);
        $this->assertCount(4, $results);
        $this->assertSame("Test 1", $results[1]->getName());

        //Test for addition of existing elements
        $errors = [];
        $lines = "Node 3\n   Node 3.new";
        $results = $this->service->massCreation($lines, AttachmentType::class, null, $errors);
        $this->assertCount(2, $results);
        $this->assertCount(0, $errors);
        $this->assertSame('Node 3', $results[0]->getName());
        //Node 3 must be an existing entity
        $this->assertNotNull($results[0]->getId());
        $this->assertSame('Node 3.new', $results[1]->getName());
        //Parent must be Node 3
        $this->assertSame($results[0], $results[1]->getParent());
    }

    public function testNonStructuralClass(): void
    {
        $input = <<<EOT
Test1
   Test1.1
Test2
EOT;
        $errors = [];

        $results = $this->service->massCreation($input, LabelProfile::class, null, $errors);

        //Import must not fail, even with non-structural classes
        $this->assertCount(3, $results);
        $this->assertCount(0, $errors);

        $this->assertSame('Test1', $results[0]->getName());
        $this->assertSame('Test1.1', $results[1]->getName());
        $this->assertSame('Test2', $results[2]->getName());

    }

    public function testMassCreationArrow(): void
    {
        $input = <<<EOT
        Test1 -> Test1.1
        Test1 -> Test1.2
        Test2 -> Test2.1
        Test1
            Test1.3
        EOT;

        $errors = [];
        $results = $this->service->massCreation($input, AttachmentType::class, null, $errors);

        //We have 6 elements, and 0 errors
        $this->assertCount(0, $errors);
        $this->assertCount(6, $results);

        $this->assertEquals('Test1', $results[0]->getName());
        $this->assertEquals('Test1.1', $results[1]->getName());
        $this->assertEquals('Test1.2', $results[2]->getName());
        $this->assertEquals('Test2', $results[3]->getName());
        $this->assertEquals('Test2.1', $results[4]->getName());
        $this->assertEquals('Test1.3', $results[5]->getName());
    }

    public function testMassCreationNested(): void
    {
        $input = <<<EOT
Test 1
   Test 1.1
    Test 1.1.1
    Test 1.1.2
   Test 1.2
      Test 1.2.1
Test 2
EOT;

        $errors = [];
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $parent = $em->find(AttachmentType::class, 1);
        $results = $this->service->massCreation($input, AttachmentType::class, $parent, $errors);

        //We have 7 elements, and 0 errors
        $this->assertCount(0, $errors);
        $this->assertCount(8, $results);

        $element1 = $results[1];
        $element11 = $results[2];
        $element111 = $results[3];
        $element112 = $results[4];
        $element12 = $results[5];
        $element121 = $results[6];
        $element2 = $results[7];

        $this->assertSame('Test 1', $element1->getName());
        $this->assertSame('Test 1.1', $element11->getName());
        $this->assertSame('Test 1.1.1', $element111->getName());
        $this->assertSame('Test 1.1.2', $element112->getName());
        $this->assertSame('Test 1.2', $element12->getName());
        $this->assertSame('Test 1.2.1', $element121->getName());
        $this->assertSame('Test 2', $element2->getName());

        //Check parents
        $this->assertSame($parent, $element1->getParent());
        $this->assertSame($element1, $element11->getParent());
        $this->assertSame($element11, $element111->getParent());
        $this->assertSame($element11, $element112->getParent());
        $this->assertSame($element1, $element12->getParent());
        $this->assertSame($element12, $element121->getParent());
        $this->assertSame($parent, $element2->getParent());
    }

    public function testMassCreationIgnoresIndentationOfEmptyLines(): void
    {
        $errors = [];
        $results = $this->service->massCreation("Empty 1\n  Empty 1.1\n\n  Empty 1.2\r\n\r\n  Empty 1.3\nEmpty 2", AttachmentType::class, null, $errors);

        $this->assertCount(0, $errors);
        $this->assertSame(['Empty 1', 'Empty 1→Empty 1.1', 'Empty 1→Empty 1.2', 'Empty 1→Empty 1.3', 'Empty 2'],
            array_map(static fn (AttachmentType $type): string => $type->getFullPath('→'), $results));
    }

    public function testMassCreationOfIdenticalSubtrees(): void
    {
        $errors = [];
        $results = $this->service->massCreation("Tree A\n  X\n    Y\nTree B\n  X\n    Y", AttachmentType::class, null, $errors);

        $this->assertCount(0, $errors);
        $this->assertSame(['Tree A', 'Tree A→X', 'Tree A→X→Y', 'Tree B', 'Tree B→X', 'Tree B→X→Y'],
            array_map(static fn (AttachmentType $type): string => $type->getFullPath('→'), $results));
    }

    public function testMassCreationReturnsRepeatedNamesOnce(): void
    {
        $errors = [];
        $this->assertCount(1, $this->service->massCreation("Repeated\nRepeated", AttachmentType::class, null, $errors));
        $this->assertCount(1, $this->service->massCreation("Repeated\nRepeated", LabelProfile::class, null, $errors));
    }

    public function testImportReportsErrorsOfElementsWithTheSameName(): void
    {
        $errors = [];
        $data = json_encode([['name' => 'Same', 'minamount' => -1], ['name' => 'Same', 'minamount' => -2]], JSON_THROW_ON_ERROR);
        $results = $this->service->importString($data, ['class' => Part::class, 'format' => 'json'], $errors);

        $this->assertCount(0, $results);
        $this->assertSame(['Same', 'Same (Row 1)'], array_keys($errors));
        $this->assertNotSame($errors['Same']['entity'], $errors['Same (Row 1)']['entity']);
    }

    public function testMassCreationErrors(): void
    {
        $errors = [];
        $longName = str_repeat('a', 256);

        //The last node is too long, this must trigger a validation error
        $lines = "Test 1\nNode 1\n   " . $longName;
        $results = $this->service->massCreation($lines, AttachmentType::class, null, $errors);
        $this->assertCount(2, $results);
        $this->assertSame('Test 1', $results[0]->getName());
        $this->assertCount(1, $errors);
        $this->assertSame($longName, $errors[0]['entity']->getName());
    }

    public static function formatDataProvider(): \Iterator
    {
        yield ['csv', 'csv'];
        yield ['csv', 'CSV'];
        yield ['xml', 'Xml'];
        yield ['json', 'json'];
        yield ['yaml', 'yml'];
        yield ['yaml', 'YAML'];
        yield ['xlsx', 'xlsx'];
        yield ['xlsx', 'XLSX'];
        yield ['xls', 'xls'];
        yield ['xls', 'XLS'];
    }

    #[DataProvider('formatDataProvider')]
    public function testDetermineFormat(string $expected, string $extension): void
    {
        $this->assertSame($expected, $this->service->determineFormat($extension));
    }

    public function testImportStringProjects(): void
    {
        $input = <<<EOT
        name;comment
        Test 1;Test 1 notes
        Test 2;Test 2 notes
        EOT;

        $errors = [];

        $results = $this->service->importString($input, [
            'class' => Project::class,
            'format' => 'csv',
            'csv_delimiter' => ';',
        ], $errors);

        $this->assertCount(2, $results);

        //No errors must be present
        $this->assertEmpty($errors);


        $this->assertContainsOnlyInstancesOf(Project::class, $results);

        $this->assertSame('Test 1', $results[0]->getName());
        $this->assertSame('Test 1 notes', $results[0]->getComment());
    }

    public function testImportStringProjectWithErrors(): void
    {
        $input = <<<EOT
        name;comment
        ;Test 1 notes
        Test 2;Test 2 notes
        EOT;

        $errors = [];

        $results = $this->service->importString($input, [
            'class' => Project::class,
            'format' => 'csv',
            'csv_delimiter' => ';',
        ], $errors);

        $this->assertCount(1, $results);
        $this->assertCount(1, $errors);

        //Validate shape of error output

        $this->assertArrayHasKey('Row 0', $errors);
        $this->assertArrayHasKey('entity', $errors['Row 0']);
        $this->assertArrayHasKey('violations', $errors['Row 0']);

        $this->assertInstanceOf(ConstraintViolationListInterface::class, $errors['Row 0']['violations']);
        $this->assertInstanceOf(Project::class, $errors['Row 0']['entity']);
    }

    public function testImportStringParts(): void
    {
        //The import creates new manufacturers, which requires the permission to do so
        $this->loginAs('admin');

        $input = <<<EOT
        name,description,notes,manufacturer
        Test 1,Test 1 description,Test 1 notes,Test 1 manufacturer
        Test 2,Test 2 description,Test 2 notes,Test 2 manufacturer
        EOT;

        $category = new Category();
        $category->setName('Test category');

        $errors = [];
        $results = $this->service->importString($input, [
            'class' => Part::class,
            'format' => 'csv',
            'csv_delimiter' => ',',
            'create_unknown_datastructures' => true,
            'part_category' => $category,
        ], $errors);

        $this->assertCount(2, $results);
        //No errors must be present
        $this->assertEmpty($errors);
        $this->assertContainsOnlyInstancesOf(Part::class, $results);

        $this->assertSame('Test 1', $results[0]->getName());
        $this->assertSame('Test 1 description', $results[0]->getDescription());
        $this->assertSame('Test 1 notes', $results[0]->getComment());
        $this->assertSame('Test 1 manufacturer', $results[0]->getManufacturer()->getName());
        $this->assertSame($category, $results[0]->getCategory());

        $this->assertSame('Test 2', $results[1]->getName());
        $this->assertSame('Test 2 description', $results[1]->getDescription());
        $this->assertSame('Test 2 notes', $results[1]->getComment());
        $this->assertSame('Test 2 manufacturer', $results[1]->getManufacturer()->getName());
        $this->assertSame($category, $results[1]->getCategory());

        $input = <<<EOT
        [{"name":"Test 1","description":"Test 1 description","notes":"Test 1 notes","manufacturer":"Test 1 manufacturer", "tags": "test,test2"},{"name":"","description":"Test 2 description","notes":"Test 2 notes","manufacturer":"Test 2 manufacturer", "manufacturing_status": "active"}]
        EOT;

        $errors = [];
        $results = $this->service->importString($input, [
            'class' => Part::class,
            'format' => 'json',
            'create_unknown_datastructures' => true,
            'part_category' => $category,
        ], $errors);

        //We have 2 elements, but one is invalid
        $this->assertCount(1, $results);
        $this->assertCount(1, $errors);
        $this->assertContainsOnlyInstancesOf(Part::class, $results);

        //Check the format of the error
        $error = reset($errors);
        $this->assertInstanceOf(Part::class, $error['entity']);
        $this->assertSame('', $error['entity']->getName());
        $this->assertContainsOnlyInstancesOf(ConstraintViolation::class, $error['violations']);
        //Element name must be element name
        $this->assertArrayHasKey('Row 1', $errors);

        //Check the valid element
        $this->assertSame('Test 1', $results[0]->getName());
        $this->assertSame('Test 1 description', $results[0]->getDescription());
        $this->assertSame('Test 1 notes', $results[0]->getComment());
        $this->assertSame('Test 1 manufacturer', $results[0]->getManufacturer()->getName());
        $this->assertSame($category, $results[0]->getCategory());
        $this->assertSame('test,test2', $results[0]->getTags());
    }

    public function testImportAcceptsNestedEdaInfoColumns(): void
    {
        //The API / JSON export writes EDA columns as "eda_info.kicad_symbol"; re-importing such a
        //file must fill the EDA fields (previously these columns were silently dropped).
        $input = "name;eda_info.kicad_symbol;eda_info.kicad_footprint;eda_info.reference_prefix;eda_info.value\n"
            ."Nested EDA part;Device:L;Inductor_THT:L_Axial_0307;L;100uH";

        $category = new Category();
        $category->setName('Test EDA category');

        $errors = [];
        $results = $this->service->importString($input, [
            'class' => Part::class,
            'format' => 'csv',
            'csv_delimiter' => ';',
            'create_unknown_datastructures' => true,
            'part_category' => $category,
        ], $errors);

        $this->assertCount(1, $results);
        $this->assertEmpty($errors);
        $eda = $results[0]->getEdaInfo();
        $this->assertSame('Device:L', $eda->getKicadSymbol());
        $this->assertSame('Inductor_THT:L_Axial_0307', $eda->getKicadFootprint());
        $this->assertSame('L', $eda->getReferencePrefix());
        $this->assertSame('100uH', $eda->getValue());
    }

    public function testImportAcceptsFlatEdaColumns(): void
    {
        //The documented flat form (and its short aliases) must keep working.
        $input = "name;eda_kicad_symbol;kicad_footprint;kicad_reference\n"
            ."Flat EDA part;Device:R;Resistor_SMD:R_0805_2012Metric;R";

        $category = new Category();
        $category->setName('Test EDA category');

        $errors = [];
        $results = $this->service->importString($input, [
            'class' => Part::class,
            'format' => 'csv',
            'csv_delimiter' => ';',
            'create_unknown_datastructures' => true,
            'part_category' => $category,
        ], $errors);

        $this->assertCount(1, $results);
        $this->assertEmpty($errors);
        $eda = $results[0]->getEdaInfo();
        $this->assertSame('Device:R', $eda->getKicadSymbol());
        $this->assertSame('Resistor_SMD:R_0805_2012Metric', $eda->getKicadFootprint());
        $this->assertSame('R', $eda->getReferencePrefix());
    }

    public function testImportInvisibleAliasInvertsVisibility(): void
    {
        //"eda_invisible" is the inverse convenience alias of "eda_visibility": eda_invisible=1
        //must make the part NOT visible to the EDA tool (visibility=false), not visible.
        $input = "name;eda_invisible\n"
            ."Hidden EDA part;1";

        $category = new Category();
        $category->setName('Test EDA category');

        $errors = [];
        $results = $this->service->importString($input, [
            'class' => Part::class,
            'format' => 'csv',
            'csv_delimiter' => ';',
            'create_unknown_datastructures' => true,
            'part_category' => $category,
        ], $errors);

        $this->assertCount(1, $results);
        $this->assertEmpty($errors);
        $this->assertFalse($results[0]->getEdaInfo()->getVisibility());
    }

    public function testImportExcelFileProjects(): void
    {
        $spreadsheet = new Spreadsheet();
        $worksheet = $spreadsheet->getActiveSheet();
        
        $worksheet->setCellValue('A1', 'name');
        $worksheet->setCellValue('B1', 'comment');
        $worksheet->setCellValue('A2', 'Test Excel 1');
        $worksheet->setCellValue('B2', 'Test Excel 1 notes');
        $worksheet->setCellValue('A3', 'Test Excel 2');
        $worksheet->setCellValue('B3', 'Test Excel 2 notes');
        
        $tempFile = tempnam(sys_get_temp_dir(), 'test_excel') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempFile);
        
        $file = new File($tempFile);
        
        $errors = [];
        $results = $this->service->importFile($file, [
            'class' => Project::class,
            'format' => 'xlsx',
            'csv_delimiter' => ';',
        ], $errors);

        $this->assertCount(2, $results);
        $this->assertEmpty($errors);
        $this->assertContainsOnlyInstancesOf(Project::class, $results);

        $this->assertSame('Test Excel 1', $results[0]->getName());
        $this->assertSame('Test Excel 1 notes', $results[0]->getComment());
        $this->assertSame('Test Excel 2', $results[1]->getName());
        $this->assertSame('Test Excel 2 notes', $results[1]->getComment());
        
        unlink($tempFile);
    }

    private function loginAs(string $username): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => $username]);
        $this->assertInstanceOf(User::class, $user);
        self::getContainer()->get('security.token_storage')
            ->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    public function testImportUserWithGroupRequiresEditPermissions(): void
    {
        //"user" is in the editor group, which can not edit user permissions
        $this->loginAs('user');

        $json = json_encode([['name' => 'injected_admin', 'group' => 'admins'], ['name' => 'plain_user']]);
        $errors = [];
        $results = $this->service->importString($json, ['class' => User::class, 'format' => 'json'], $errors);

        $this->assertCount(1, $results);
        $this->assertSame('plain_user', array_values($results)[0]->getName());
        $this->assertArrayHasKey('injected_admin', $errors);
        $this->assertSame('group', $errors['injected_admin']['violations'][0]->getPropertyPath());
    }

    public function testImportUserWithGroupAllowedWithEditPermissions(): void
    {
        $this->loginAs('admin');

        $json = json_encode([['name' => 'new_admin', 'group' => 'admins']]);
        $errors = [];
        $results = $this->service->importString($json, ['class' => User::class, 'format' => 'json'], $errors);

        $this->assertSame([], $errors);
        $this->assertCount(1, $results);
        $this->assertSame('admins', $results[0]->getGroup()?->getName());
    }

    public function testImportUserDoesNotCreateGroups(): void
    {
        $this->loginAs('admin');

        $json = json_encode([
            ['name' => 'u1', 'group' => 'nonexisting_group'],
            ['name' => 'u2', 'group' => ['name' => 'nonexisting_group2']],
        ]);
        $errors = [];
        $results = $this->service->importString($json, ['class' => User::class, 'format' => 'json'], $errors);

        $this->assertSame([], $errors);
        $this->assertCount(2, $results);
        foreach ($results as $user) {
            $this->assertNull($user->getGroup());
        }
    }

    public function testImportUserPermissionsAreIgnored(): void
    {
        $this->loginAs('user');

        $json = json_encode([['name' => 'perm_user', 'permissions' => ['data' => ['users' => ['edit_permissions' => true]]]]]);
        $errors = [];
        $results = $this->service->importString($json, ['class' => User::class, 'format' => 'json'], $errors);

        $this->assertSame([], $errors);
        $this->assertCount(1, $results);
        $this->assertNull($results[0]->getPermissions()->getPermissionValue('users', 'edit_permissions'));
    }

    public function testImportGroupBelowExistingGroupRequiresEditPermissions(): void
    {
        $this->loginAs('user');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $admins = $em->getRepository(UserGroup::class)->findOneBy(['name' => 'admins']);

        $json = json_encode([['name' => 'sub_admins']]);
        $errors = [];
        $results = $this->service->importString($json, ['class' => UserGroup::class, 'format' => 'json', 'parent' => $admins], $errors);
        $this->assertCount(0, $results);
        $this->assertContains('parent', $this->getViolationPaths($errors));

        //Importing a group at the root level is not permission relevant
        $this->service->importString($json, ['class' => UserGroup::class, 'format' => 'json'], $errors);
        $this->assertNotContains('parent', $this->getViolationPaths($errors));
    }

    public function testImportGroupReparentExistingGroupRequiresEditPermissions(): void
    {
        $this->loginAs('user');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $admins = $em->getRepository(UserGroup::class)->findOneBy(['name' => 'admins']);

        //The imported group "users" resolves to the existing group, which would be moved below admins
        $json = json_encode([['name' => 'users']]);
        $errors = [];
        $results = $this->service->importString($json, ['class' => UserGroup::class, 'format' => 'json', 'parent' => $admins], $errors);
        $this->assertCount(0, $results);
        $this->assertContains('parent', $this->getViolationPaths($errors));
    }

    public function testRejectedGroupsAreNotPersistedWhenContinuingOnErrors(): void
    {
        $this->loginAs('user');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $admins = $em->getRepository(UserGroup::class)->findOneBy(['name' => 'admins']);

        $file = tempnam(sys_get_temp_dir(), 'partdb_import');
        file_put_contents($file, json_encode([['name' => 'users'], ['name' => 'sub_admins']]));

        $errors = $this->service->importFileAndPersistToDB(new File($file), [
            'class' => UserGroup::class, 'format' => 'json', 'parent' => $admins, 'abort_on_validation_error' => false,
        ]);
        unlink($file);

        $this->assertNotEmpty($errors);
        $em->clear();
        $this->assertNull($em->getRepository(UserGroup::class)->findOneBy(['name' => 'users'])->getParent());
        $this->assertNull($em->getRepository(UserGroup::class)->findOneBy(['name' => 'sub_admins']));
    }

    public function testMassCreationGroupBelowExistingGroupRequiresEditPermissions(): void
    {
        $this->loginAs('user');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $admins = $em->getRepository(UserGroup::class)->findOneBy(['name' => 'admins']);

        $errors = [];
        $results = $this->service->massCreation("sub_admins\n  nested", UserGroup::class, $admins, $errors);
        $this->assertNotContains('sub_admins', array_map(static fn($g) => $g->getName(), $results));
        $this->assertContains('parent', $this->getViolationPaths($errors));

        $this->loginAs('admin');
        $errors = [];
        $results = $this->service->massCreation("sub_admins\n  nested", UserGroup::class, $admins, $errors);
        $this->assertNotContains('parent', $this->getViolationPaths($errors));
        $this->assertContains('sub_admins', array_map(static fn($g) => $g->getName(), $results));
    }

    public function testImportTwigLabelProfileRequiresTwigPermission(): void
    {
        $json = json_encode([['name' => 'twig_profile', 'options' => ['process_mode' => 'twig', 'lines' => '{{ element.name }}']]]);
        $options = ['class' => LabelProfile::class, 'format' => 'json'];

        $this->loginAs('user');
        $errors = [];
        $results = $this->service->importString($json, $options, $errors);
        $this->assertCount(0, $results);
        $this->assertContains('options.process_mode', $this->getViolationPaths($errors));

        $this->loginAs('admin');
        $results = $this->service->importString($json, $options, $errors);
        $this->assertSame([], $errors);
        $this->assertCount(1, $results);
    }

    public function testRejectedTwigLabelProfileIsNotPersisted(): void
    {
        $this->loginAs('user');

        $file = tempnam(sys_get_temp_dir(), 'partdb_import');
        file_put_contents($file, json_encode([
            ['name' => 'rejected_twig_profile', 'options' => ['process_mode' => 'twig']],
            ['name' => 'accepted_html_profile', 'options' => ['process_mode' => 'html']],
        ]));

        $errors = $this->service->importFileAndPersistToDB(new File($file), [
            'class' => LabelProfile::class, 'format' => 'json', 'abort_on_validation_error' => false,
        ]);
        unlink($file);

        $this->assertContains('options.process_mode', $this->getViolationPaths($errors));

        $repo = self::getContainer()->get(EntityManagerInterface::class)->getRepository(LabelProfile::class);
        $this->assertNull($repo->findOneBy(['name' => 'rejected_twig_profile']));
        $this->assertNotNull($repo->findOneBy(['name' => 'accepted_html_profile']));
    }

    private function getViolationPaths(array $errors): array
    {
        $paths = [];
        foreach ($errors as $error) {
            foreach ($error['violations'] as $violation) {
                $paths[] = $violation->getPropertyPath();
            }
        }
        return $paths;
    }

    /**
     * In worker mode, the services are only reset between requests.
     */
    public function testElementsOfPreviousRequestsAreNotReused(): void
    {
        foreach (['first', 'second'] as $comment) {
            $errors = [];
            $result = self::getContainer()->get(EntityImporter::class)->importString(
                json_encode([['name' => 'Worker mode test', 'comment' => $comment]], JSON_THROW_ON_ERROR),
                ['class' => Category::class, 'format' => 'json'], $errors);
            $this->assertSame($comment, $result[0]->getComment());

            self::getContainer()->get('services_resetter')->reset();
        }
    }

    public function testInvalidPriceIsReportedAsInvalidValue(): void
    {
        $errors = [];
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('1,234.50');
        self::getContainer()->get(EntityImporter::class)->importString("name;supplier;price\nTest;Shop;1,234.50",
            ['class' => Part::class, 'format' => 'csv', 'csv_delimiter' => ';', 'create_unknown_datastructures' => true], $errors);
    }

    public function testBlankRowsAreIgnored(): void
    {
        $errors = [];
        $results = $this->service->importString("name;comment\nTest 1;A\n;\n\n ; \nTest 2;\"B\n\nC\"\n;;\n", [
            'class' => Project::class,
            'format' => 'csv',
            'csv_delimiter' => ';',
        ], $errors);

        $this->assertSame([], $errors);
        $this->assertSame(['Test 1', 'Test 2'], array_values(array_map(static fn (Project $project) => $project->getName(), $results)));
        //Blank lines inside a cell are no blank rows
        $this->assertSame("B\n\nC", end($results)->getComment());

        //A row without a name is still an error, if it contains other data
        $this->service->importString("name;comment\nTest 1;A\n;B\n", ['class' => Project::class, 'format' => 'csv'], $errors);
        $this->assertCount(1, $errors);
    }

    public function testImportExcelBooleans(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([
            ['name', 'eda_exclude_from_bom', 'eda_visibility'],
            ['Test', false, true],
        ], null, 'A1', true);
        $tempFile = tempnam(sys_get_temp_dir(), 'test_excel');
        (new Xlsx($spreadsheet))->save($tempFile);

        $errors = [];
        $results = $this->service->importFile(new File($tempFile), ['class' => Part::class, 'format' => 'xlsx'], $errors);
        unlink($tempFile);

        //The part has no category, so it is only contained in the errors
        $part = $results[0] ?? array_first($errors)['entity'];
        $this->assertFalse($part->getEdaInfo()->getExcludeFromBom());
        $this->assertTrue($part->getEdaInfo()->getVisibility());
    }
}
