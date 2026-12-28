<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\UserSystem\User;
use App\Services\InfoProviderSystem\Providers\Element14Provider;
use App\Settings\InfoProviderSystem\Element14Settings;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[Group('slow')]
#[Group('DB')]
final class InfoProviderErrorTest extends WebTestCase
{
    public function testApiKeyIsNotShownInErrorMessages(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        $client->loginUser($container->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $settings = $container->get(SettingsManagerInterface::class)->createTemporaryCopy(Element14Settings::class);
        $settings->apiKey = 'SECRET-API-KEY';
        $container->set(Element14Provider::class,
            new Element14Provider(new MockHttpClient(new MockResponse('{}', ['http_code' => 403])), $settings));

        $crawler = $client->request('GET', '/en/tools/info_providers/direct');
        $node = $crawler->filter('[name$="[provider_id]"]')->closest('form');
        $form = $node->form();
        $form[$node->attr('name').'[provider]'] = 'element14';
        $form[$node->attr('name').'[provider_id]'] = 'BC547';
        $client->submit($form);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('HTTP 403 returned for', $content);
        self::assertStringNotContainsString('SECRET-API-KEY', $content);
    }

    public function testSearchShowsResultsOfTheOtherProvidersIfOneFails(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        $client->loginUser($container->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $settings = $container->get(SettingsManagerInterface::class)->createTemporaryCopy(Element14Settings::class);
        $settings->apiKey = 'SECRET-API-KEY';
        $container->set(Element14Provider::class,
            new Element14Provider(new MockHttpClient(new MockResponse('{}', ['http_code' => 503])), $settings));

        $crawler = $client->request('GET', '/en/tools/info_providers/search');
        $node = $crawler->filter('[name$="[keyword]"]')->closest('form');
        $name = $node->attr('name');
        $values = $node->form()->getPhpValues();
        $values[$name]['keyword'] = 'BC547 '.uniqid();
        $values[$name]['providers'] = ['element14', 'test'];
        $client->request('POST', $node->form()->getUri(), $values);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('The search with the provider &quot;', $content);
        self::assertStringContainsString('Element 1', $content);
    }
}
