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

namespace App\Scheduler;

use App\Entity\PriceInformations\Currency;
use App\Services\Tools\BulkExchangeRateUpdater;
use App\Settings\MiscSettings\ExchangeRateSettings;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Updates the exchange rates of all currencies once a day, if this is enabled in the settings.
 */
#[AsPeriodicTask(frequency: '1 day')]
final readonly class UpdateExchangeRatesTask
{
    public function __construct(
        private ExchangeRateSettings $settings,
        private EntityManagerInterface $entityManager,
        private BulkExchangeRateUpdater $bulkExchangeRateUpdater,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        //This is checked here and not when building the schedule, so the schedule does not depend on the settings
        if (!$this->settings->autoUpdate) {
            return;
        }

        $currencies = $this->entityManager->getRepository(Currency::class)->findAll();
        $errors = $this->bulkExchangeRateUpdater->update($currencies);

        foreach ($errors as $isoCode => $error) {
            $this->logger->warning('Could not update the exchange rate of {currency}: {message}', [
                'currency' => $isoCode,
                'message' => $error->getMessage(),
                'exception' => $error,
            ]);
        }

        $this->logger->info('{updated} of {total} exchange rates were updated.', [
            'updated' => count($currencies) - count($errors),
            'total' => count($currencies),
        ]);
    }
}
