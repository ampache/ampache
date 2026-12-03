<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Module\System;

use Ampache\MockeryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class DbaGeneratedColumnsTest extends MockeryTestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function versions(): array
    {
        return [
            'mysql 8.4' => ['8.4.3', true],
            'mysql 5.7.6' => ['5.7.6-log', true],
            'mysql 5.7.5' => ['5.7.5', false],
            'mysql 5.6' => ['5.6.51', false],
            'mariadb 11' => ['11.8.6-MariaDB', true],
            'mariadb 10.2.1' => ['10.2.1-MariaDB-1:10.2.1+maria~jessie', true],
            'mariadb 10.1' => ['10.1.48-MariaDB', false],
            'mariadb with the replication prefix' => ['5.5.5-10.11.13-MariaDB-ubu2204', true],
            'old mariadb with the replication prefix' => ['5.5.5-10.1.48-MariaDB', false],
            'an unreadable version' => ['', false],
        ];
    }

    #[DataProvider('versions')]
    public function testTheServerVersionDecidesWhetherGeneratedColumnsExist(string $version, bool $expected): void
    {
        $this->assertSame($expected, Dba::version_supports_generated_columns($version));
    }
}
