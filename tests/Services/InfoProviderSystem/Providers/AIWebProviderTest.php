<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem\Providers;

use App\Services\InfoProviderSystem\AIPartInfoExtractor;
use App\Services\InfoProviderSystem\CreateFromUrlHelper;
use App\Services\InfoProviderSystem\DTOJsonSchemaConverter;
use App\Services\InfoProviderSystem\DTOs\BrowserSubmittedPage;
use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\Providers\AIWebProvider;
use App\Services\InfoProviderSystem\SubmittedPageStorage;
use App\Settings\InfoProviderSystem\AIWebExtractorSettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;

final class AIWebProviderTest extends TestCase
{
    public function testCachedResultIsNotUsedForAnotherSubmittedPage(): void
    {
        $url = 'https://8.8.8.8/product';
        $cache = new ArrayAdapter();
        foreach (['' => 'Old result', '_'.hash('xxh3', '<html>known</html>') => 'Result of the submitted page'] as $suffix => $name) {
            $item = $cache->getItem('ai_web_'.hash('xxh3', $url).$suffix);
            $item->set(new PartDetailDTO(provider_key: 'ai_web', provider_id: $url, name: $name, description: ''));
            $cache->save($item);
        }

        $storage = $this->createStub(SubmittedPageStorage::class);
        $storage->method('retrieve')->willReturnCallback(static fn (string $token): BrowserSubmittedPage => new BrowserSubmittedPage($url, '<html>'.$token.'</html>', 'Title'));
        $provider = new AIWebProvider(
            new MockHttpClient(),
            SettingsTestHelper::createSettingsDummy(AIWebExtractorSettings::class),
            //Without its dependencies, the extractor fails as soon as it is used
            (new \ReflectionClass(AIPartInfoExtractor::class))->newInstanceWithoutConstructor(),
            new DTOJsonSchemaConverter(),
            $cache,
            (new \ReflectionClass(CreateFromUrlHelper::class))->newInstanceWithoutConstructor(),
            $storage,
        );
        $getName = static fn (array $options): string => $provider->getDetails($url, $options + [AIWebProvider::OPTION_SKIP_DELEGATION => true])->name;

        self::assertSame('Old result', $getName([]));
        self::assertSame('Result of the submitted page', $getName([AIWebProvider::OPTION_SUBMITTED_PAGE_TOKEN => 'known']));

        //Another version of the page has to be analyzed again
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('LLM invocation failed');
        $getName([AIWebProvider::OPTION_SUBMITTED_PAGE_TOKEN => 'changed']);
    }
}
