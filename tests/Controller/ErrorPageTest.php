<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

#[Group("slow")]
#[Group("DB")]
final class ErrorPageTest extends WebTestCase
{
    public function testInlineScriptIsAllowedByCSP(): void
    {
        //Our error pages are only shown if debug mode is disabled
        $client = static::createClient(['debug' => false]);
        $crawler = $client->request('GET', '/en/this-page-does-not-exist');

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        //Error pages must be self-contained, and inline event handlers would be blocked by the CSP
        $this->assertCount(0, $crawler->filter('script[src], link[rel="stylesheet"], [onclick]'));

        $script = $crawler->filter('script');
        $this->assertCount(1, $script);
        $nonce = (string) $script->attr('nonce');
        $this->assertNotSame('', $nonce);
        $this->assertStringContainsString("'nonce-".$nonce."'",
            (string) $client->getResponse()->headers->get('Content-Security-Policy'));

        //The link must be hidden, unless the script is able to run
        $this->assertCount(1, $crawler->filter('#go-back[hidden] a'));
    }
}
