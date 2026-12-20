<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\DataFixtures\APITokenFixtures;
use App\Entity\UserSystem\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BrowserLoginVoterTest extends WebTestCase
{
    public static function protectedPageProvider(): \Generator
    {
        foreach ([APITokenFixtures::TOKEN_READONLY, APITokenFixtures::TOKEN_FULL] as $token) {
            foreach (['/en/user/settings', '/en/user/2fa_backup_codes', '/en/webauthn/register', '/en/user/api_token/create', '/en/settings'] as $url) {
                yield $token.' '.$url => [$token, $url];
            }
        }
    }

    #[DataProvider('protectedPageProvider')]
    public function testApiTokenCanNotAccessProtectedPages(string $token, string $url): void
    {
        $client = self::createClient();
        $client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testBrowserLoginCanAccessUserSettings(): void
    {
        $client = self::createClient();
        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $client->loginUser($user);
        $client->request('GET', '/en/user/settings');

        self::assertResponseIsSuccessful();
    }
}
