<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Entity;

use App\Entity\Parts\InfoProviderReference;
use App\Entity\Parts\Part;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class PartDataValidationTest extends KernelTestCase
{
    /**
     * @return string[] The property paths of all violations
     */
    private function violationPaths(object $object): array
    {
        $paths = [];
        foreach (self::getContainer()->get(ValidatorInterface::class)->validate($object) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    public static function providerUrlProvider(): \Generator
    {
        yield 'https' => ['https://example.com/part', true];
        yield 'http' => ['http://example.com/part', true];
        yield 'without scheme' => ['example.com/part', true];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'obfuscated javascript' => [" JaVa\tScript:alert(1)", false];
        yield 'data' => ['data:text/html,<script>alert(1)</script>', false];
    }

    #[DataProvider('providerUrlProvider')]
    public function testProviderUrlScheme(string $url, bool $valid): void
    {
        $part = (new Part())->setName('Test');
        $part->setProviderReference(InfoProviderReference::providerReference('test', '1', $url));

        $this->assertSame($valid, !in_array('providerReference.provider_url', $this->violationPaths($part), true));
    }
}
