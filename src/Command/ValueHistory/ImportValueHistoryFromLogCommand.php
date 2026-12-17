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

namespace App\Command\ValueHistory;

use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\PriceInformations\Orderdetail;
use App\Services\ValueHistory\ValueHistoryCollector;
use App\Services\ValueHistory\ValueHistoryMetric;
use App\Services\ValueHistory\ValueHistoryRecorder;
use App\Services\ValueHistory\ValueHistorySample;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fills the value history with the values which were recorded in the event log before the history existed (or before
 * a metric or parameter was recorded): every change of an element is logged together with the old and the new values,
 * so the value of each day can be reconstructed, going back from the current value.
 *
 * Supported are the stock of the suppliers, the own stock (only the lots which still exist are known) and the
 * parameters. The lead times and prices can not be reconstructed, they were not logged. Days which already have an
 * entry in the history are not changed, so the command can be run several times.
 * @see \App\Tests\Command\ValueHistory\ImportValueHistoryFromLogCommandTest
 */
#[AsCommand('partdb:value-history:import-from-log', 'Fills the value history of the parts with the values recorded in the event log.')]
class ImportValueHistoryFromLogCommand extends Command
{
    /** The metrics which can be reconstructed from the event log */
    public const IMPORTABLE_METRICS = [ValueHistoryMetric::SUPPLIER_STOCK, ValueHistoryMetric::INSTOCK, ValueHistoryMetric::PARAMETER];

    private const BATCH_SIZE = 1000;

    private bool $dry_run = false;
    /** @var array<int, array<string, true>> The existing entries per part, see ValueHistoryRecorder::fetchExistingDays() */
    private array $existing = [];
    /** @var array<int, true> The parts which got new entries */
    private array $parts = [];
    private int $created = 0;
    private int $pending = 0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ValueHistoryRecorder $recorder,
        private readonly ValueHistoryCollector $collector,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('metric', 'm', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            sprintf('The metrics to import (%s). By default all of them which are recorded.',
                implode(', ', array_map(static fn(ValueHistoryMetric $metric) => $metric->value, self::IMPORTABLE_METRICS))));
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show how many entries would be created, without saving them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $this->dry_run = (bool) $input->getOption('dry-run');

        $metrics = [];
        foreach ($input->getOption('metric') as $name) {
            $metric = ValueHistoryMetric::tryFrom($name);
            if ($metric === null || !in_array($metric, self::IMPORTABLE_METRICS, true)) {
                $io->error(sprintf('The metric "%s" can not be imported from the event log.', $name));

                return Command::INVALID;
            }
            $metrics[] = $metric;
        }
        if ($metrics === []) {
            $metrics = array_values(array_filter(self::IMPORTABLE_METRICS,
                fn(ValueHistoryMetric $metric) => in_array($metric, $this->collector->getRecordedMetrics(), true)));
        }
        if ($metrics === []) {
            $io->warning('Nothing to import: the value history is disabled, or none of the importable metrics is recorded.');

            return Command::SUCCESS;
        }

        $connection = $this->em->getConnection();
        if (!$this->dry_run) {
            $connection->beginTransaction();
        }
        try {
            foreach ($metrics as $metric) {
                $before = $this->created;
                match ($metric) {
                    ValueHistoryMetric::SUPPLIER_STOCK => $this->importSupplierStock(),
                    ValueHistoryMetric::INSTOCK => $this->importInstock(),
                    ValueHistoryMetric::PARAMETER => $this->importParameters($io),
                };
                $io->writeln(sprintf('%s: %d entries', $metric->value, $this->created - $before));
            }
            if (!$this->dry_run) {
                $connection->commit();
            }
        } catch (\Throwable $exception) {
            if (!$this->dry_run) {
                $connection->rollBack();
            }
            throw $exception;
        }

        $io->success(sprintf($this->dry_run ? 'Would create %d history entries for %d parts.' : 'Created %d history entries for %d parts.',
            $this->created, count($this->parts)));

