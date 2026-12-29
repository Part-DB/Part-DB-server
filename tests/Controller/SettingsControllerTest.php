<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\OAuthToken;
use App\Entity\UserSystem\User;
use App\Settings\InfoProviderSystem\DigikeySettings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('slow')]
#[Group('DB')]
final class SettingsControllerTest extends WebTestCase
{
    public function testSystemSettingsLinksProviderSettingsInsteadOfEmbeddingThem(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('GET', '/en/settings');
        $this->assertResponseIsSuccessful();

        //General info provider settings are still rendered inline
        $this->assertSelectorExists('[name^="form[infoProviders][general]"]');
        //Provider specific settings are not embedded anymore...
        $this->assertSelectorNotExists('[name^="form[infoProviders][digikey]"]');
        $this->assertSelectorNotExists('[name^="form[infoProviders][lcsc]"]');
        //...but linked to their own settings pages
        $this->assertSelectorExists('a[href$="/tools/info_providers/provider/digikey/settings"]');
        $this->assertSelectorExists('a[href$="/tools/info_providers/provider/lcsc/settings"]');
        //Providers needed for the "create from URL/file" features are marked with a badge
        $this->assertSelectorTextContains('a[href$="/provider/generic_web/settings"] .badge.text-bg-info', 'Create part from URL');
        $this->assertSelectorTextContains('a[href$="/provider/ai_document/settings"] .badge.text-bg-info', 'Create part from file');
        $this->assertSelectorNotExists('a[href$="/provider/lcsc/settings"] .badge.text-bg-info');
        //The info providers tab must be selectable via the fragment used by the back link of the provider settings pages
        $this->assertSelectorExists('[data-bs-target="#settings-form[infoProviders]-pane"]');
    }

    public function testProviderSettingsPageLinksBackToSystemSettings(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('GET', '/en/tools/info_providers/provider/lcsc/settings');
        $this->assertResponseIsSuccessful();

        $this->assertSelectorExists('a[href="/en/settings#settings-form[infoProviders]-pane"]');
    }

    public function testDigikeySettingsOnlyOfferSupportedLanguages(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $crawler = $client->request('GET', '/en/tools/info_providers/provider/digikey/settings');
        $this->assertResponseIsSuccessful();

        $options = $crawler->filter('select[name$="[language]"] option')->each(fn($node) => $node->attr('value'));
        $this->assertSame(DigikeySettings::SUPPORTED_LANGUAGES, $options);
        $this->assertSelectorTextContains('select[name$="[language]"] option[value="zhs"]', 'Chinese (Simplified)');
    }

    #[TestWith(['pololu', 'requestDelay'])]
    #[TestWith(['octopart', 'searchLimit'])]
    #[TestWith(['trustedparts', 'searchLimit'])]
    #[TestWith(['adafruit', 'requestDelay'])]
    #[TestWith(['bambulab', 'requestDelay'])]
    #[TestWith(['sparkfun', 'requestDelay'])]
    public function testIntegerProviderSettingsRejectDecimals(string $provider, string $field): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $crawler = $client->request('GET', '/en/tools/info_providers/provider/'.$provider.'/settings');
        $this->assertResponseIsSuccessful();

