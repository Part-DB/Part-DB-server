<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\InfoProviderSystem;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Services\InfoProviderSystem\BulkInfoProviderService;
use App\Services\InfoProviderSystem\DTOs\BulkSearchFieldMappingDTO;
use App\Services\InfoProviderSystem\DTOs\BulkSearchResponseDTO;
use App\Services\InfoProviderSystem\DTOs\ProviderInfoDTO;
use App\Services\InfoProviderSystem\DTOs\SearchResultDTO;
use App\Services\InfoProviderSystem\DTOtoEntityConverter;
use App\Services\InfoProviderSystem\ExistingPartFinder;
use App\Services\InfoProviderSystem\InfoProviderRateLimiter;
use App\Services\InfoProviderSystem\PartInfoRetriever;
use App\Services\InfoProviderSystem\ProviderRegistry;
use App\Services\InfoProviderSystem\Providers\InfoProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[Group('DB')]
final class BulkInfoProviderServiceTest extends KernelTestCase
{
    private int $failedRequests = 0;

    /**
     * @param Part[] $parts
     */
    private function search(array $parts): BulkSearchResponseDTO
    {
        $failing = $this->createStub(InfoProviderInterface::class);
        $failing->method('isActive')->willReturn(true);
        $failing->method('getProviderInfo')->willReturn(new ProviderInfoDTO(key: 'bulk_test_failing', name: 'Failing shop'));
        $failing->method('searchByKeyword')->willReturnCallback(function (): never {
            ++$this->failedRequests;
            throw new \RuntimeException('HTTP 503');
        });

        $working = $this->createStub(InfoProviderInterface::class);
        $working->method('isActive')->willReturn(true);
        $working->method('getProviderInfo')->willReturn(new ProviderInfoDTO(key: 'bulk_test_working', name: 'Working shop'));
        $working->method('searchByKeyword')->willReturnCallback(static fn (string $keyword): array => [
            new SearchResultDTO(provider_key: 'bulk_test_working', provider_id: $keyword, name: $keyword, description: ''),
        ]);

        $container = self::getContainer();
        $registry = new ProviderRegistry([$failing, $working]);
        $retriever = new PartInfoRetriever($registry, $container->get(DTOtoEntityConverter::class), new ArrayAdapter(),
            $container->get(InfoProviderRateLimiter::class), false);
        $service = new BulkInfoProviderService($retriever, $container->get(ExistingPartFinder::class), $registry,
            $container->get(EntityManagerInterface::class), new NullLogger());

        return $service->performBulkSearch($parts, [new BulkSearchFieldMappingDTO('name', ['bulk_test_failing', 'bulk_test_working'])]);
    }

    public function testResultsOfOtherProvidersAreKeptIfOneFails(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $category = $em->getRepository(Category::class)->findOneBy([]);
        $parts = [];
        for ($i = 0; $i < 5; ++$i) {
            $parts[$i] = new Part();
            $parts[$i]->setName('Bulk search '.$i);
            $parts[$i]->setCategory($category);
            $em->persist($parts[$i]);
        }
        $em->flush();

        $response = $this->search($parts);

        self::assertCount(5, $response->partResults);
        foreach ($response->partResults as $result) {
            self::assertCount(1, $result->searchResults);
            self::assertSame(['Failing shop: HTTP 503'], $result->errors);
        }
        //The failing provider is not tried again for every single part
        self::assertSame(3, $this->failedRequests);
    }

    public function testSupplierCacheIsReset(): void
    {
        self::bootKernel();
        $service = self::getContainer()->get(BulkInfoProviderService::class);
        $cache = new \ReflectionProperty($service, 'supplierCache');
        $cache->setValue($service, ['test' => null]);

        self::getContainer()->get('services_resetter')->reset();
        self::assertSame([], $cache->getValue($service));
    }
}
