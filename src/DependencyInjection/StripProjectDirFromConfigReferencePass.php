<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2027 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\DependencyInjection;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Symfony dumps the default values of all bundle configurations into config/reference.php and config/schema.json.
 * Some bundles (like the captcha bundle) use absolute paths as defaults, which differ between installations and cause
 * needless diffs in these committed files. This pass replaces the project directory in them with a placeholder.
 * It must run after the passes of Symfony which dump these files.
 */
#[Exclude]
final class StripProjectDirFromConfigReferencePass implements CompilerPassInterface
{
    private const FILES = ['reference.php', 'schema.json'];

    public function process(ContainerBuilder $container): void
    {
        //The files are only dumped in debug mode
        if (!$container->getParameter('kernel.debug')) {
            return;
        }

        $projectDir = $container->getParameter('kernel.project_dir');

        foreach (self::FILES as $filename) {
            $file = $projectDir.'/config/'.$filename;
            if (!is_file($file) || !is_writable($file)) {
                continue;
            }

            $content = file_get_contents($file);
            $stripped = str_replace($projectDir.'/', '%kernel.project_dir%/', $content);

            if ($stripped !== $content) {
                file_put_contents($file, $stripped);
            }
        }
    }
}
