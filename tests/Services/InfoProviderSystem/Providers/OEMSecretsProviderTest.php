<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem\Providers;

use App\Services\InfoProviderSystem\Providers\OEMSecretsProvider;
use App\Settings\InfoProviderSystem\OEMSecretsSettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class OEMSecretsProviderTest extends TestCase
{
    public function testDescriptionAndRanges(): void
    {
        $settings = SettingsTestHelper::createSettingsDummy(OEMSecretsSettings::class);
        $settings->apiKey = 'test';
        $settings->parseParams = true;
        $settings->keepZeroPrices = true;
        $description = 'Supply:1...5V;Range:2.5~3.5A;Tolerance:±5%;'.str_repeat('a', 55).'µµµµ end';
        $provider = new OEMSecretsProvider(new MockHttpClient(new JsonMockResponse(['stock' => [[
            'part_number' => 'X', 'source_part_number' => 'X', 'manufacturer' => 'ACME', 'category' => 'Test', 'description' => $description,
        ]]])), $settings, new ArrayAdapter());

        $part = array_values($provider->searchByKeyword('X'))[0];
        self::assertSame(mb_substr($description, 0, 100).'...', $part->description);
        self::assertTrue(mb_check_encoding($part->description, 'UTF-8'));

        [$supply, $range, $tolerance] = $part->parameters;
        self::assertSame([1.0, 5.0, 'V'], [$supply->value_min, $supply->value_max, $supply->unit]);
        self::assertSame([2.5, 3.5, 'A'], [$range->value_min, $range->value_max, $range->unit]);
        self::assertSame('±5%', $tolerance->value_text);
    }
}
