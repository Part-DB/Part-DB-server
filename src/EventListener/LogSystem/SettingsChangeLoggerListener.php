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

namespace App\EventListener\LogSystem;

use App\Entity\LogSystem\ConfigChangedLogEntry;
use App\Entity\SettingsEntry;
use App\Form\Type\APIKeyType;
use App\Services\LogSystem\EventLogger;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Jbtronics\SettingsBundle\Manager\SettingsHydrator;
use Jbtronics\SettingsBundle\Manager\SettingsHydratorInterface;
use Jbtronics\SettingsBundle\Manager\SettingsRegistryInterface;
use Jbtronics\SettingsBundle\Manager\SettingsResetterInterface;
use Jbtronics\SettingsBundle\Metadata\MetadataManagerInterface;
use Jbtronics\SettingsBundle\Metadata\SettingsMetadata;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;

/**
 * Logs all changes of the settings, no matter where they were changed. Secrets like API keys are not written to the log.
 * @see \App\Tests\EventListener\LogSystem\SettingsChangeLoggerListenerTest
 */
#[AsDoctrineListener(event: Events::onFlush)]
final readonly class SettingsChangeLoggerListener
{
    /** Replaces the value of a secret */
    public const SECRET_PLACEHOLDER = '******';

    public function __construct(
        private EventLogger $logger,
        private SettingsRegistryInterface $settingsRegistry,
        private MetadataManagerInterface $metadataManager,
        private SettingsResetterInterface $settingsResetter,
        private SettingsHydratorInterface $settingsHydrator,
    ) {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $uow = $event->getObjectManager()->getUnitOfWork();
        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()] as $entity) {
            if ($entity instanceof SettingsEntry) {
                $change = $uow->getEntityChangeSet($entity)['data'] ?? null;
                if (is_array($change)) {
                    $this->logChange($entity->getKey(), $change[0] ?? [], $change[1] ?? []);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function logChange(string $key, array $old, array $new): void
    {
        $metadata = $this->findMetadata($key);
        //Settings that were never saved before (e.g. because they were added by an update) had their default value
        if ($metadata !== null && $this->settingsHydrator instanceof SettingsHydrator) {
            $old += $this->settingsHydrator->toNormalizedRepresentation($this->settingsResetter->newInstance($metadata), $metadata);
        }

        $old_data = $new_data = [];
        foreach ($new as $name => $value) {
            $old_value = $old[$name] ?? null;
            //Internal information of the settings bundle (e.g. the version) starts with a dollar sign
            if ($value === $old_value || str_starts_with($name, '$')) {
                continue;
            }

            $secret = $this->isSecret($metadata, $name);
            $old_data[$name] = $this->clean($old_value, $secret);
            $new_data[$name] = $this->clean($value, $secret);
        }

        if ($new_data !== []) {
            $this->logger->logFromOnFlush(new ConfigChangedLogEntry($metadata?->getName() ?? $key, $old_data, $new_data));
        }
    }

    private function findMetadata(string $key): ?SettingsMetadata
    {
        foreach ($this->settingsRegistry->getSettingsClasses() as $class) {
            $metadata = $this->metadataManager->getSettingsMetadata($class);
            if ($metadata->getStorageKey() === $key) {
                return $metadata;
            }
        }

        return null;
    }

    private function isSecret(?SettingsMetadata $metadata, string $name): bool
    {
        //Better hide too much than too little, if we do not know anything about a setting
        if ($metadata === null || !$metadata->hasParameter($name)) {
            return true;
        }

        return in_array($metadata->getParameter($name)->getFormType(), [APIKeyType::class, PasswordType::class], true)
            || preg_match('/secret|password|token|api_?key|credential/i', $name) === 1;
    }

    private function clean(mixed $value, bool $secret): mixed
    {
        if ($secret) {
            //Still show whether there is a value at all
            return $value === null || $value === '' ? null : self::SECRET_PLACEHOLDER;
        }
        if (is_array($value)) {
            return array_map(fn(mixed $item): mixed => $this->clean($item, false), $value);
        }
        if (is_string($value)) {
            //URLs can contain a username and password
            $value = preg_replace('#(?<=://)[^/?\#\s]*@#', self::SECRET_PLACEHOLDER.'@', $value) ?? self::SECRET_PLACEHOLDER;

            return mb_strimwidth($value, 0, EventLoggerListener::MAX_STRING_LENGTH, '...');
        }

        return $value;
    }
}
