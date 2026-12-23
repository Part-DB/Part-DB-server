<?php

declare(strict_types=1);

namespace App\Tests\Security\OAuth;

use App\Services\OAuth\OAuthClientAdminManager;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('DB')]
final class OAuthClientDeactivationTest extends WebTestCase
{
    use OAuthFlowTrait;

    public function testDeactivationRevokesTokens(): void
    {
        $this->bootWithApp();
        $token = $this->connect('admin');
        self::assertSame(200, $this->apiStatus($token['access_token']));

        $manager = static::getContainer()->get(OAuthClientAdminManager::class);
        $update = fn (bool $active) => $manager->updateClient($this->app->getIdentifier(), 'Test App',
            [self::REDIRECT_URI], ['read_only'], $active);

        $update(false);
        self::assertSame(401, $this->apiStatus($token['access_token']));

        //The tokens must stay revoked, when the app is activated again
        $update(true);
        self::assertSame(401, $this->apiStatus($token['access_token']));
        self::assertNull($this->requestToken(['grant_type' => 'refresh_token', 'refresh_token' => $token['refresh_token']]));
    }
}
