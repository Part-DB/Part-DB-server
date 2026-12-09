<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2020 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Services;

use App\Entity\Attachments\PartAttachment;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\AbstractNamedDBElement;
use App\Entity\InfoProviderSystem\BulkInfoProviderImportJob;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Exceptions\EntityNotSupportedException;
use App\Services\ElementTypeNameGenerator;
use App\Services\ElementTypes;
use App\Services\Formatters\AmountFormatter;
use App\Settings\SynonymSettings;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ElementTypeNameGeneratorTest extends WebTestCase
{
    protected ElementTypeNameGenerator $service;
    private SynonymSettings $synonymSettings;

    protected function setUp(): void
    {
        //Get an service instance.
        $this->service = self::getContainer()->get(ElementTypeNameGenerator::class);
        $this->synonymSettings = self::getContainer()->get(SynonymSettings::class);
    }

    protected function tearDown(): void
    {
        //Clean up synonym settings
        $this->synonymSettings->typeSynonyms = [];
    }

    public function testEveryElementTypeHasLabelTranslations(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $this->assertInstanceOf(TranslatorBagInterface::class, $translator);
        $catalogue = $translator->getCatalogue('en');

        foreach (ElementTypes::cases() as $type) {
            $this->assertTrue($catalogue->has($type->getDefaultLabelKey()), $type->getDefaultLabelKey());
            $this->assertTrue($catalogue->has($type->getDefaultPluralLabelKey()), $type->getDefaultPluralLabelKey());
        }
    }

    public function testGetLocalizedTypeNameCombination(): void
    {
        //We only test in english
        $this->assertSame('Part', $this->service->getLocalizedTypeLabel(new Part()));
        $this->assertSame('Category', $this->service->getLocalizedTypeLabel(new Category()));
        $this->assertSame('Bulk info provider import', $this->service->getLocalizedTypeLabel(new BulkInfoProviderImportJob()));

        //Test inheritance
        $this->assertSame('Attachment', $this->service->getLocalizedTypeLabel(new PartAttachment()));

        //Test for class name
        $this->assertSame('Part', $this->service->getLocalizedTypeLabel(Part::class));
        $this->assertSame('Bulk info provider import', $this->service->getLocalizedTypeLabel(BulkInfoProviderImportJob::class));

        //Test exception for unknpwn type
        $this->expectException(EntityNotSupportedException::class);
        $this->service->getLocalizedTypeLabel(new class () extends AbstractDBElement {
        });
    }

    public function testGetTypeNameCombination(): void
    {
        $part = new Part();
        $part->setName('Test<Part');
        //When the text version is used, dont escape the name
        $this->assertSame('Part: Test<Part', $this->service->getTypeNameCombination($part, false));

        $this->assertSame('<i>Part:</i> Test&lt;Part', $this->service->getTypeNameCombination($part, true));

        //Test exception
        $this->expectException(EntityNotSupportedException::class);
        $this->service->getTypeNameCombination(new class () extends AbstractNamedDBElement {
            public function getIDString(): string
            {
                return 'Stub';
            }
        });
    }

    public function testTypeLabel(): void
    {
        //If no synonym is defined, the default label should be used
        $this->assertSame('Part', $this->service->typeLabel(Part::class));
        $this->assertSame('Part', $this->service->typeLabel(new Part()));
        $this->assertSame('Part', $this->service->typeLabel(ElementTypes::PART));
        $this->assertSame('Part', $this->service->typeLabel('part'));

        //Define a synonym for parts in english
        $this->synonymSettings->setSynonymForType(ElementTypes::PART, 'en', 'Singular', 'Plurals');
        $this->assertSame('Singular', $this->service->typeLabel(Part::class));
    }

    public function testTypeLabelPlural(): void
    {
        //If no synonym is defined, the default label should be used
        $this->assertSame('Parts', $this->service->typeLabelPlural(Part::class));
        $this->assertSame('Parts', $this->service->typeLabelPlural(new Part()));
        $this->assertSame('Parts', $this->service->typeLabelPlural(ElementTypes::PART));
        $this->assertSame('Parts', $this->service->typeLabelPlural('part'));

        //Define a synonym for parts in english
        $this->synonymSettings->setSynonymForType(ElementTypes::PART, 'en', 'Singular', 'Plurals');
        $this->assertSame('Plurals', $this->service->typeLabelPlural(Part::class));
    }
}
