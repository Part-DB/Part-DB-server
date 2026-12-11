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

        //Replace $$INSTANCE_NAME$$ (the issuer, see scheb_2fa.yaml) with the current instance name. It is read here and not
        //in the config, so a changed name applies without a restart in worker mode. The otpauth URI encodes the issuer
        //like rawurlencode() in both the label and the query.
        $qr_content = str_replace(rawurlencode('$$INSTANCE_NAME$$'), rawurlencode($this->customizationSettings->instanceName), $qr_content);

        return str_replace(urlencode('$$DOMAIN$$'), $domain, $qr_content);
    }

    public function generateSecret(): string
    {
        return $this->inner->generateSecret();
    }
}
