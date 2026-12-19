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


namespace App\Tests\Controller\AdminPages;

use PHPUnit\Framework\Attributes\Group;
use App\Entity\ProjectSystem\Project;

#[Group('slow')]
#[Group('DB')]
final class ProjectController extends AbstractAdminController
{
    protected static string $base_path = '/en/project';
    protected static string $entity_class = Project::class;

    /**
     * The edit page must offer labeled links back to the project info page and its BOM.
     */
    public function testEditPageLinksToProjectInfo(): void
    {
        $client = static::createClient([], [
            'PHP_AUTH_USER' => 'admin',
            'PHP_AUTH_PW' => 'test',
        ]);

        $crawler = $client->request('GET', static::$base_path.'/1/edit');
        $this->assertResponseIsSuccessful();

        $links = $crawler->filter('a[href^="/en/project/1/info"]');
        $texts = $links->each(static fn ($link): string => trim($link->text()));
        $this->assertContains('View', $texts);
        $this->assertContains('BOM', $texts);
        $hrefs = $links->each(static fn ($link): string => (string) $link->attr('href'));
        $this->assertContains('/en/project/1/info#bom-tab-pane', $hrefs);
        //The view link must not show the last used tab (which might be the BOM) again
        $this->assertContains('/en/project/1/info#info-tab-pane', $hrefs);
        $this->assertNotContains('/en/project/1/info', $hrefs);
    }
}
