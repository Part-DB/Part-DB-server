<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Services\UserSystem\TFA;

use App\Settings\SystemSettings\CustomizationSettings;
use Scheb\TwoFactorBundle\Model\Google\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Google\GoogleAuthenticatorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\RequestStack;

#[AsDecorator(GoogleAuthenticatorInterface::class)]
readonly class DecoratedGoogleAuthenticator implements GoogleAuthenticatorInterface
{

    public function __construct(
        #[AutowireDecorated]
        private GoogleAuthenticatorInterface $inner,
        private RequestStack $requestStack,
        private CustomizationSettings $customizationSettings)
    {

    }

    public function checkCode(TwoFactorInterface $user, string $code): bool
    {
        return $this->inner->checkCode($user, $code);
    }

    public function getQRContent(TwoFactorInterface $user): string
    {
        $qr_content = $this->inner->getQRContent($user);

        //Replace $$DOMAIN$$ with the current domain
        $request = $this->requestStack->getCurrentRequest();

        //If no request is available, just put "Part-DB" as domain
        $domain = "Part-DB";

        if ($request !== null) {
            $domain = $request->getHttpHost();
        }

        //Domain must be url encoded
        $domain = urlencode($domain);

        //Replace $$INSTANCE_NAME$$ with the name of this instance. It is used as part of the path, so spaces must be encoded as %20
        return str_replace(
            [urlencode('$$DOMAIN$$'), urlencode('$$INSTANCE_NAME$$')],
            [$domain, rawurlencode($this->getIssuer())],
            $qr_content
        );
    }

    /**
     * Returns the name of this instance in a form that can be used as issuer.
     * An issuer must not contain colons, as they separate the issuer from the account name.
     */
    private function getIssuer(): string
    {
        $issuer = trim((string) preg_replace('/[\s:]+/u', ' ', $this->customizationSettings->instanceName));

        return $issuer !== '' ? $issuer : 'Part-DB';
    }

    public function generateSecret(): string
    {
        return $this->inner->generateSecret();
    }
}
