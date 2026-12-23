<?php

declare(strict_types=1);

namespace App\Tests\Security\OAuth;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('DB')]
final class OAuthConsentPermissionTest extends WebTestCase
{
    use OAuthFlowTrait;

    public function testConsentRequiresTokenPermission(): void
    {
        $this->bootWithApp();
        $this->client->loginUser($this->findUser('noread'));
        $this->client->request('GET', $this->authorizeUrl(str_repeat('a', 64)));

        self::assertResponseStatusCodeSame(403);
    }
}
