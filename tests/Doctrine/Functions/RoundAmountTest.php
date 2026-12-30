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

namespace App\Tests\Doctrine\Functions;

use App\Doctrine\Functions\RoundAmount;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class RoundAmountTest extends AbstractDoctrineFunctionTestCase
{
    public static function platformProvider(): iterable
    {
        yield [new SQLitePlatform(), 'ROUND(amount, 10)'];
        yield [new MySQLPlatform(), 'ROUND(amount, 10)'];
        //PostgreSQL has no ROUND(double precision, integer)
        yield [new PostgreSQLPlatform(), 'ROUND(CAST(amount AS NUMERIC), 10)'];
    }

    #[DataProvider('platformProvider')]
    public function testGetSql(AbstractPlatform $platform, string $expected): void
    {
        $function = new RoundAmount('ROUND_AMOUNT');
        $this->setObjectProperty($function, 'amount', $this->createNode('amount'));

        $this->assertSame($expected, $function->getSql($this->createSqlWalker($platform)));
    }
}
