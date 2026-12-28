<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem;

use App\Services\InfoProviderSystem\CreateFromUrlHelper;
use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\DTOs\ProviderInfoDTO;
use App\Services\InfoProviderSystem\DTOs\SearchResultDTO;
use App\Services\InfoProviderSystem\DTOtoEntityConverter;
use App\Services\InfoProviderSystem\InfoProviderRateLimiter;
use App\Services\InfoProviderSystem\PartInfoRetriever;
use App\Services\InfoProviderSystem\ProviderRegistry;
use App\Services\InfoProviderSystem\Providers\InfoProviderInterface;
use App\Services\InfoProviderSystem\Providers\URLHandlerInfoProviderInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CreateFromUrlHelperTest extends KernelTestCase
{
    /**
     * @param string[] $foundIDs The provider IDs returned by the search
     */
    private function delegate(string $urlID, array $foundIDs, bool $hasDetails = false): ?SearchResultDTO
    {
        $provider = $this->createStubForIntersectionOfInterfaces([InfoProviderInterface::class, URLHandlerInfoProviderInterface::class]);
        $provider->method('isActive')->willReturn(true);
        $provider->method('getProviderInfo')->willReturn(new ProviderInfoDTO(key: 'url_test_shop', name: 'Shop'));
        $provider->method('getHandledDomains')->willReturn(['shop.example']);
        $provider->method('getIDFromURL')->willReturn($urlID);
        $provider->method('searchByKeyword')->willReturn(array_map(static fn (string $id): SearchResultDTO => new SearchResultDTO(
            provider_key: 'url_test_shop', provider_id: $id, name: 'Part '.$id, description: ''), $foundIDs));
        if ($hasDetails) {
            $provider->method('getDetails')->willReturn(new PartDetailDTO(
                provider_key: 'url_test_shop', provider_id: $urlID, name: 'Details', description: ''));
        } else {
            $provider->method('getDetails')->willThrowException(new \RuntimeException('Not found'));
        }

        $caller = $this->createStub(InfoProviderInterface::class);
        $caller->method('getProviderInfo')->willReturn(new ProviderInfoDTO(key: 'generic_web', name: 'Web'));

        self::bootKernel();
        $registry = new ProviderRegistry([$provider]);
        $retriever = new PartInfoRetriever($registry, self::getContainer()->get(DTOtoEntityConverter::class), new ArrayAdapter(),
            self::getContainer()->get(InfoProviderRateLimiter::class), false);
        $helper = new CreateFromUrlHelper($this->createStub(Security::class), $registry, $retriever, static fn () => $caller, static fn () => $caller);

        return $helper->delegateToOtherProvider('https://shop.example/dp/'.$urlID, $caller);
    }

    public function testThePartWithTheIdOfTheUrlIsUsed(): void
    {
        self::assertSame('1017673', $this->delegate('1017673', ['999', '1017673'])?->provider_id);
        //The ID can be written differently in the URL, but an exact match is preferred
        self::assertSame('FI321/SE', $this->delegate('fi321_se', ['FI321', 'FI321/SE'])?->provider_id);
        self::assertSame('LM317N', $this->delegate('LM317N', ['LM317-N', 'LM317N'])?->provider_id);
    }

    public function testOtherPartsAreNotUsed(): void
    {
        self::assertNull($this->delegate('1017673', ['999']));
        self::assertNull($this->delegate('1017673', []));
    }

    public function testDetailsAreUsedIfTheSearchDoesNotFindTheId(): void
    {
        self::assertSame('Details', $this->delegate('1017673', ['999'], true)?->name);
    }
}
