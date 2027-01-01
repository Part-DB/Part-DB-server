<?php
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

declare(strict_types=1);

namespace App\Tests\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

final class FormatMarkdownFilterTest extends KernelTestCase
{
    private function render(string $markdown): string
    {
        self::bootKernel();
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');
        return $twig->createTemplate('{{ text|format_markdown }}')->render(['text' => $markdown]);
    }

    public function testHtmlIsEscapedOnlyOnce(): void
    {
        //Escaped exactly once for the attribute, so that the browser decodes it to real <sup>
        $html = $this->render('x<sup>2</sup>');
        $this->assertStringContainsString('data-markdown="x&lt;sup&gt;2&lt;/sup&gt;"', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
    }

    public function testAttributeCannotBeBrokenOut(): void
    {
        $html = $this->render('"><img src=x onerror=alert(1)>');
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('data-markdown="&quot;&gt;&lt;img', $html);
    }
}
