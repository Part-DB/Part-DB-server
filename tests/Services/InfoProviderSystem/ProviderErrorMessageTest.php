<?php

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem;

use App\Services\InfoProviderSystem\ProviderErrorMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderErrorMessageTest extends TestCase
{
    public static function messageProvider(): \Iterator
    {
        yield ['HTTP 403 returned for "https://api.example.com/search?term=a&apiKey=SECRET".', 'HTTP 403 returned for "https://api.example.com/search?…".'];
        yield ['Timeout for "https://user:SECRET@example.com/path".', 'Timeout for "https://example.com/path".'];
        yield ['Failed: http://example.com/#token=SECRET and more', 'Failed: http://example.com/?… and more'];
        yield ['No part found with ID BC547?', 'No part found with ID BC547?'];
    }

    #[DataProvider('messageProvider')]
    public function testRedact(string $message, string $expected): void
    {
        self::assertSame($expected, ProviderErrorMessage::redact($message));
    }
}
