<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\EventListener\LogSystem;

use App\Entity\LogSystem\ConfigChangedLogEntry;
use App\Entity\UserSystem\User;
use App\Form\Type\APIKeyType;
use App\Settings\AISettings\OllamaSettings;
use App\Settings\InfoProviderSystem\DigikeySettings;
use App\Settings\SystemSettings\CustomizationSettings;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Jbtronics\SettingsBundle\Manager\SettingsRegistryInterface;
use Jbtronics\SettingsBundle\Metadata\MetadataManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('DB')]
final class SettingsChangeLoggerListenerTest extends WebTestCase
{
    /**
     * @return ConfigChangedLogEntry[]
     */
    private function entries(): array
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(ConfigChangedLogEntry::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * @template T of object
     * @param  class-string<T>  $class
     * @param  callable(T): void  $change
     */
    private function change(string $class, callable $change): void
    {
        $manager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $manager->get($class);
        $change($settings);
        $manager->save($settings);
    }

    public function testOnlyChangedValuesAreLogged(): void
    {
        $this->change(CustomizationSettings::class, static function (CustomizationSettings $settings): void {
            $settings->banner = 'First';
        });
        $this->change(CustomizationSettings::class, static function (CustomizationSettings $settings): void {
            $settings->banner = 'Second';
            $settings->showVersionOnHomepage = false;
        });
        //Nothing is changed
        $this->change(CustomizationSettings::class, static function (): void {});

        $entries = $this->entries();
        self::assertCount(2, $entries);
        self::assertSame('customization', $entries[0]->getSettingsName());
        self::assertSame([['banner' => null], ['banner' => 'First']], [$entries[0]->getOldData(), $entries[0]->getNewData()]);
        self::assertEquals(['banner' => 'First', 'showVersionOnHomepage' => true], $entries[1]->getOldData());
        self::assertEquals(['banner' => 'Second', 'showVersionOnHomepage' => false], $entries[1]->getNewData());
    }

    public function testSecretsAreNotLogged(): void
    {
        $this->change(DigikeySettings::class, static function (DigikeySettings $settings): void {
            $settings->secret = 'TopSecret1';
            $settings->currency = 'USD';
        });
        $this->change(DigikeySettings::class, static function (DigikeySettings $settings): void {
            $settings->secret = 'TopSecret2';
        });
        $this->change(OllamaSettings::class, static function (OllamaSettings $settings): void {
            $settings->endpoint = 'https://user:TopSecret3@example.com/api';
        });

        $entries = $this->entries();
        self::assertCount(3, $entries);
        self::assertSame('USD', $entries[0]->getNewData()['currency']);
        self::assertSame(['secret' => '******'], $entries[1]->getOldData());
        self::assertSame(['secret' => '******'], $entries[1]->getNewData());
        self::assertSame('https://******@example.com/api', $entries[2]->getNewData()['endpoint']);
        $rows = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn('SELECT extra FROM log');
        self::assertStringNotContainsString('TopSecret', implode(' ', $rows));
    }

    /**
     * Ensures that no API key of any (also of a future) settings class is written to the log.
     */
    public function testAllSecretSettingsAreHidden(): void
    {
        $count = 0;
        $metadata_manager = self::getContainer()->get(MetadataManagerInterface::class);
        foreach (self::getContainer()->get(SettingsRegistryInterface::class)->getSettingsClasses() as $class) {
            $secrets = array_filter($metadata_manager->getSettingsMetadata($class)->getParameters(),
                static fn($parameter): bool => $parameter->getFormType() === APIKeyType::class);
            if ($secrets === []) {
                continue;
            }
            $count += count($secrets);
            $this->change($class, static function (object $settings) use ($secrets): void {
                foreach ($secrets as $secret) {
                    (new \ReflectionProperty($settings, $secret->getPropertyName()))->setValue($settings, 'TopSecret');
                }
            });
        }

        self::assertGreaterThan(15, $count);
        self::assertNotSame([], $this->entries());
        $rows = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn('SELECT extra FROM log');
        self::assertStringNotContainsString('TopSecret', implode(' ', $rows));
    }

    public function testChangeInWebInterfaceIsLoggedAndShown(): void
    {
        $client = self::createClient();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $client->loginUser($em->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $crawler = $client->request('GET', '/en/settings');
        $form = $crawler->filter('form[name="form"]')->form();
        $form['form[system][customization][banner]'] = 'New <b>banner</b>';
        $client->submit($form);
        self::assertResponseIsSuccessful();

        $entries = array_values(array_filter($this->entries(), static fn(ConfigChangedLogEntry $entry): bool => isset($entry->getNewData()['banner'])));
        self::assertCount(1, $entries);

        $client->request('GET', '/en/log/'.$entries[0]->getID().'/details');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.table-bordered', 'New <b>banner</b>');
    }
}
