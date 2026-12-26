<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Security;

use League\Bundle\OAuth2ServerBundle\Security\Passport\Badge\ScopeBadge;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RateLimiter\PeekableRequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Exempts requests with a valid API or OAuth token from the login throttling.
 *
 * Every API request is a login for Symfony. Without this, a client with a valid token is locked out, if somebody else
 * behind the same IP address (e.g. a proxy) used wrong passwords, or by many parallel requests, as each of them counts
 * as an attempt until it is finished.
 *
 * The passport of a token only exists, if the token was already verified. Wrong tokens never get this far and are still
 * counted as failed logins.
 */
#[AsDecorator('security.login_throttling.main.limiter')]
final readonly class TokenAwareLoginRateLimiter implements PeekableRequestRateLimiterInterface, EventSubscriberInterface
{
    private const VALID_TOKEN_ATTRIBUTE = '_partdb_valid_token';

    public function __construct(
        private PeekableRequestRateLimiterInterface $decorated,
        private RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        //Must run before Symfony's LoginThrottlingListener (priority 2080)
        return [CheckPassportEvent::class => ['checkPassport', 2090]];
    }

    public function checkPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        $this->requestStack->getMainRequest()?->attributes->set(
            self::VALID_TOKEN_ATTRIBUTE,
            $passport->hasBadge(ApiTokenBadge::class) || $passport->hasBadge(ScopeBadge::class)
        );
    }

    public function consume(Request $request): RateLimit
    {
        return $this->isExempt($request) ? (new NoLimiter())->consume() : $this->decorated->consume($request);
    }

    public function peek(Request $request): RateLimit
    {
        return $this->isExempt($request) ? (new NoLimiter())->consume(0) : $this->decorated->peek($request);
    }

    public function reset(Request $request): void
    {
        if (!$this->isExempt($request)) {
            $this->decorated->reset($request);
        }
    }

    private function isExempt(Request $request): bool
    {
        return $request->attributes->get(self::VALID_TOKEN_ATTRIBUTE) === true;
    }
}
