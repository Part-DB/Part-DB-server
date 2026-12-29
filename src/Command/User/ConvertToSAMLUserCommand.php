<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Command\User;

use Symfony\Component\Console\Attribute\AsCommand;
use App\Entity\UserSystem\User;
use App\Security\SamlUserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('partdb:user:convert-to-saml-user|partdb:users:convert-to-saml-user|partdb:user:convert-to-sso-user|partdb:users:convert-to-sso-user', 'Converts a local user to an SSO (SAML/OIDC) user (and vice versa)')]
class ConvertToSAMLUserCommand extends Command
{
    public function __construct(
        protected EntityManagerInterface $entityManager,
        #[Autowire(param: 'partdb.saml.enabled')]
        protected bool $saml_enabled,
        #[Autowire(param: 'partdb.oidc.enabled')]
        protected bool $oidc_enabled,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp('This converts a local user, which can login via the login form, to an SSO user, which can only login via SSO (SAML or OpenID Connect). This is useful if you want to migrate from a local user system to an SSO user system.')
            ->addArgument('user', InputArgument::REQUIRED, 'The username (or email) of the user')
            ->addOption('to-local', null, InputOption::VALUE_NONE, 'Converts an SSO user to a local user')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user_name = $input->getArgument('user');
        $to_local = $input->getOption('to-local');

        if (!$this->saml_enabled && !$this->oidc_enabled && !$to_local) {
            if (!$io->confirm('Neither SAML nor OIDC login is configured. You will not be able to login with this user anymore, when SSO is not configured. Do you really want to continue?')) {
                $io->warning('Aborted, nothing was changed.');

                return Command::SUCCESS;
            }
        }

        /** @var User $user */
        $user = $this->entityManager->getRepository(User::class)->findByEmailOrName($user_name);

        if (!$user) {
            $io->error('User not found!');

            return Command::FAILURE;
        }

        $io->info('User found: '.$user->getFullName(true) . ': '.$user->getEmail().' [ID: ' . $user->getID() . ']');

        if ($user->isSamlUser() !== $to_local) {
            $io->error(sprintf('This user already is a %s user. Nothing was changed.', $to_local ? 'local' : 'SSO'));

            return Command::FAILURE;
        }

        if ($to_local) {
            return $this->toLocal($user, $io);
        }

        return $this->toSAML($user, $io);
    }

    public function toLocal(User $user, SymfonyStyle $io): int
    {
        if (!$io->confirm('You are going to convert an SSO user to a local user. This means, that the user can only login via the login form. '
            . 'The permissions and groups settings of the user will remain unchanged. Do you really want to continue?')) {
            $io->warning('Aborted, nothing was changed.');

            return Command::SUCCESS;
        }

        $user->setSamlUser(false);
        $user->setPassword(SamlUserFactory::SAML_PASSWORD_PLACEHOLDER);

        $this->entityManager->flush();

        $io->success('User converted to local user! You will need to set a password for this user, before you can login with it.');

        return 0;
    }

    public function toSAML(User $user, SymfonyStyle $io): int
    {
        if (!$io->confirm('You are going to convert a local user to an SSO user. This means, that the user can only login via SSO afterwards. The password in the DB will be removed. '
            . 'The permissions and groups settings of the user will remain unchanged. Do you really want to continue?')) {
            $io->warning('Aborted, nothing was changed.');

            return Command::SUCCESS;
        }

        $user->setSamlUser(true);
        //SSO users can not change their password in Part-DB
        $user->setNeedPwChange(false);
        $user->setPassword(SamlUserFactory::SAML_PASSWORD_PLACEHOLDER);

        $this->entityManager->flush();

        $io->success('User converted to SSO user! You can now login with this user via SSO.');

        return 0;
    }

}
