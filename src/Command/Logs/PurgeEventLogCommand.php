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

namespace App\Command\Logs;

use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ConfigChangedLogEntry;
use App\Entity\LogSystem\DatabaseUpdatedLogEntry;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\ExceptionLogEntry;
use App\Entity\LogSystem\LegacyInstockChangedLogEntry;
use App\Entity\LogSystem\LoginFailedLogEntry;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\LogSystem\SecurityEventLogEntry;
use App\Entity\LogSystem\UserLoginLogEntry;
use App\Entity\LogSystem\UserLogoutLogEntry;
use App\Entity\LogSystem\UserNotAllowedLogEntry;
use App\Repository\LogEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see \App\Tests\Command\Logs\PurgeEventLogCommandTest
 */
#[AsCommand('partdb:logs:purge', 'Delete old entries from the event log.')]
final class PurgeEventLogCommand extends Command
{
    /** @var array<string, class-string<AbstractLogEntry>> */
    private const TYPES = [
        'user_login' => UserLoginLogEntry::class,
        'user_logout' => UserLogoutLogEntry::class,
        'user_not_allowed' => UserNotAllowedLogEntry::class,
        'login_failed' => LoginFailedLogEntry::class,
        'security' => SecurityEventLogEntry::class,
        'exception' => ExceptionLogEntry::class,
        'config_changed' => ConfigChangedLogEntry::class,
        'database_updated' => DatabaseUpdatedLogEntry::class,
        'element_created' => ElementCreatedLogEntry::class,
        'element_edited' => ElementEditedLogEntry::class,
        'element_deleted' => ElementDeletedLogEntry::class,
        'collection_element_deleted' => CollectionElementDeleted::class,
        'part_stock_changed' => PartStockChangedLogEntry::class,
        'instock_changed' => LegacyInstockChangedLogEntry::class,
    ];

    /** The types that can be deleted without losing anything besides the information, that the event happened */
    private const DEFAULT_TYPES = ['user_login', 'user_logout', 'user_not_allowed', 'login_failed'];

    /** The types that are needed to show the history of elements, and to undo changes */
    private const HISTORY_TYPES = ['element_created', 'element_edited', 'element_deleted', 'collection_element_deleted',
        'part_stock_changed', 'instock_changed'];

    private readonly LogEntryRepository $repo;

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->repo = $entityManager->getRepository(AbstractLogEntry::class);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Delete entries older than this time span (e.g. "90 days" or "1 year"). Required.')
            ->addOption('type', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Only delete entries of this type (can be used multiple times). Possible values: '.implode(', ', array_keys(self::TYPES)).'. Default: '.implode(', ', self::DEFAULT_TYPES))
            ->addOption('all', null, InputOption::VALUE_NONE, 'Delete entries of all types, including the history of elements.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show how many entries would be deleted.')
            ->setHelp(<<<'HELP'
                By default, only logins, failed logins, logouts and denied accesses are deleted. All other types have to be
                selected explicitly with <info>--type</info> or <info>--all</info>:

                  <info>%command.full_name% --older-than="90 days"</info>
                  <info>%command.full_name% --older-than="2 years" --type=element_edited --type=element_created</info>

                Changes can not be undone or viewed anymore, after their entries were deleted.

                Use <info>--no-interaction</info> to delete the entries without confirmation (e.g. in a cronjob).
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $date = $this->parseAge($input->getOption('older-than'));
        if ($date === null) {
            $io->error('Specify the minimum age of the entries to delete with --older-than, e.g. --older-than="90 days".');

            return Command::INVALID;
        }

        $types = $input->getOption('type');
        if ($input->getOption('all')) {
            if ($types !== []) {
                $io->error('The options --type and --all can not be used together.');

                return Command::INVALID;
            }
            $types = array_keys(self::TYPES);
        } elseif ($types === []) {
            $types = self::DEFAULT_TYPES;
        }
        $types = array_values(array_unique($types));

        $unknown = array_diff($types, array_keys(self::TYPES));
        if ($unknown !== []) {
            $io->error(sprintf('Unknown log type: %s. Possible values: %s', implode(', ', $unknown), implode(', ', array_keys(self::TYPES))));

            return Command::INVALID;
        }

        $counts = [];
        foreach ($types as $type) {
            $counts[$type] = $this->repo->countOlderThan(self::TYPES[$type], $date);
        }
        $total = array_sum($counts);

        $io->text(sprintf('Log entries created before %s:', $date->format('Y-m-d H:i:s')));
        $io->table(['Type', 'Entries'], array_map(null, array_keys($counts), array_values($counts)));

        if ($total === 0) {
            $io->success('There are no log entries to delete.');

            return Command::SUCCESS;
        }

        if (array_any(self::HISTORY_TYPES, static fn(string $type): bool => ($counts[$type] ?? 0) > 0)) {
            $io->warning('This deletes a part of the history of your elements. The affected changes can not be viewed or undone anymore.');
        }

        if ($input->getOption('dry-run')) {
            $io->info(sprintf('Dry run: %d log entries would be deleted.', $total));

            return Command::SUCCESS;
        }

        if (!$io->confirm(sprintf('Do you really want to delete %d log entries? This can not be undone!', $total), !$input->isInteractive())) {
            $io->text('Nothing was deleted.');

            return Command::SUCCESS;
        }

        $deleted = 0;
        foreach (array_keys(array_filter($counts, static fn(int $count): bool => $count > 0)) as $type) {
            $deleted += $this->repo->deleteOlderThan(self::TYPES[$type], $date);
        }
        $io->success(sprintf('Deleted %d log entries.', $deleted));

        return Command::SUCCESS;
    }

    /**
     * Returns the date which is the given time span ago, or null if the time span is invalid.
     */
    private function parseAge(?string $age): ?\DateTimeImmutable
    {
        //Only accept plain time spans, as PHP would also parse things like "yesterday" or "-1 year"
        if ($age === null || preg_match('/^\s*\d+\s*(day|week|month|year)s?(\s+\d+\s*(day|week|month|year)s?)*\s*$/i', $age) !== 1) {
            return null;
        }

        $now = new \DateTimeImmutable();
        $date = $now->sub(\DateInterval::createFromDateString($age));

        return $date < $now ? $date : null;
    }
}
