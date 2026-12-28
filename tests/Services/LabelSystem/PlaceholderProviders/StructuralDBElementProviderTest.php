<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Services\LabelSystem\PlaceholderProviders;

use App\Entity\Parts\StorageLocation;
use App\Services\LabelSystem\PlaceholderProviders\StructuralDBElementProvider;
use PHPUnit\Framework\TestCase;

final class StructuralDBElementProviderTest extends TestCase
{
    public function testComment(): void
    {
        $location = new StorageLocation();
        $location->setComment('**bold** R<5 & more');
        $provider = new StructuralDBElementProvider();

        self::assertSame('<strong>bold</strong> R&lt;5 &amp; more', $provider->replace('[[COMMENT]]', $location));
        self::assertSame('bold R&lt;5 &amp; more', $provider->replace('[[COMMENT_T]]', $location));
        self::assertSame('', $provider->replace('[[COMMENT]]', new StorageLocation()));
    }

    public function testParent(): void
    {
        $parent = new StorageLocation();
        $parent->setName('A & B');
        $location = new StorageLocation();
        $location->setName('Child');
        $location->setParent($parent);
        $provider = new StructuralDBElementProvider();

        self::assertSame('A &amp; B', $provider->replace('[[PARENT]]', $location));
        self::assertSame('', $provider->replace('[[PARENT]]', $parent));
        self::assertNull($provider->replace('[[UNKNOWN]]', $location));
    }
}
