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

namespace App\Tests\Services\LabelSystem;

use App\Entity\LabelSystem\LabelOptions;
use App\Entity\LabelSystem\LabelProcessMode;
use App\Entity\LabelSystem\LabelSupportedElement;
use App\Entity\Parts\ManufacturingStatus;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Entity\UserSystem\User;
use App\Services\LabelSystem\SandboxedTwigFactory;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Error\RuntimeError;
use Twig\Sandbox\SecurityError;

final class SandboxedTwigFactoryTest extends WebTestCase
{
    private ?SandboxedTwigFactory $service = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(SandboxedTwigFactory::class);
    }

    public static function twigDataProvider(): \Iterator
    {
        yield [' {% for i in range(1, 3) %}
                    {{ part.id }}
                    {{ part.name }}
                    {{ part.lastModified | format_datetime }}
               {% endfor %}
            '];
        yield [' {% if part.category %}
                   {{ part.category }}
               {% endif %}
            '];
        yield [' {% set a = random(1, 3) %}
               {{ 1 + 2 | abs }}
               {{ "test" | capitalize | escape | lower | raw }}
               {{ "\n"  | nl2br | trim | title | url_encode | reverse }}
            '];
        yield ['
                {{ location.isRoot}} {{ location.isChildOf(location) }} {{ location.comment }} {{ location.level }}
                {{ location.fullPath }} {% set arr =  location.pathArray %} {% set child = location.children %} {{location.notSelectable}}
            '];
        yield ['
                {{ part.needsReview }} {{ part.tags }} {{ part.mass }}
            '];
        yield ['
                {{ entity_type(part) is object }}
            '];
        yield ['
                {% apply placeholders(part) %}[[NAME]]{% endapply %}</br>
                {{ placeholder("[[NAME]]", part) }}
            '];
        yield ['
                {{ debug_vars() }}
            '];
    }

    public static function twigNotAllowedDataProvider(): \Iterator
    {
        yield ['{% block test %} {% endblock %}'];
        yield ['{% deprecated test %}'];
        yield ['{% flush %}'];
        yield ["{{ part.setName('test') }}"];
        yield ['{{ part.setCategory(null) }}'];
    }

    #[DataProvider('twigDataProvider')]
    public function testTwigFeatures(string $twig): void
    {
        $options = new LabelOptions();
        $options->setSupportedElement(LabelSupportedElement::PART);
        $options->setLines($twig);
        $options->setProcessMode(LabelProcessMode::TWIG);

        $twig = $this->service->createSandbox($options);
        $str = $twig->render('lines', [
            'part' => new Part(),
            'lot' => new PartLot(),
            'location' => new StorageLocation(),
        ]);

        $this->assertIsString($str);
    }

    public function testTypeLabelFunctions(): void
    {
        $options = new LabelOptions();
        $options->setSupportedElement(LabelSupportedElement::PART);
        $options->setLines('{{ type_label(part) }}|{{ type_label_p(part) }}');
        $options->setProcessMode(LabelProcessMode::TWIG);

        $twig = $this->service->createSandbox($options);

        $this->assertSame('Part|Parts', $twig->render('lines', ['part' => new Part()]));
    }

    public function testDebugVarsFunction(): void
    {
        $options = new LabelOptions();
        $options->setSupportedElement(LabelSupportedElement::PART);
        $options->setLines('{{ debug_vars() }}');
        $options->setProcessMode(LabelProcessMode::TWIG);

        $twig = $this->service->createSandbox($options);
        $str = $twig->render('lines', [
            'part' => new Part(),
            'page' => 1,
            'install_title' => 'Part-DB',
        ]);

        $this->assertStringContainsString('part</b>: App\Entity\Parts\Part', $str);
        $this->assertStringContainsString('page</b>: 1 (integer)', $str);
        $this->assertStringContainsString('install_title</b>: Part-DB (string)', $str);
    }

    #[DataProvider('twigNotAllowedDataProvider')]
    public function testTwigForbidden(string $twig): void
    {
        $this->expectException(SecurityError::class);

        $options = new LabelOptions();
        $options->setSupportedElement(LabelSupportedElement::PART);
        $options->setLines($twig);
        $options->setProcessMode(LabelProcessMode::TWIG);

        $twig = $this->service->createSandbox($options);
        $str = $twig->render('lines', [
            'part' => new Part(),
            'lot' => new PartLot(),
            'location' => new StorageLocation(),
        ]);

        $this->assertIsString($str);
    }

    private function loginAs(string $username): void
    {
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => $username]);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function renderWithStorageLocation(string $template): string
    {
        $options = new LabelOptions();
        $options->setSupportedElement(LabelSupportedElement::STORELOCATION);
        $options->setLines($template);
        $options->setProcessMode(LabelProcessMode::TWIG);

        $location = self::getContainer()->get(EntityManagerInterface::class)->find(StorageLocation::class, 1);

        return $this->service->createSandbox($options)->render('lines', ['element' => $location]);
    }

    public static function associatedPartsFunctionsProvider(): \Iterator
    {
        yield ['{% for p in associated_parts(element) %}{{ p.name }}{% endfor %}'];
        yield ['{{ associated_parts_count(element) }}'];
        yield ['{% for p in associated_parts_r(element) %}{{ p.name }}{% endfor %}'];
        yield ['{{ associated_parts_count_r(element) }}'];
    }

    #[DataProvider('associatedPartsFunctionsProvider')]
    public function testAssociatedPartsAllowedWithPartsRead(string $template): void
    {
        $this->loginAs('admin');
        //Must render without throwing a permission error
        $this->expectNotToPerformAssertions();
        $this->renderWithStorageLocation($template);
    }

    #[DataProvider('associatedPartsFunctionsProvider')]
    public function testAssociatedPartsDeniedWithoutPartsRead(string $template): void
    {
        $this->loginAs('noread');
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('parts.read');
        $this->renderWithStorageLocation($template);
    }

    public function testUserEmailNotAccessible(): void
    {
        //Email addresses must not be accessible in label templates, not even the own one
        $this->loginAs('admin');
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'admin']);

        $options = new LabelOptions();
        $options->setSupportedElement(LabelSupportedElement::PART);
        $options->setLines('{{ user.email }}');
        $options->setProcessMode(LabelProcessMode::TWIG);

        $this->expectException(SecurityError::class);
        $this->service->createSandbox($options)->render('lines', ['user' => $user]);
    }

    public function testAllowedMethodsExist(): void
    {
        $missing = [];
        foreach ((new \ReflectionClass(SandboxedTwigFactory::class))->getConstant('ALLOWED_METHODS') as $class => $methods) {
            foreach ($methods as $method) {
                //__toString() is only implemented by some elements
                if ($method !== '__toString' && !method_exists($class, $method)) {
                    $missing[] = $class.'::'.$method;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    public function testPartLotProperties(): void
    {
        $lot = (new PartLot())->setUserBarcode('BARCODE')->setNeedsRefill(true);
        $options = new LabelOptions();
        $options->setLines('{{ element.userBarcode }} {{ element.needsRefill ? "refill" }}');
        $options->setProcessMode(LabelProcessMode::TWIG);

        $this->assertSame('BARCODE refill', $this->service->createSandbox($options)->render('lines', ['element' => $lot]));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function renderLines(string $lines, array $context): string
    {
        $options = (new LabelOptions())->setSupportedElement(LabelSupportedElement::PART)
            ->setProcessMode(LabelProcessMode::TWIG)->setLines($lines);

        return $this->service->createSandbox($options)->render('lines', $context);
    }

    private function createPartWithPrice(): Part
    {
        $part = new Part();
        $part->setManufacturingStatus(ManufacturingStatus::ACTIVE);
        $part->getEdaInfo()->setReferencePrefix('R')->setKicadSymbol('Device:R');
        $orderdetail = (new Orderdetail())->setSupplierPartNr('ABC-1');
        $orderdetail->addPricedetail((new Pricedetail())->setPrice(BigDecimal::of('1.5')));
        $part->addOrderdetail($orderdetail);

        return $part;
    }

    #[TestWith(['{{ part.orderdetails[0].supplierPartNr }}', 'ABC-1'])]
    #[TestWith(['{{ part.orderdetails[5].supplierPartNr|default("none") }}', 'none'])]
    #[TestWith(['{{ part.orderdetails|length }}', '1'])]
    #[TestWith(['{% for o in part.orderdetails %}{% for p in o.pricedetails %}{{ p.price }}{% endfor %}{% endfor %}', '1.50000'])]
    #[TestWith(['{{ part.manufacturingStatus.value }}', 'active'])]
    #[TestWith(['{{ part.edaInfo.referencePrefix }} {{ part.edaInfo.kicadSymbol }}', 'R Device:R'])]
    public function testReadableValues(string $lines, string $expected): void
    {
        $this->assertSame($expected, $this->renderLines($lines, ['part' => $this->createPartWithPrice()]));
    }

    public function testPricesCanBeFormatted(): void
    {
        $result = $this->renderLines('{{ part.orderdetails[0].pricedetails[0].price|format_money }}|{{ part.orderdetails[0].pricedetails[0].pricePerUnit|format_money }}',
            ['part' => $this->createPartWithPrice()]);

        $this->assertMatchesRegularExpression('/1[.,]50.*\|.*1[.,]50/u', $result);
    }

    #[TestWith(['{{ part.orderdetails[0].setSupplierPartNr("x") }}'])]
    #[TestWith(['{{ part.orderdetails.clear() }}'])]
    #[TestWith(['{{ part.edaInfo.setValue("x") }}'])]
    public function testListItemsAndEdaInfoCanNotBeChanged(string $lines): void
    {
        $this->expectException(SecurityError::class);
        $this->renderLines($lines, ['part' => $this->createPartWithPrice()]);
    }

    /**
     * The label preview uses elements which are not saved in the database.
     */
    #[TestWith(['{% for p in associated_parts(location) %}x{% endfor %}{% for p in associated_parts_r(location) %}x{% endfor %}', ''])]
    #[TestWith(['{{ associated_parts_count(location) }}{{ associated_parts_count_r(location) }}', '00'])]
    #[TestWith(['{{ entity_url(location, "list_parts") }}', '#'])]
    public function testFunctionsWithUnsavedElement(string $lines, string $expected): void
    {
        $this->loginAs('admin');
        $this->assertSame($expected, $this->renderLines($lines, ['location' => new StorageLocation()]));
    }

    public function testEntityURL(): void
    {
        $part = self::getContainer()->get(EntityManagerInterface::class)->find(Part::class, 1);
        $this->assertStringEndsWith('/part/1/info', $this->renderLines('{{ entity_url(part) }}', ['part' => $part]));
    }
}
