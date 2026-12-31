<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Services\LogSystem;

use App\Services\LogSystem\EventCommentHelper;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EventCommentHelperTest extends WebTestCase
{
    /**
     * @var EventCommentHelper
     */
    protected $service;

    protected function setUp(): void
    {
        //Get a service instance.
        self::bootKernel();
        $this->service = self::getContainer()->get(EventCommentHelper::class);
    }

    public function testInitialState(): void
    {
        $this->assertNull($this->service->getMessage());
        $this->assertFalse($this->service->isMessageSet());
    }

    public function testClearMessage(): void
    {
        $this->service->setMessage('Test');
        $this->assertTrue($this->service->isMessageSet());
        $this->service->clearMessage();
        $this->assertFalse($this->service->isMessageSet());
    }

    public function testGetSetMessage(): void
    {
        $this->service->setMessage('Test');
        $this->assertSame('Test', $this->service->getMessage());
    }

    public function testIsMessageSet(): void
    {
        $this->service->setMessage('Test');
        $this->assertTrue($this->service->isMessageSet());
        $this->service->clearMessage();
        $this->assertFalse($this->service->isMessageSet());
    }

    public function testEmptyStringTreatedAsNotSet(): void
    {
        // Empty string is falsy in PHP, so setMessage('') stores null internally
        $this->service->setMessage('');
        $this->assertFalse($this->service->isMessageSet());
        $this->assertNull($this->service->getMessage());
    }

    public function testSetMessageNullClearsMessage(): void
    {
        $this->service->setMessage('Hello');
        $this->service->setMessage(null);
        $this->assertFalse($this->service->isMessageSet());
        $this->assertNull($this->service->getMessage());
    }

    public function testLongMessageIsTruncated(): void
    {
        // MAX_MESSAGE_LENGTH is 255; a longer string should be truncated with '...' suffix
        $long = str_repeat('a', 300);
        $this->service->setMessage($long);

        $stored = $this->service->getMessage();
        $this->assertNotNull($stored);
        $this->assertLessThanOrEqual(255, mb_strlen($stored));
        $this->assertStringEndsWith('...', $stored);
    }

    public function testReset(): void
    {
        $this->service->setMessage('Test');
        $this->service->reset();
        $this->assertFalse($this->service->isMessageSet());
    }
}
