<?php

declare(strict_types=1);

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
namespace App\Tests\Entity\UserSystem;

use App\Entity\UserSystem\User;
use App\Entity\UserSystem\WebauthnKey;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Webauthn\PublicKeyCredentialSource;
use Webauthn\TrustPath\EmptyTrustPath;

#[Group('DB')]
final class WebauthnKeyTest extends KernelTestCase
{
    /** The signature counter is an unsigned 32-bit integer, so its maximum does not fit in a signed INT column */
    private const MAX_COUNTER = 4_294_967_295;

    private function createKey(): WebauthnKey
    {
        return WebauthnKey::fromRegistration(new PublicKeyCredentialSource(
            publicKeyCredentialId: 'credential-id',
            type: 'public-key',
            transports: ['usb'],
            attestationType: 'none',
            trustPath: new EmptyTrustPath(),
            aaguid: Uuid::v4(),
            credentialPublicKey: 'public-key',
            userHandle: '2',
            counter: self::MAX_COUNTER,
            uvInitialized: true,
            rpId: 'partdb.example.com',
        ));
    }

    public function testFromRegistration(): void
    {
        $key = $this->createKey();

        $this->assertSame('partdb.example.com', $key->rpId);
        $this->assertTrue($key->uvInitialized);
        //A key must never be usable without a password, unless it was explicitly allowed
        $this->assertFalse($key->isPasswordlessLogin());
    }

    public function testPersist(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $key = $this->createKey();
        $key->setName('Test key');
        $key->setUser($em->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $key->setPasswordlessLogin(true);
        $em->persist($key);
        $em->flush();
        $id = $key->getId();
        $em->clear();

        $key = $em->find(WebauthnKey::class, $id);
        $this->assertInstanceOf(WebauthnKey::class, $key);
        $this->assertSame(self::MAX_COUNTER, $key->counter);
        $this->assertSame('partdb.example.com', $key->rpId);
        $this->assertTrue($key->isPasswordlessLogin());
    }
}
