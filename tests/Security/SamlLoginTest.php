<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use OneLogin\Saml2\Utils;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Logs in with signed SAML responses of a test identity provider.
 */
#[Group('slow')]
#[Group('DB')]
final class SamlLoginTest extends WebTestCase
{
    private const IDP = 'https://idp.test';
    private const SP = 'http://localhost/sp';
    private const ACS = 'http://localhost/saml/acs';

    private array $envBackup;
    private array $serverBackup;
    private array $postBackup;

    private string $key;
    private string $certificate;
    private KernelBrowser $client;

    protected function setUp(): void
    {
        [$this->envBackup, $this->serverBackup, $this->postBackup] = [$_ENV, $_SERVER, $_POST];

        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'idp.test'], $key);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $certificate);
        openssl_pkey_export($key, $privateKey);
        [$this->certificate, $this->key] = [$certificate, $privateKey];
        $strip = static fn (string $pem): string => preg_replace('/-----[^-]+-----|\s/', '', $pem);

        foreach ([
            'SAML_ENABLED' => '1',
            'SAML_ROLE_MAPPING' => '{}',
            'DEFAULT_URI' => 'http://localhost/',
            'SAML_IDP_ENTITY_ID' => self::IDP,
            'SAML_SP_ENTITY_ID' => self::SP,
            'SAML_IDP_X509_CERT' => $strip($this->certificate),
            'SAML_SP_X509_CERT' => $strip($this->certificate),
            'SAML_SP_PRIVATE_KEY' => $strip($this->key),
        ] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        [$_ENV, $_SERVER, $_POST] = [$this->envBackup, $this->serverBackup, $this->postBackup];
        parent::tearDown();
    }

    private function loginViaSaml(string $username, string $email): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $later = gmdate('Y-m-d\TH:i:s\Z', time() + 300);

        $response = sprintf(<<<'XML'
            <samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_r1" Version="2.0" IssueInstant="%1$s" Destination="%3$s"><saml:Issuer>%4$s</saml:Issuer><samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status><saml:Assertion ID="_a1" Version="2.0" IssueInstant="%1$s"><saml:Issuer>%4$s</saml:Issuer><saml:Subject><saml:NameID>%6$s</saml:NameID><saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer"><saml:SubjectConfirmationData NotOnOrAfter="%2$s" Recipient="%3$s"/></saml:SubjectConfirmation></saml:Subject><saml:Conditions NotBefore="%1$s" NotOnOrAfter="%2$s"><saml:AudienceRestriction><saml:Audience>%5$s</saml:Audience></saml:AudienceRestriction></saml:Conditions><saml:AuthnStatement AuthnInstant="%1$s" SessionIndex="_s1"><saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:Password</saml:AuthnContextClassRef></saml:AuthnContext></saml:AuthnStatement><saml:AttributeStatement><saml:Attribute Name="email"><saml:AttributeValue>%7$s</saml:AttributeValue></saml:Attribute></saml:AttributeStatement></saml:Assertion></samlp:Response>
            XML, $now, $later, self::ACS, self::IDP, self::SP, $username, $email);

        $signed = base64_encode(Utils::addSign($response, $this->key, $this->certificate,
            'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256', 'http://www.w3.org/2001/04/xmlenc#sha256'));

        //The SAML library reads the superglobals directly
        $_POST = ['SAMLResponse' => $signed];
        $_SERVER = array_merge($_SERVER, [
            'HTTP_HOST' => 'localhost', 'SERVER_PORT' => '80', 'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/saml/acs', 'SCRIPT_NAME' => '/saml/acs',
        ]);
        $this->client->request('POST', '/saml/acs', $_POST);
    }

    private function findUser(string $name): ?User
    {
        $em = $this->client->getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['name' => $name]);
    }

    public function testRejectedLoginDoesNotChangeLocalUser(): void
    {
        $before = $this->findUser('admin');
        [$email, $group] = [$before->getEmail(), $before->getGroup()?->getID()];

        $this->loginViaSaml('admin', 'attacker@example.org');

        self::assertResponseRedirects('http://localhost/en/login');
        $after = $this->findUser('admin');
        self::assertSame($email, $after->getEmail());
        self::assertSame($group, $after->getGroup()?->getID());
        self::assertFalse($after->isSamlUser());
    }

    public function testSamlUserIsCreatedAndUpdated(): void
    {
        $this->loginViaSaml('saml_login_test', 'first@example.org');
        self::assertResponseRedirects('http://localhost/');
        self::assertSame('first@example.org', $this->findUser('saml_login_test')?->getEmail());

        $this->client->restart();
        $this->loginViaSaml('saml_login_test', 'second@example.org');
        self::assertResponseRedirects('http://localhost/');
        self::assertSame('second@example.org', $this->findUser('saml_login_test')?->getEmail());
    }
}
