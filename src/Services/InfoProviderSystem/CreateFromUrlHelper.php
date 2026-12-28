<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\Services\InfoProviderSystem;

use App\Exceptions\ProviderIDNotSupportedException;
use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\DTOs\SearchResultDTO;
use App\Services\InfoProviderSystem\Providers\AIWebProvider;
use App\Services\InfoProviderSystem\Providers\GenericWebProvider;
use App\Services\InfoProviderSystem\Providers\InfoProviderInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

final readonly class CreateFromUrlHelper
{
    public function __construct(private Security $security,
        private ProviderRegistry $providerRegistry,
        private PartInfoRetriever $infoRetriever,
        //Closures are needed here, as the providers depend on this service themselves (circular reference otherwise)
        /** @var \Closure(): GenericWebProvider */
        #[AutowireServiceClosure(GenericWebProvider::class)]
        private \Closure $genericWebProvider,
        /** @var \Closure(): AIWebProvider */
        #[AutowireServiceClosure(AIWebProvider::class)]
        private \Closure $aiWebProvider,
    )
    {
    }

    /**
     * Checks if at least one provider can create parts from an URL and the current user is allowed to use it.
     * This is used to determine if the "From URL" feature should be shown to the user.
     * @return bool
     */
    public function canCreateFromUrl(): bool
    {
        if (!$this->security->isGranted('@info_providers.create_parts')) {
            return false;
        }

        //Check if either the generic web provider or the ai web provider is active
        //We retrieve them directly instead of via the registry, as initializing the registry checks the active state
        //of all providers, which can be expensive (e.g. DB queries for OAuth tokens)
        return ($this->genericWebProvider)()->isActive() || ($this->aiWebProvider)()->isActive();
    }

    /**
     * Delegates the URL to another provider if possible, otherwise return null
     * @param  string  $url
     * @return SearchResultDTO|null
     */
    public function delegateToOtherProvider(string $url, InfoProviderInterface $callingInfoProvider): ?SearchResultDTO
    {
        //Extract domain from url:
        $host = parse_url($url, PHP_URL_HOST);
        if ($host === false || $host === null) {
            return null;
        }

        $provider = $this->providerRegistry->getProviderHandlingDomain($host);

        if ($provider !== null && $provider->isActive() && $provider->getProviderInfo()->key !== $callingInfoProvider->getProviderInfo()->key) {
            try {
                $id = $provider->getIDFromURL($url);
                if ($id !== null) {
                    //The search can also return other parts (e.g. if the ID is mentioned in their description)
                    $results = $this->infoRetriever->searchByKeyword($id, [$provider]);
                    $result = array_find($results, static fn (SearchResultDTO $dto): bool => strcasecmp($dto->provider_id, $id) === 0)
                        ?? array_find($results, fn (SearchResultDTO $dto): bool => $this->isSameID($dto->provider_id, $id));
                    if ($result !== null) {
                        return $result;
                    }

                    //Not every provider can search for its IDs, but the details can be retrieved directly
                    return $this->tryToGetDetails($provider, $id);
                }
                return null;
            } catch (ProviderIDNotSupportedException $e) {
                //Ignore and continue
                return null;
            }
        }

        return null;
    }

    private function tryToGetDetails(InfoProviderInterface $provider, string $id): ?PartDetailDTO
    {
        try {
            $details = $this->infoRetriever->getDetails($provider->getProviderInfo()->key, $id);
        } catch (\Exception) {
            //The provider does not know the ID, so the calling provider has to handle the URL itself
            return null;
        }

        return $this->isSameID($details->provider_id, $id) ? $details : null;
    }

    /**
     * Compares the IDs without case and special characters, as they can be written differently in URLs (e.g. "fi321_se" for "FI321/SE")
     */
    private function isSameID(string $id1, string $id2): bool
    {
        $normalize = static fn (string $id): string => strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', rawurldecode($id)) ?? $id);

        return $normalize($id1) === $normalize($id2);
    }

    /**
     * Delegates the URL to another provider if possible and returns the details, otherwise return null
     * @param  string  $url
     * @param  InfoProviderInterface  $callingInfoProvider
     * @return PartDetailDTO|null
     */
    public function delegateToOtherProviderDetails(string $url, InfoProviderInterface $callingInfoProvider): ?PartDetailDTO
    {
        $delegatedResult = $this->delegateToOtherProvider($url, $callingInfoProvider);
        if ($delegatedResult !== null) {
            return $this->infoRetriever->getDetailsForSearchResult($delegatedResult);
        }

        return null;
    }
}
