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

use App\Entity\LabelSystem\LabelOptions;
use App\Entity\LabelSystem\LabelProcessMode;
use App\Entity\LabelSystem\LabelProfile;
use App\Entity\LabelSystem\LabelSupportedElement;
use App\Entity\UserSystem\User;
use App\Settings\LabelSystem\PrintAgentSettings;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group("slow")]
#[Group("DB")]
final class LabelControllerTest extends WebTestCase
{
    private const PRINT_BUTTON = '[data-controller="pages--print-agent-print"]';

    protected function setUp(): void
    {
        parent::setUp();
        static::bootKernel();
        /** @var SettingsManagerInterface $settingsManager */
        $settingsManager = static::getContainer()->get(SettingsManagerInterface::class);
        /** @var PrintAgentSettings $settings */
        $settings = $settingsManager->get(PrintAgentSettings::class);
        $settings->localPrintAgentEnabled = true;
        $settingsManager->save($settings);
        static::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        static::bootKernel();
        /** @var SettingsManagerInterface $settingsManager */
        $settingsManager = static::getContainer()->get(SettingsManagerInterface::class);
        /** @var PrintAgentSettings $settings */
        $settings = $settingsManager->get(PrintAgentSettings::class);
        $settings->localPrintAgentEnabled = false;
        $settingsManager->save($settings);
        static::ensureKernelShutdown();
        parent::tearDown();
    }

    private function loginAsAdmin($client): void
    {
        $user = $client->getContainer()->get('doctrine')->getManager()
            ->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $client->loginUser($user);
    }

    public function testDialogWithProfileHasPrintButton(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        $client->request('GET', '/en/label/1/dialog?target_id=1&target_type=part&generate=1');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists(self::PRINT_BUTTON
            .'[data-pages--print-agent-print-profile-value="1"]'
            .'[data-pages--print-agent-print-ids-value="1"]'
            .'[data-pages--print-agent-print-type-value="part"]');
    }

    public function testDialogWithoutProfileHasNoPrintButton(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        $client->request('GET', '/en/label/dialog?target_id=1&target_type=part');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists(self::PRINT_BUTTON);
    }

    public function testPartPageLabelMenuHasPrintItems(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        $client->request('GET', '/en/part/1');

        $this->assertResponseIsSuccessful();
        //Fixture "Profile 1" (id 1) is a part profile shown in the dropdown; its print item stays hidden until an agent is connected
        $item = '.dropdown-menu button.dropdown-item'.self::PRINT_BUTTON
            .'[data-pages--print-agent-print-profile-value="1"]'
            .'[data-pages--print-agent-print-ids-value="1"]'
            .'[data-pages--print-agent-print-type-value="part"]';
        $this->assertSelectorExists($item);
        $this->assertSelectorTextContains($item, 'Print');
    }

    public function testSaveAsNewProfileDoesNotChangeOriginalProfile(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $crawler = $client->request('GET', '/en/label/1/dialog');
        $this->assertResponseIsSuccessful();
        $em = static::getContainer()->get('doctrine')->getManager();
        $original = clone $em->find(LabelProfile::class, 1)->getOptions();

        $form = $crawler->filter('button[name$="[save_profile]"]')->form();
        $name = $form->getName();
        $form[$name.'[options][lines]'] = 'Changed lines';
        $form[$name.'[options][width]'] = '77';
        $form[$name.'[save_profile_name]'] = 'Copy of the profile';
        $client->submit($form);
        $this->assertResponseRedirects();

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $copy = $em->getRepository(LabelProfile::class)->findOneBy(['name' => 'Copy of the profile']);
        $this->assertNotNull($copy);
        $this->assertSame('Changed lines', $copy->getOptions()->getLines());
        $this->assertEquals(77, $copy->getOptions()->getWidth());

        $this->assertEquals($original, $em->find(LabelProfile::class, 1)->getOptions());
    }

    public function testUpdateProfile(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $crawler = $client->request('GET', '/en/label/1/dialog');
        $form = $crawler->filter('button[name$="[update_profile]"]')->form();
        $form[$form->getName().'[options][width]'] = '77';
        $client->submit($form);
        $this->assertResponseRedirects();

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $this->assertEquals(77, $em->find(LabelProfile::class, 1)->getOptions()->getWidth());
    }

