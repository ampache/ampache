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

namespace Ampache\Database;

use Ampache\DatabaseTestCase;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\System\Dba;
use Ampache\Module\System\Update\Migration\V8\Migration860005;
use Ampache\Repository\WantedRepository;
use Psr\Log\NullLogger;

/**
 * A wanted release keeps the MusicBrainz type it was listed with, and a row stored without one is given it later.
 */
class WantedReleaseTypeDatabaseTest extends DatabaseTestCase
{
    public function testATypeIsOnlyRecordedOnARowThatHasNone(): void
    {
        new Migration860005(new DbaDatabaseConnection())->migrate();
        self::insert('wanted', ['user' => 1, 'mbid' => 'untyped', 'name' => 'A', 'year' => 2001, 'date' => 1]);
        self::insert('wanted', ['user' => 1, 'mbid' => 'typed', 'name' => 'B', 'year' => 2002, 'date' => 1, 'release_type' => 'Single']);
        $repository = new WantedRepository(new DbaDatabaseConnection(), new NullLogger());

        $repository->setReleaseType('untyped', 'EP');
        $repository->setReleaseType('typed', 'EP');

        self::assertSame('EP', self::$pdo->query("SELECT `release_type` FROM `wanted` WHERE `mbid` = 'untyped'")->fetchColumn());
        self::assertSame('Single', self::$pdo->query("SELECT `release_type` FROM `wanted` WHERE `mbid` = 'typed'")->fetchColumn());
    }

    public function testTheMigrationAddsTheColumnAndCanRunAgain(): void
    {
        $migration = new Migration860005(new DbaDatabaseConnection());

        $migration->migrate();
        $migration->migrate();

        self::assertTrue(Dba::has_column('wanted', 'release_type'));
    }
}
