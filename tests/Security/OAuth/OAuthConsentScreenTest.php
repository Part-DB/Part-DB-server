<?php

declare(strict_types=1);

namespace App\Tests\Security\OAuth;

use App\Entity\UserSystem\DynamicallyRegisteredOAuthClient;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('DB')]
final class OAuthConsentScreenTest extends WebTestCase
{
    use OAuthFlowTrait;

    public static function registrationProvider(): \Iterator
    {
        yield 'registered by an admin' => [false];
        yield 'self-registered' => [true];
    }

    #[DataProvider('registrationProvider')]
    public function testConsentScreenShowsTargetAndOrigin(bool $selfRegistered): void
    {
        $this->bootWithApp();
        if ($selfRegistered) {
            $this->em()->persist(new DynamicallyRegisteredOAuthClient($this->em()->find(Client::class, $this->app->getIdentifier())));
            $this->em()->flush();
        }

        $this->client->loginUser($this->findUser('admin'));
        $crawler = $this->client->request('GET', $this->authorizeUrl(str_repeat('a', 64)));

        self::assertResponseIsSuccessful();
        self::assertSame(self::REDIRECT_URI, $crawler->filter('#oauth_redirect_uri')->text());
        self::assertCount($selfRegistered ? 1 : 0, $crawler->filter('#oauth_self_registered'));
    }
}
