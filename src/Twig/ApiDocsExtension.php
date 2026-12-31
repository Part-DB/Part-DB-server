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


namespace App\Twig;

use App\Services\OAuth\ApiDocsOAuthClient;
use Twig\Attribute\AsTwigFunction;

final readonly class ApiDocsExtension
{
    public function __construct(private ApiDocsOAuthClient $apiDocsOAuthClient)
    {
    }

    /**
     * Returns the ID of the OAuth client to use for the interactive API documentation, or null if it can not be used.
     */
    #[AsTwigFunction(name: 'api_docs_oauth_client')]
    public function apiDocsOAuthClient(string $redirectUri): ?string
    {
        return $this->apiDocsOAuthClient->getIdentifier($redirectUri);
    }

    /**
     * Returns the address, under which the documentation has to be opened to be able to log in, or null if this is not the problem.
     */
    #[AsTwigFunction(name: 'api_docs_oauth_required_uri')]
    public function apiDocsOAuthRequiredUri(string $redirectUri): ?string
    {
        return $this->apiDocsOAuthClient->getRequiredBaseUri($redirectUri);
    }

    /**
     * Returns true if the login is not available, because the configured DEFAULT_URI does not use HTTPS.
     */
    #[AsTwigFunction(name: 'api_docs_oauth_uri_insecure')]
    public function apiDocsOAuthUriInsecure(): bool
    {
        return $this->apiDocsOAuthClient->isDefaultUriInsecure();
    }
}
