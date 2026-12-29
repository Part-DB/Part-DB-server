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

namespace App\Services\UserSystem;

use App\Entity\UserSystem\User;
use App\Services\System\TrustedUrlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class PasswordResetManager
{
    protected PasswordHasherInterface $passwordEncoder;

    public function __construct(protected MailerInterface $mailer, protected EntityManagerInterface $em,
                                protected TranslatorInterface $translator, protected UserPasswordHasherInterface $userPasswordEncoder,
                                PasswordHasherFactoryInterface $encoderFactory,
                                protected TrustedUrlGenerator $trustedUrlGenerator, protected LoggerInterface $logger)
    {
        $this->passwordEncoder = $encoderFactory->getPasswordHasher(User::class);
    }

    public function request(string $name_or_email): void
    {
        $repo = $this->em->getRepository(User::class);

        //Try to find a user by the given string
        $user = $repo->findByEmailOrName($name_or_email);
        //Do nothing if no user was found
        if (!$user instanceof User) {
            return;
        }

        //These users can not log in with a password, so a new one would be useless
        if ($user->isSamlUser() || $user->isDisabled()) {
            return;
        }

        $unencrypted_token = md5(random_bytes(32));
        $user->setPwResetToken($this->passwordEncoder->hash($unencrypted_token));

        //Determine the expiration datetime of
        $expiration_date = new \DateTimeImmutable("+2 hours");
        $user->setPwResetExpires($expiration_date);

        //The token must be usable, when the mail arrives
        $this->em->flush();

        if ($user->getEmail() !== null && $user->getEmail() !== '') {
            $reset_url = $this->trustedUrlGenerator->generate('pw_reset_new_pw', ['user' => $user->getName(), 'token' => $unencrypted_token]);
            $reset_url_fallback = $this->trustedUrlGenerator->generate('pw_reset_new_pw');

            $address = new Address($user->getEmail(), $user->getFullName());
            $mail = new TemplatedEmail();
            $mail->to($address);
            $mail->subject($this->translator->trans('pw_reset.email.subject'));
            $mail->htmlTemplate('mail/pw_reset.html.twig');
            $mail->context([
                'expiration_date' => $expiration_date,
                'token' => $unencrypted_token,
                'user' => $user,
                'reset_url' => $reset_url,
                'reset_url_fallback' => $reset_url_fallback,
            ]);

            //Send email
            try {
                $this->mailer->send($mail);
            } catch (TransportExceptionInterface $exception) {
                //Showing an error would reveal that the user exists, as nothing is sent for unknown users
                $this->logger->error('Could not send the password reset mail: '.$exception->getMessage(), ['exception' => $exception]);
            }
        }
    }

    /**
     * Sets the new password of the user with the given name, if the token is valid.
     *
     * @param string $username     The name of the user, which password should be reset
     * @param string $token        The token that should be used to reset the password
     * @param string $new_password The new password that should be applied to user
     *
     * @return bool Returns true, if the new password was applied. False, if either the username is unknown or the
     *              token is invalid or expired.
     */
    public function setNewPassword(string $username, string $token, string $new_password): bool
    {
        //Try to find the user
        $repo = $this->em->getRepository(User::class);
        $user = $repo->findByUsername($username);

        //If no user matching the name, show an error message
        if (!$user instanceof User) {
            return false;
        }

        //The user could be changed, after the mail was sent
        if ($user->isSamlUser() || $user->isDisabled()) {
            return false;
        }

        //Check if token is expired yet
        if ($user->getPwResetExpires() < new \DateTimeImmutable()) {
            return false;
        }

        //Check if token is valid
        if (!$this->passwordEncoder->verify($user->getPwResetToken(), $token)) {
            return false;
        }

        //When everything was valid, apply the new password
        $user->setPassword($this->userPasswordEncoder->hashPassword($user, $new_password));
        //The user has just chosen a new password
        $user->setNeedPwChange(false);

        //Remove token
        $user->setPwResetToken(null);
        $user->setPwResetExpires(new \DateTimeImmutable());

        //Save to DB
        $this->em->flush();

        return true;
    }
}
