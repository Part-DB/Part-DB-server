<?php

declare(strict_types=1);

namespace App\Tests\Security\OAuth;

use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Connects an app via the real consent screen and code exchange.
 */
trait OAuthFlowTrait
{
    private const REDIRECT_URI = 'https://client.example.invalid/callback';

    private KernelBrowser $client;
    private Client $app;

    private function bootWithApp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->app = new Client('Test App', 'test-app-'.bin2hex(random_bytes(6)), null);
        $this->app->setRedirectUris(new RedirectUri(self::REDIRECT_URI));
        $this->app->setGrants(new Grant('authorization_code'), new Grant('refresh_token'));
        $this->app->setScopes(new Scope('read_only'));
        $this->app->setActive(true);
        static::getContainer()->get(ClientManagerInterface::class)->save($this->app);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function findUser(string $name): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['name' => $name]);
    }

    private function authorizeUrl(string $verifier): string
    {
        return '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->app->getIdentifier(),
            'redirect_uri' => self::REDIRECT_URI,
            'scope' => 'read_only',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * @return array{access_token: string, refresh_token: string}
     */
    private function connect(string $username): array
    {
        $verifier = str_repeat('a', 64);
        $this->client->loginUser($this->findUser($username));
        $crawler = $this->client->request('GET', $this->authorizeUrl($verifier));
        $crawler = $this->client->submit($crawler->filter('button[value="approve"]')->form());
        parse_str((string) parse_url((string) $crawler->filter('a.btn-primary')->attr('href'), PHP_URL_QUERY), $query);

        return $this->requestToken([
            'grant_type' => 'authorization_code', 'code' => $query['code'], 'code_verifier' => $verifier,
            'redirect_uri' => self::REDIRECT_URI,
        ]) ?? throw new \RuntimeException('No token was issued');
    }

    /**
     * @return array<string, mixed>|null null, if the request was rejected
     */
    private function requestToken(array $body): ?array
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest('POST', 'https://part-db.test/oauth/token')
            ->withParsedBody($body + ['client_id' => $this->app->getIdentifier()]);

        try {
            $response = static::getContainer()->get(AuthorizationServer::class)
                ->respondToAccessTokenRequest($request, $factory->createResponse());
        } catch (OAuthServerException) {
            return null;
        }

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function apiStatus(string $accessToken): int
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/parts', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$accessToken, 'HTTP_ACCEPT' => 'application/json',
        ]);

        return $this->client->getResponse()->getStatusCode();
    }
}
