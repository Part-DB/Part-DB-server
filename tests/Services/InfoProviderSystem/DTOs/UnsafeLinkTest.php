<?php

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem\DTOs;

use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\DTOs\PurchaseInfoDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnsafeLinkTest extends TestCase
{
    public static function urlProvider(): \Iterator
    {
        yield ['https://example.com/part', 'https://example.com/part'];
        yield ['//example.com/part', '//example.com/part'];
        yield [' https://example.com/part ', 'https://example.com/part'];
        yield ['javascript:alert(1)', null];
        yield [" JavaScript:alert(1)", null];
        yield ["java\tscript:alert(1)", null];
        yield ['data:text/html,test', null];
    }

    #[DataProvider('urlProvider')]
    public function testLinksAreSanitized(string $url, ?string $expected): void
    {
        $dto = new PartDetailDTO(provider_key: 'test', provider_id: '1', name: 'n', description: 'd',
            provider_url: $url, manufacturer_product_url: $url);
        $purchase = new PurchaseInfoDTO(distributor_name: 'd', order_number: '1', prices: [], product_url: $url);

        self::assertSame($expected, $dto->provider_url);
        self::assertSame($expected, $dto->manufacturer_product_url);
        self::assertSame($expected, $purchase->product_url);
    }
}
