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
namespace App\Tests\Entity\LogSystem;

use App\DataTables\Filters\LogFilter;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\SecurityEventLogEntry;
use App\Entity\LogSystem\UserLoginLogEntry;
use App\Events\SecurityEvents;
use App\Form\Filters\LogFilterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class LogEntryTypeTest extends KernelTestCase
{
    /**
     * @return array<class-string<AbstractLogEntry>>
     */
    private function getLogEntryClasses(): array
    {
        return array_values(self::getContainer()->get(EntityManagerInterface::class)
            ->getClassMetadata(AbstractLogEntry::class)->discriminatorMap);
    }

    public function testEveryClassHasUniqueTranslatedType(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        $catalogue = $translator->getCatalogue('en');
        $classes = $this->getLogEntryClasses();
        self::assertNotEmpty($classes);

        foreach ($classes as $class) {
            self::assertNotSame(AbstractLogEntry::TYPE, $class::TYPE, $class);
            self::assertTrue($catalogue->defines($class::getTypeLabelKey()), $class::getTypeLabelKey());
        }
        self::assertCount(count($classes), array_unique(array_map(static fn(string $class): string => $class::TYPE, $classes)));
    }

    public function testEverySecurityEventIsTranslated(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        $catalogue = $translator->getCatalogue('en');

        foreach (SecurityEventLogEntry::SECURITY_TYPE_MAPPING as $type) {
            self::assertTrue($catalogue->defines('log.type.'.$type), $type);
        }
    }

    public function testTrans(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        self::assertSame('log.type.user_login', (new UserLoginLogEntry('127.0.0.1'))->trans($translator));

        //Security events use the label of the specific event, but have a general label for the whole class
        $log = new SecurityEventLogEntry(SecurityEvents::PASSWORD_RESET, '127.0.0.1');
        self::assertSame('log.type.security.password_reset', $log->trans($translator));
        self::assertSame('log.type.security', SecurityEventLogEntry::getTypeLabelKey());
    }

    public function testFilterOffersEveryClass(): void
    {
        $form = self::getContainer()->get(FormFactoryInterface::class)->create(LogFilterType::class, new LogFilter());

        self::assertEqualsCanonicalizing(
            $this->getLogEntryClasses(),
            array_values($form->get('eventType')->get('value')->getConfig()->getOption('choices'))
        );
    }
}
