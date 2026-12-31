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

namespace App\Tests\Scheduler;

use App\Entity\PriceInformations\Currency;
use App\Scheduler\UpdateExchangeRatesTask;
use App\Services\Tools\ExchangeRateUpdater;
use App\Services\System\ScheduledTaskTracker;
use App\Settings\SystemSettings\ScheduledTaskInterval;
use App\Settings\SystemSettings\ScheduledTasksSettings;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('DB')]
final class UpdateExchangeRatesTaskTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ScheduledTasksSettings $settings;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->settings = self::getContainer()->get(ScheduledTasksSettings::class);

        $updater = $this->createStub(ExchangeRateUpdater::class);
        $updater->method('update')->willReturnCallback(static function (Currency $currency): Currency {
            if ($currency->getIsoCode() === 'CHF') {
                throw new \RuntimeException('Not supported');
            }
            return $currency->setExchangeRate(BigDecimal::of('0.5'));
        });
        self::getContainer()->set(ExchangeRateUpdater::class, $updater);

        foreach ($this->entityManager->getRepository(Currency::class)->findAll() as $currency) {
            $this->entityManager->remove($currency);
        }
        $this->entityManager->flush();
        //The failing currency comes first
        foreach (['CHF', 'USD'] as $isoCode) {
            $currency = new Currency();
            $currency->setName($isoCode);
            $currency->setIsoCode($isoCode);
            $this->entityManager->persist($currency);
            $this->entityManager->flush();
        }
    }

    public function testDoesNothingIfDisabled(): void
    {
        $this->settings->exchangeRates = ScheduledTaskInterval::DISABLED;
        self::getContainer()->get(UpdateExchangeRatesTask::class)();

        self::assertNull($this->getRate('USD'));
    }

    public function testUpdatesAllSupportedCurrencies(): void
    {
        $this->settings->exchangeRates = ScheduledTaskInterval::DAILY;
        self::getContainer()->get(UpdateExchangeRatesTask::class)();

        self::assertSame(0.5, $this->getRate('USD'));
        self::assertNull($this->getRate('CHF'));
        //One unsupported currency is not a failure
        self::assertTrue(self::getContainer()->get(ScheduledTaskTracker::class)->getState(UpdateExchangeRatesTask::NAME)?->isSuccessful());
    }

    public function testFailsIfNoCurrencyCouldBeUpdated(): void
    {
        $this->entityManager->remove($this->entityManager->getRepository(Currency::class)->findOneBy(['iso_code' => 'USD']));
        $this->entityManager->flush();

        $this->settings->exchangeRates = ScheduledTaskInterval::DAILY;
        self::getContainer()->get(UpdateExchangeRatesTask::class)();

        $state = self::getContainer()->get(ScheduledTaskTracker::class)->getState(UpdateExchangeRatesTask::NAME);
        self::assertStringContainsString('Not supported', (string) $state?->getError());
    }

    private function getRate(string $isoCode): ?float
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(Currency::class)->findOneBy(['iso_code' => $isoCode])?->getExchangeRate()?->toFloat();
    }
}
