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

namespace App\Tests\Entity;

use App\Entity\Parts\InfoProviderReference;
use App\Entity\Parts\Part;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Services\InfoProviderSystem\DTOs\PriceDTO;
use App\Services\InfoProviderSystem\DTOs\PurchaseInfoDTO;
use App\Services\InfoProviderSystem\DTOtoEntityConverter;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class PartDataValidationTest extends KernelTestCase
{
    /**
     * @return string[] The property paths of all violations
     */
    private function violationPaths(object $object): array
    {
        $paths = [];
        foreach (self::getContainer()->get(ValidatorInterface::class)->validate($object) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    public static function providerUrlProvider(): \Generator
    {
        yield 'https' => ['https://example.com/part', true];
        yield 'http' => ['http://example.com/part', true];
        yield 'without scheme' => ['example.com/part', true];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'obfuscated javascript' => [" JaVa\tScript:alert(1)", false];
        yield 'data' => ['data:text/html,<script>alert(1)</script>', false];
    }

    #[DataProvider('providerUrlProvider')]
    public function testProviderUrlScheme(string $url, bool $valid): void
    {
        $part = (new Part())->setName('Test');
        $part->setProviderReference(InfoProviderReference::providerReference('test', '1', $url));

        $this->assertSame($valid, !in_array('providerReference.provider_url', $this->violationPaths($part), true));
    }

    public function testDuplicatePriceQuantityIsInvalid(): void
    {
        $orderdetail = new Orderdetail();
        $orderdetail->addPricedetail((new Pricedetail())->setMinDiscountQuantity(1)->setPrice(BigDecimal::of('1')));
        $orderdetail->addPricedetail((new Pricedetail())->setMinDiscountQuantity(10)->setPrice(BigDecimal::of('2')));
        $pricePaths = fn (): array => array_values(array_filter($this->violationPaths($orderdetail),
            static fn (string $path): bool => str_starts_with($path, 'pricedetails')));
        $this->assertSame([], $pricePaths());

        $orderdetail->addPricedetail((new Pricedetail())->setMinDiscountQuantity(10)->setPrice(BigDecimal::of('3')));
        $paths = $pricePaths();
        $this->assertCount(1, $paths);
        $this->assertStringEndsWith('.min_discount_quantity', $paths[0]);
    }

    public function testInfoProviderPricesAreReducedToOnePerQuantity(): void
    {
        $dto = new PurchaseInfoDTO('Supplier', '1234', [
            new PriceDTO(1.0, '1.5', 'EUR'),
            new PriceDTO(1.0, '1.7', 'USD'),
            new PriceDTO(10.0, '1.2', 'EUR'),
        ]);

        $orderdetail = self::getContainer()->get(DTOtoEntityConverter::class)->convertPurchaseInfo($dto);

        $prices = [];
        foreach ($orderdetail->getPricedetails() as $pricedetail) {
            $prices[(string) $pricedetail->getMinDiscountQuantity()] = $pricedetail->getPrice()->toFloat();
        }
        $this->assertSame(['1' => 1.5, '10' => 1.2], $prices);
        $this->assertCount(2, $orderdetail->getPricedetails());
    }
}