        //The value must not be cut off to 2 silently
        $form = $crawler->filter('form[name="form"]')->form();
        $form['form['.$field.']'] = '2.5';
        $client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.invalid-feedback', 'This value is not a valid integer.');
    }

    public function testProviderSettingsPageShowsOAuthConnectButtonWithoutToken(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $em = $client->getContainer()->get('doctrine')->getManager();
        $this->assertNull($em->getRepository(OAuthToken::class)->findOneBy(['name' => 'ip_digikey_oauth']),
            'Test expects no stored Digikey token');

        $client->request('GET', '/en/tools/info_providers/provider/digikey/settings');
        $this->assertResponseIsSuccessful();

        $this->assertSelectorExists('a[href="/en/oauth/client/ip_digikey_oauth/connect"]');
        $this->assertSelectorTextContains('fieldset .badge.text-bg-warning', 'Not connected');
    }

    public function testProviderSettingsPageShowsStoredOAuthTokenInfo(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $em = $client->getContainer()->get('doctrine')->getManager();
        $token = new OAuthToken('ip_digikey_oauth', 'secret-refresh-token', 'secret-access-token',
            new \DateTimeImmutable('-1 hour'));
        $em->persist($token);
        $em->flush();

        try {
            $client->request('GET', '/en/tools/info_providers/provider/digikey/settings');
            $this->assertResponseIsSuccessful();

            $this->assertSelectorTextContains('fieldset .badge.text-bg-success', 'Connected');
            $this->assertSelectorTextContains('fieldset', 'Authorization code');
            $this->assertSelectorTextContains('fieldset', 'Expired');
            $this->assertSelectorTextContains('a[href="/en/oauth/client/ip_digikey_oauth/connect"]', 'Reconnect');
            //The token values must never be shown
            $this->assertStringNotContainsString('secret-', (string) $client->getResponse()->getContent());
        } finally {
            $em = $client->getContainer()->get('doctrine')->getManager();
            $em->remove($em->getRepository(OAuthToken::class)->findOneBy(['name' => 'ip_digikey_oauth']));
            $em->flush();
        }
    }

    public function testProviderSettingsPageWithoutOAuthHasNoOAuthSection(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('GET', '/en/tools/info_providers/provider/lcsc/settings');
        $this->assertResponseIsSuccessful();

        $this->assertSelectorNotExists('a[href*="/oauth/client/"]');
    }

    public function testProviderSettingsPageShowsCapabilitiesExpensiveAndSlowState(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        //LCSC is not expensive, but has capabilities
        $client->request('GET', '/en/tools/info_providers/provider/lcsc/settings');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.badge.text-bg-secondary .fa-image');
        $this->assertSelectorNotExists('.badge.bg-warning .fa-euro-sign');
        $this->assertSelectorNotExists('.badge.bg-warning .fa-hourglass-half');

        //Octopart is marked as expensive
        $client->request('GET', '/en/tools/info_providers/provider/octopart/settings');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.badge.bg-warning .fa-euro-sign');

        //Adafruit throttles its requests, so it is marked as slow
        $client->request('GET', '/en/tools/info_providers/provider/adafruit/settings');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.badge.bg-warning .fa-hourglass-half');
    }

    private function loginAsAdmin($client): void
    {
        $user = $client->getContainer()->get('doctrine')->getManager()
            ->getRepository(User::class)->findOneBy(['name' => 'admin']);
        if (!$user) {
            $this->markTestSkipped('User "admin" not found in fixtures');
        }
        $client->loginUser($user);
    }

    public function testEmptyRequiredSettingsShowAFormError(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        $crawler = $client->request('GET', '/en/settings');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('button[type=submit][name$="[submit]"]')->form();

        //A single space is accepted by the required attribute in the browser
        $client->submit($form, [
            'form[miscSettings][ipnSuggestSettings][numberSeparator]' => ' ',
            'form[system][attachments][maxFileSize]' => '',
            'form[behavior][table][fullDefaultPageSize]' => '',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(3, $client->getCrawler()->filter('.invalid-feedback'));
        self::assertStringContainsString('This value should not be blank.', $client->getCrawler()->filter('.invalid-feedback')->first()->text());
    }

    public function testOptionalSettingsCanBeEmpty(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        $crawler = $client->request('GET', '/en/settings');
        $client->submit($crawler->filter('button[type=submit][name$="[submit]"]')->form(), [
            'form[miscSettings][ipnSuggestSettings][globalPrefix]' => '',
        ]);

        self::assertResponseIsSuccessful();
    }

    public function testNewSynonymRowDoesNotReuseExistingIndex(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        $crawler = $client->request('GET', '/en/settings');

        //The row with the index 1 was removed by the user, and the duplicate is not valid
        $row = ['dataSource' => 'category', 'locale' => 'en', 'translation_singular' => 'Group', 'translation_plural' => 'Groups'];
        $values = $crawler->filter('button[type=submit][name$="[submit]"]')->form()->getPhpValues();
        $values['form']['synonyms']['typeSynonyms'] = [0 => $row, 2 => $row];
        $client->request('POST', '/en/settings', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-pages--synonyms-collection-index-value="3"]');
    }
}
