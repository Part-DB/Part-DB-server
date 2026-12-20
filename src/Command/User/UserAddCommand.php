<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Command\User;

use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand('partdb:user:add|partdb:users:add', 'Creates a new local user')]
class UserAddCommand extends Command
{
    private const NO_GROUP_CHOICE = '(no group)';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(<<<'HELP'
Creates a new local user. Missing values are asked interactively (including a list of the existing groups).
To use the command non-interactively (e.g. in scripts or docker), pass at least the username and the
<info>--password</info> option and add <info>--no-interaction</info>:

  <info>php bin/console partdb:user:add editor --password=secret --group=users -n</info>

Note that passwords given on the command line may be visible to other users of the system (process list, shell history).
HELP
            )
            ->addArgument('username', InputArgument::OPTIONAL, 'The username of the new user')
            ->addOption('password', 'p', InputOption::VALUE_REQUIRED, 'The password of the new user (asked interactively if not given)')
            ->addOption('group', 'g', InputOption::VALUE_REQUIRED, 'The name or ID of the group the user should belong to')
            ->addOption('no-group', null, InputOption::VALUE_NONE, 'Do not assign the user to any group (do not ask for one)')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'The email address of the user')
            ->addOption('first-name', null, InputOption::VALUE_REQUIRED, 'The first name of the user')
            ->addOption('last-name', null, InputOption::VALUE_REQUIRED, 'The last name of the user')
            ->addOption('need-pw-change', null, InputOption::VALUE_NONE, 'Force the user to change the password on first login')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $interactive = $input->isInteractive();

        /** @var Group[] $groups */
        $groups = $this->entityManager->getRepository(Group::class)->findBy([], ['name' => 'ASC']);

        //Username
        $username = $input->getArgument('username');
        if ($username === null || $username === '') {
            if (!$interactive) {
                $io->error('The username argument is required in non-interactive mode.');
                return Command::FAILURE;
            }
            $username = $io->ask('Username', null, static function (?string $value): string {
                if ($value === null || trim($value) === '') {
                    throw new \RuntimeException('The username must not be empty.');
                }
                return trim($value);
            });
        }

        if ($this->entityManager->getRepository(User::class)->findOneBy(['name' => $username]) instanceof User) {
            $io->error(sprintf('A user with the name "%s" already exists!', $username));
            return Command::FAILURE;
        }

        //Group
        $group = null;
        $group_option = $input->getOption('group');
        if ($input->getOption('no-group')) {
            if ($group_option !== null) {
                $io->error('The options --group and --no-group can not be used together.');
                return Command::FAILURE;
            }
        } elseif ($group_option !== null) {
            $group = $this->findGroup($groups, (string) $group_option);
            if (!$group instanceof Group) {
                $io->error(sprintf('No group with the name or ID "%s" found. Available groups: %s', $group_option,
                    $groups === [] ? '(none)' : implode(', ', array_map(static fn (Group $g): string => $g->getName(), $groups))));
                return Command::FAILURE;
            }
        } elseif ($interactive) {
            $choices = [self::NO_GROUP_CHOICE, ...array_map(static fn (Group $g): string => $g->getName(), $groups)];
            $answer = $io->askQuestion(new ChoiceQuestion('Group of the user', $choices, 0));
            $group = $answer === self::NO_GROUP_CHOICE ? null : $this->findGroup($groups, $answer);
        } else {
            $io->warning('No group given. The user will have no permissions (besides those inherited by the system defaults). Use --group to assign one.');
        }

        //Password
        $password = $input->getOption('password');
        if ($password === null || $password === '') {
            if (!$interactive) {
                $io->error('The --password option is required in non-interactive mode.');
                return Command::FAILURE;
            }
            $password = $this->askPassword($io);
        }

        $user = new User();
        $user->setName($username);
        $user->setNeedPwChange((bool) $input->getOption('need-pw-change'));
        $user->setGroup($group);
        $user->setEmail($input->getOption('email'));
        $user->setFirstName($input->getOption('first-name'));
        $user->setLastName($input->getOption('last-name'));
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));

        $errors = $this->validator->validate($user);
        if (count($errors) > 0) {
            foreach ($errors as $error) {
                $io->error(sprintf('%s: %s', $error->getPropertyPath(), $error->getMessage()));
            }
            return Command::FAILURE;
        }

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(sprintf('User "%s" (ID %d) was created%s.', $user->getName(), $user->getID(),
            $group instanceof Group ? sprintf(' in group "%s"', $group->getName()) : ''));

        return Command::SUCCESS;
    }

    /**
     * @param Group[] $groups
     */
    private function findGroup(array $groups, string $name_or_id): ?Group
    {
        foreach ($groups as $group) {
            if ($group->getName() === $name_or_id) {
                return $group;
            }
        }
        if (ctype_digit($name_or_id)) {
            foreach ($groups as $group) {
                if ($group->getID() === (int) $name_or_id) {
                    return $group;
                }
            }
        }

        return null;
    }

    private function askPassword(SymfonyStyle $io): string
    {
        while (true) {
            $pw1 = $io->askHidden('Password');
            if ($pw1 === null || $pw1 === '') {
                $io->error('No password entered! Please try again.');
                continue;
            }
            $pw2 = $io->askHidden('Confirm password');
            if ($pw1 === $pw2) {
                return $pw1;
            }
            $io->error('The entered passwords did not match! Please try again.');
        }
    }
}
