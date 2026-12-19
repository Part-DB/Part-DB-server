<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

use Symfony\Component\Console\Attribute\AsCommand;
use App\Entity\UserSystem\User;
use App\Events\SecurityEvent;
use App\Events\SecurityEvents;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand('partdb:users:set-password|app:set-password|users:set-password|partdb:user:set-password', 'Sets the password of a user')]
class SetPasswordCommand extends Command
{
    public function __construct(protected EntityManagerInterface $entityManager, protected UserPasswordHasherInterface $encoder, protected EventDispatcherInterface $eventDispatcher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp('This password allows you to set the password of a user, without knowing the old password. '
                .'To use it non-interactively, pass --password and --no-interaction. Note that passwords given on the command line may be visible to other users of the system (process list, shell history).')
            ->addArgument('user', InputArgument::REQUIRED, 'The username or email of the user')
            ->addOption('password', 'p', InputOption::VALUE_REQUIRED, 'The new password (asked interactively if not given)')
            ->addOption('need-pw-change', null, InputOption::VALUE_NEGATABLE, 'Whether the user has to change the password on the next login (unchanged if not given)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user_name = $input->getArgument('user');

        $user = $this->entityManager->getRepository(User::class)->findByEmailOrName($user_name);

        if (!$user instanceof User) {
            $io->error(sprintf('No user with the given username %s found in the database!', $user_name));

            return Command::FAILURE;
        }

        $io->note('User found!');

        if ($user->isSamlUser()) {
            $io->error('This user is a SAML user, so you can not change the password!');
            return Command::FAILURE;
        }

        $new_password = $input->getOption('password');
        if ($new_password === '') {
            $io->error('The password must not be empty!');
            return Command::FAILURE;
        }

        if ($new_password === null && !$input->isInteractive()) {
            $io->error('The --password option is required in non-interactive mode. If you are using docker exec, you can also use the -it flag to enter it interactively.');
            return Command::FAILURE;
        }

        //In non-interactive mode, passing the password is considered as confirmation
        if ($input->isInteractive()) {
            $proceed = $io->confirm(
                sprintf('You are going to change the password of %s with ID %d. Proceed?',
                    $user->getFullName(true), $user->getID()));

            if (!$proceed) {
                return Command::FAILURE;
            }
        }

        if ($new_password === null) {
            $new_password = $this->askPassword($io);
        }

        //Encode password
        $hash = $this->encoder->hashPassword($user, $new_password);
        $user->setPassword($hash);

        //Only change the flag if the option was explicitly given
        $need_pw_change = $input->getOption('need-pw-change');
        if ($need_pw_change !== null) {
            $user->setNeedPwChange($need_pw_change);
        }

        //And save it to databae
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success('Password was set successful! You can now log in using the new password.');

        $security_event = new SecurityEvent($user);
        $this->eventDispatcher->dispatch($security_event, SecurityEvents::PASSWORD_CHANGED);

        return Command::SUCCESS;
    }

    private function askPassword(SymfonyStyle $io): string
    {
        while (true) {
            $pw1 = $io->askHidden('Please enter new password:');
            if ($pw1 === null || $pw1 === '') {
                $io->error('No password entered! Please try again.');
                continue;
            }

            $pw2 = $io->askHidden('Please confirm:');
            if ($pw1 === $pw2) {
                return $pw1;
            }
            $io->error('The entered password did not match! Please try again.');
        }
    }
}
