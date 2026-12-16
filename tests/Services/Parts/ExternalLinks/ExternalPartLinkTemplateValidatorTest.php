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

namespace App\Tests\Services\Parts\ExternalLinks;

use App\Services\Parts\ExternalLinks\ExternalPartLinkTemplateValidator;
use PHPUnit\Framework\TestCase;

final class ExternalPartLinkTemplateValidatorTest extends TestCase
{
    public function testValidTemplateWithAllowedPlaceholdersPasses(): void
    {
        self::assertNull(ExternalPartLinkTemplateValidator::validate('https://example.com/{mpn}/{manufacturer}/{ipn}/{name}'));
    }

    public function testTemplateWithThePartsOwnDataPlaceholdersPasses(): void
    {
        self::assertNull(ExternalPartLinkTemplateValidator::validate('https://example.com/{category}/{footprint}/{id}'));
    }

    public function testValidTemplateWithoutPlaceholdersPasses(): void
    {
        self::assertNull(ExternalPartLinkTemplateValidator::validate('https://example.com/static'));
    }

    public function testUnknownPlaceholderIsRejected(): void
    {
        self::assertSame('unknown_placeholder', ExternalPartLinkTemplateValidator::validate('https://example.com/{sku}'));
        self::assertSame('sku', ExternalPartLinkTemplateValidator::findUnknownPlaceholder('https://example.com/{sku}'));
    }

    public function testPlaceholderWithUnderscoreOrDigitIsRejected(): void
    {
        self::assertSame('unknown_placeholder', ExternalPartLinkTemplateValidator::validate('https://example.com/{part_id}'));
        self::assertSame('part_id', ExternalPartLinkTemplateValidator::findUnknownPlaceholder('https://example.com/{part_id}'));
        self::assertSame('mpn2', ExternalPartLinkTemplateValidator::findUnknownPlaceholder('https://example.com/{mpn2}'));
    }

    public function testHttpIsAccepted(): void
    {
        self::assertNull(ExternalPartLinkTemplateValidator::validate('http://example.com/{mpn}'));
    }

    public function testJavascriptSchemeIsRejected(): void
    {
        self::assertSame('invalid_template', ExternalPartLinkTemplateValidator::validate('javascript:alert(1)'));
    }

    public function testRelativeUrlIsRejected(): void
    {
        self::assertSame('invalid_template', ExternalPartLinkTemplateValidator::validate('/relative/{mpn}'));
    }

    public function testAnAdditionalSchemeIsOnlyAcceptedIfItIsAllowed(): void
    {
        $template = 'myerp:%3Citem%3E{ipn}%3Cshow%3E?client=main';

        self::assertSame('invalid_template', ExternalPartLinkTemplateValidator::validate($template));
        self::assertNull(ExternalPartLinkTemplateValidator::validate($template, additionalSchemes: ['myerp']));
        self::assertSame('invalid_template', ExternalPartLinkTemplateValidator::validate($template, additionalSchemes: ['myapp']));
    }

    public function testAdditionalSchemesAreCaseInsensitive(): void
    {
        self::assertTrue(ExternalPartLinkTemplateValidator::isAllowedUrl('MyErp:%3Citem%3E101109.100', ['myerp']));
    }

    public function testForbiddenSchemesAreRejectedEvenIfTheyAreListed(): void
    {
        foreach (['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,x', 'file:///etc/passwd', 'vbscript:x'] as $url) {
            self::assertFalse(ExternalPartLinkTemplateValidator::isAllowedUrl($url, ['javascript', 'data', 'file', 'vbscript']), $url);
        }
    }

    public function testUrlsWithWhitespaceOrControlCharactersAreRejected(): void
    {
        //Browsers would ignore these characters, so they could hide a forbidden scheme
        self::assertFalse(ExternalPartLinkTemplateValidator::isAllowedUrl("my\terp:x", ['myerp']));
        self::assertFalse(ExternalPartLinkTemplateValidator::isAllowedUrl("myerp:x y", ['myerp']));
        self::assertFalse(ExternalPartLinkTemplateValidator::isAllowedUrl("myerp:x\n", ['myerp']));
        self::assertFalse(ExternalPartLinkTemplateValidator::isAllowedUrl(" myerp:x", ['myerp']));
        self::assertFalse(ExternalPartLinkTemplateValidator::isAllowedUrl('myerp:', ['myerp']));
    }

    public function testParseUrlSchemes(): void
    {
        self::assertSame([], ExternalPartLinkTemplateValidator::parseUrlSchemes(null));
        self::assertSame([], ExternalPartLinkTemplateValidator::parseUrlSchemes(''));
        self::assertSame(['myerp', 'myapp'], ExternalPartLinkTemplateValidator::parseUrlSchemes(' MyErp , myapp,,myerp '));
        //Invalid, forbidden and the always allowed schemes are left out
        self::assertSame(['ms-word'], ExternalPartLinkTemplateValidator::parseUrlSchemes('javascript, 1abc, ms-word, https, data'));
    }

    public function testFindInvalidUrlSchemes(): void
    {
        self::assertSame([], ExternalPartLinkTemplateValidator::findInvalidUrlSchemes('myerp, myapp'));
        self::assertSame(['JavaScript', '1abc', 'a b'], ExternalPartLinkTemplateValidator::findInvalidUrlSchemes('myerp, JavaScript, 1abc, a b'));
    }
}
