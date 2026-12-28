<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem\Providers;

use App\Services\InfoProviderSystem\Providers\ReicheltProvider;
use App\Settings\InfoProviderSystem\ReicheltSettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ReicheltProviderTest extends TestCase
{
    public function testSearchTermIsEncoded(): void
    {
        $requestedURL = null;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requestedURL): MockResponse {
            $requestedURL = $url;

            return new MockResponse('<html></html>');
        });
        $provider = new ReicheltProvider($client, SettingsTestHelper::createSettingsDummy(ReicheltSettings::class));

        self::assertSame([], $provider->searchByKeyword('1/4W 5% #a?b'));
        self::assertStringEndsWith('/shop/search/1%2F4W%205%25%20%23a%3Fb', (string) $requestedURL);
    }
}
