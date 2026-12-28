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

use App\Entity\LabelSystem\LabelProfile;
use App\Entity\UserSystem\User;
use App\Settings\LabelSystem\PrintAgentSettings;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\Group;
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
}
