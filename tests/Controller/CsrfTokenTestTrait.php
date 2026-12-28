<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;

trait CsrfTokenTestTrait
{
    /**
     * Puts a CSRF token with the given ID into the session of the client, and returns its value. This allows to reach the
     * code behind the #[IsCsrfTokenValid] attribute, without having to load a page containing the token first.
     */
    protected function createCsrfToken(KernelBrowser $client, string $tokenId): string
    {
        $session = $client->getContainer()->get('session.factory')->createSession();
        $cookie = $client->getCookieJar()->get($session->getName());
        if ($cookie !== null) {
            $session->setId($cookie->getValue());
        }
        $session->set('_csrf/'.$tokenId, 'test-token');
        $session->save();
        $client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));

        return 'test-token';
    }
}