    #[TestWith(['width', ''])]
    #[TestWith(['height', ''])]
    #[TestWith(['width', '-5'])]
    #[TestWith(['height', '0'])]
    public function testInvalidSizeShowsError(string $field, string $value): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        foreach (['/en/label/dialog?target_id=1&target_type=part' => 'label_dialog', '/en/label_profile/1/edit' => 'label_profile_admin_form'] as $url => $name) {
            $crawler = $client->request('GET', $url);
            $values = $crawler->filter('form[name="'.$name.'"]')->form()->getPhpValues();
            $values[$name]['options'][$field] = $value;
            $values[$name][$name === 'label_dialog' ? 'update' : 'save'] = '';
            $crawler = $client->request('POST', $url, $values);

            $this->assertLessThan(500, $client->getResponse()->getStatusCode(), $url);
            $this->assertStringContainsString('This value should be positive', $crawler->filter('form[name="'.$name.'"]')->text(), $url);
        }
    }

    private function createStorageLocationProfile(string $lines): int
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $profile = (new LabelProfile())->setName('Twig profile');
        $profile->setOptions((new LabelOptions())->setSupportedElement(LabelSupportedElement::STORELOCATION)
            ->setProcessMode(LabelProcessMode::TWIG)->setLines($lines));
        $em->persist($profile);
        $em->flush();

        return $profile->getID();
    }

    public function testProfilePageShowsTwigError(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        $id = $this->createStorageLocationProfile('{% include "test" %}');

        $client->request('GET', '/en/label_profile/'.$id.'/edit');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#pdf_preview');
        $this->assertSelectorTextContains('form[name="label_profile_admin_form"]', 'Tag "include" is not allowed');
    }

    public function testProfilePagePreviewWithAssociatedParts(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);
        $id = $this->createStorageLocationProfile('{% for part in associated_parts(element) %}{{ part.name }}{% endfor %}{{ entity_url(element, "list_parts") }}');

        $client->request('GET', '/en/label_profile/'.$id.'/edit');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#pdf_preview');
    }

    public function testNoticeAboutMissingTargets(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $client->request('GET', '/en/label/1/dialog?target_id=1,7777,8888&target_type=part&generate=1');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#pdf_preview');
        $this->assertStringContainsString('so no labels were created for them: 7777, 8888', (string) $client->getResponse()->getContent());

        $client->request('GET', '/en/label/1/dialog?target_id=1&target_type=part&generate=1');
        $this->assertStringNotContainsString('so no labels were created for them', (string) $client->getResponse()->getContent());
    }

    public function testProfilesAreOnlyListedIfReadable(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();
        $link = 'a.dropdown-item[href*="/label/1/dialog"]';

        foreach ([true, false] as $readable) {
            $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
            $user->getPermissions()->setPermissionValue('labels', 'create_labels', true)
                ->setPermissionValue('labels', 'edit_options', true)
                ->setPermissionValue('labels', 'read_profiles', $readable);
            $em->flush();
            $client->loginUser($user);

            $crawler = $client->request('GET', '/en/label/dialog');
            $this->assertResponseIsSuccessful();
            $this->assertCount($readable ? 1 : 0, $crawler->filter($link));
            $em = static::getContainer()->get('doctrine')->getManager();
        }
    }

    public function testProfileNameIsEscapedInDropdown(): void
    {
        $client = static::createClient();
        $this->loginAsAdmin($client);

        $name = '"><b id="injected">Label</b>';
        $em = $client->getContainer()->get('doctrine')->getManager();
        $profile = new LabelProfile();
        $profile->setName($name);
        $profile->setShowInDropdown(true);
        $profile->getOptions()->setSupportedElement(LabelSupportedElement::PART);
        $profile->getOptions()->setLines('Test');
        $em->persist($profile);
        $em->flush();

        $crawler = $client->request('GET', '/en/part/1/info');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#injected'));

        $titles = $crawler->filter(self::PRINT_BUTTON)->each(static fn ($node) => (string) $node->attr('title'));
        self::assertNotEmpty(array_filter($titles, static fn (string $title) => str_contains($title, $name)));
    }
}
