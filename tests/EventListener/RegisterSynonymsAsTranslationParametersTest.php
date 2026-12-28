<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2025 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Tests\EventListener;

use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpFoundation\Request;
use App\EventListener\RegisterSynonymsAsTranslationParametersListener;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RegisterSynonymsAsTranslationParametersTest extends KernelTestCase
{

    private RegisterSynonymsAsTranslationParametersListener $listener;

    public function setUp(): void
    {
        self::bootKernel();
        $this->listener = self::getContainer()->get(RegisterSynonymsAsTranslationParametersListener::class);
    }

    public function testGetSynonymPlaceholders(): void
    {
        $placeholders = $this->listener->getSynonymPlaceholders('en');

        $this->assertIsArray($placeholders);
        // Curly braces for lowercase versions
        $this->assertSame('part', $placeholders['[part]']);
        $this->assertSame('parts', $placeholders['[[part]]']);
        // Square brackets for capitalized versions (with capital first letter in placeholder)
        $this->assertSame('Part', $placeholders['[Part]']);
        $this->assertSame('Parts', $placeholders['[[Part]]']);
    }

    /**
     * In worker mode, the translator is kept between requests.
     */
    public function testPlaceholdersFollowTheLocaleOfTheRequest(): void
    {
        $translator = self::getContainer()->get('translator.default');
        foreach (['de' => 'Kategorie', 'en' => 'Category', 'fr' => 'Catégorie'] as $locale => $expected) {
            $request = new Request();
            $request->setLocale($locale);
            ($this->listener)(new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST));

            $this->assertSame($expected, $translator->getGlobalParameters()['[Category]']);
        }
    }
}