        return Command::SUCCESS;
    }

    private function add(int $part_id, ValueHistorySample $sample, \DateTimeImmutable $observed_at): void
    {
        $this->existing[$part_id] ??= $this->recorder->fetchExistingDays($part_id);
        if (!$this->recorder->addPastValue($part_id, $sample, $observed_at, $this->existing[$part_id], $this->dry_run)) {
            return;
        }

        $this->created++;
        $this->parts[$part_id] = true;
        if (!$this->dry_run && ++$this->pending >= self::BATCH_SIZE) {
            $connection = $this->em->getConnection();
            $connection->commit();
            $connection->beginTransaction();
            $this->pending = 0;
        }
    }

    /**
     * The stock of the suppliers: every retrieval of the stock of an orderdetail is logged.
     */
    private function importSupplierStock(): void
    {
        //The newest entries first, as the stock is reconstructed going back from the current value
        $query = $this->em->createQuery(
            'SELECT log.target_id AS target_id, log.timestamp AS timestamp, log.extra AS extra FROM '
            .ElementEditedLogEntry::class.' log WHERE log.target_type = :target_type ORDER BY log.target_id ASC, log.timestamp DESC, log.id DESC'
        )->setParameter('target_type', LogTargetType::ORDERDETAIL);

        $current_id = null;
        $changes = [];
        $count = 0;
        foreach ($query->toIterable() as $row) {
            if ($row['target_id'] !== $current_id) {
                if ($current_id !== null) {
                    $this->importOrderdetail($current_id, $changes);
                    //The orderdetails are only read, so they can be removed from the memory
                    if (++$count % 500 === 0) {
                        $this->em->clear();
                    }
                }
                $current_id = $row['target_id'];
                $changes = [];
            }
            $changes[] = $row;
        }
        if ($current_id !== null) {
            $this->importOrderdetail($current_id, $changes);
        }
        $this->em->clear();
    }

    /**
     * @param  array<array{target_id: int, timestamp: \DateTimeImmutable, extra: array}>  $changes  The log entries of the orderdetail, the newest first
     */
    private function importOrderdetail(int $orderdetail_id, array $changes): void
    {
        $orderdetail = $this->em->find(Orderdetail::class, $orderdetail_id);
        $part_id = $orderdetail?->getPart()?->getID();
        if ($orderdetail === null || $part_id === null) {
            //The orderdetail was deleted in the meantime
            return;
        }
        $series = ValueHistoryCollector::orderdetailSeries($orderdetail);
        $label = ValueHistoryCollector::orderdetailLabel($orderdetail);

        //The stock after the newest change is the current one. False means that it is not known
        $amount = $orderdetail->getAvailableAmountUpdatedAt() !== null ? $orderdetail->getAvailableAmount() : false;

        foreach ($changes as $change) {
            $new = $change['extra']['n'] ?? [];
            $old = $change['extra']['d'] ?? [];
            if (!array_key_exists('available_amount', $new) && !array_key_exists('available_amount_updated_at', $new)
                && !array_key_exists('available_amount', $old) && !array_key_exists('available_amount_updated_at', $old)) {
                continue;
            }

            //The new value, if it was logged, is more reliable than the one reconstructed from later changes
            if (array_key_exists('available_amount', $new)) {
                $amount = $new['available_amount'] === null ? null : (float) $new['available_amount'];
            }

            if ($amount !== false && $amount !== null) {
                //The newest change of a day holds the value of that day, which is the first one added
                $retrieved_at = $this->parseLoggedDate($new['available_amount_updated_at'] ?? null) ?? $change['timestamp'];
                $this->add($part_id, new ValueHistorySample(ValueHistoryMetric::SUPPLIER_STOCK, $series, $label, $amount), $retrieved_at);
            }

            //Going back in time: before this change, the stock was the old value (or unknown, if it was not logged)
            if (array_key_exists('available_amount', $old)) {
                $amount = $old['available_amount'] === null ? null : (float) $old['available_amount'];
            } elseif (array_key_exists('available_amount', $new)) {
                $amount = false;
            }
        }
    }

    /**
     * The own stock: the changes of the amount of the lots are logged (as stock changes and as edits of the lot).
     * The absolute amounts of each lot are tracked (and not the changes), so that a change logged twice does not count
     * twice. Lots which were deleted are not known anymore, so they are missing in the stock before their deletion.
     */
    private function importInstock(): void
    {
        $lot_parts = [];
        $amounts = [];
        foreach ($this->em->createQuery('SELECT lot.id AS id, IDENTITY(lot.part) AS part_id, lot.amount AS amount, lot.instock_unknown AS unknown FROM '
            .PartLot::class.' lot')->getArrayResult() as $lot) {
            //Lots with an unknown amount are not part of the stock
            if (!$lot['unknown'] && $lot['part_id'] !== null) {
                $lot_parts[(int) $lot['id']] = (int) $lot['part_id'];
                $amounts[(int) $lot['part_id']][(int) $lot['id']] = (float) $lot['amount'];
            }
        }
        $units = [];
        foreach ($this->em->createQuery('SELECT p.id AS id, mu.unit AS unit FROM '.Part::class.' p JOIN p.partUnit mu')
            ->getArrayResult() as $part) {
            $units[(int) $part['id']] = (string) $part['unit'];
        }

        //All changes of the lots, the newest first
        $events = [];
        foreach ([ElementEditedLogEntry::class, PartStockChangedLogEntry::class, ElementCreatedLogEntry::class] as $class) {
            foreach ($this->em->createQuery('SELECT log.id AS id, log.target_id AS target_id, log.timestamp AS timestamp, log.extra AS extra FROM '
                .$class.' log WHERE log.target_type = :target_type')->setParameter('target_type', LogTargetType::PART_LOT)->toIterable() as $row) {
                if (isset($lot_parts[$row['target_id']])) {
                    $row['class'] = $class;
                    $events[] = $row;
                }
            }
        }
        usort($events, static fn(array $a, array $b) => [$b['timestamp'], $b['id']] <=> [$a['timestamp'], $a['id']]);

        foreach ($events as $event) {
            $lot = $event['target_id'];
            $part_id = $lot_parts[$lot];
            $extra = $event['extra'] ?? [];
            $observed_at = $event['timestamp'];

            //The amount after the change, and before it (null: the lot did not exist)
            if ($event['class'] === ElementEditedLogEntry::class) {
                if (!array_key_exists('amount', $extra['n'] ?? []) || !array_key_exists('amount', $extra['d'] ?? [])) {
                    continue;
                }
                $after = (float) $extra['n']['amount'];
                $before = (float) $extra['d']['amount'];
            } elseif ($event['class'] === PartStockChangedLogEntry::class) {
                if (!isset($extra['n'], $extra['o'])) {
                    continue;
                }
                $after = (float) $extra['n'];
                $before = (float) $extra['o'];
                //The time the stock was changed, if it was given
                $action = isset($extra['a']) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $extra['a']) : false;
                $observed_at = $action !== false ? $action : $observed_at;
            } else {
                $after = $amounts[$part_id][$lot] ?? 0.0;
                $before = null;
            }

            $amounts[$part_id][$lot] = $after;
            $this->add($part_id, new ValueHistorySample(ValueHistoryMetric::INSTOCK, 'total', '', array_sum($amounts[$part_id]),
                $units[$part_id] ?? ''), $observed_at);

            if ($before === null) {
                unset($amounts[$part_id][$lot]);
            } else {
                $amounts[$part_id][$lot] = $before;
            }
        }
    }

    /**
     * The parameters which are recorded: every change of a parameter is logged. Before the first change, a parameter
     * had the value it was created with.
     */
    private function importParameters(SymfonyStyle $io): void
    {
        $parameters = [];
        foreach ($this->em->createQuery('SELECT param.id AS id, IDENTITY(param.element) AS part_id, param.name AS name, param.value_min AS value_min,'
            .' param.value_typical AS value_typical, param.value_max AS value_max, param.value_text AS value_text, param.unit AS unit,'
            .' param.addedDate AS added FROM '.PartParameter::class.' param')->getArrayResult() as $parameter) {
            if ($parameter['part_id'] !== null && $this->collector->isParameterRecorded($parameter['name'])) {
                $parameters[(int) $parameter['id']] = $parameter;
            }
        }
        if ($parameters === []) {
            $io->writeln('No parameters are recorded (see the value history settings).');

            return;
        }

        $changes = [];
        foreach ($this->em->createQuery('SELECT log.target_id AS target_id, log.timestamp AS timestamp, log.extra AS extra FROM '
            .ElementEditedLogEntry::class.' log WHERE log.target_type = :target_type ORDER BY log.timestamp DESC, log.id DESC')
            ->setParameter('target_type', LogTargetType::PARAMETER)->toIterable() as $row) {
            if (isset($parameters[$row['target_id']])) {
                $changes[$row['target_id']][] = $row;
            }
        }

        $fields = ['name', 'value_min', 'value_typical', 'value_max', 'value_text', 'unit'];
        foreach ($parameters as $id => $state) {
            $part_id = (int) $state['part_id'];
            //The series is named after the current name of the parameter
            $series = ValueHistoryCollector::parameterSeries($state['name']);
            $label = trim($state['name']);

            foreach ($changes[$id] ?? [] as $change) {
                $new = array_intersect_key($change['extra']['n'] ?? [], array_flip($fields));
                $old = array_intersect_key($change['extra']['d'] ?? [], array_flip($fields));
                if ($new === [] && $old === []) {
                    continue;
                }
                $state = array_merge($state, $new);
                $this->addParameterValue($part_id, $series, $label, $state, $change['timestamp']);
                $state = array_merge($state, $old);
            }

            if ($state['added'] instanceof \DateTimeImmutable) {
                $this->addParameterValue($part_id, $series, $label, $state, $state['added']);
            }
        }
    }

    /**
     * @param  array{value_min: mixed, value_typical: mixed, value_max: mixed, value_text: mixed, unit: mixed}  $state
     */
    private function addParameterValue(int $part_id, string $series, string $label, array $state, \DateTimeImmutable $observed_at): void
    {
        $float = static fn(mixed $value): ?float => is_numeric($value) ? (float) $value : null;
        $value = ValueHistoryCollector::numericValue($float($state['value_min']), $float($state['value_typical']),
            $float($state['value_max']), (string) $state['value_text']);
        if ($value !== null) {
            $this->add($part_id, new ValueHistorySample(ValueHistoryMetric::PARAMETER, $series, $label, $value, (string) $state['unit']),
                $observed_at);
        }
    }

    /**
     * The event log stores dates as serialized DateTime objects (an array with the date and the timezone).
     */
    private function parseLoggedDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_array($value) || !isset($value['date']) || !is_string($value['date'])) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value['date'], new \DateTimeZone(is_string($value['timezone'] ?? null) ? $value['timezone'] : 'UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
