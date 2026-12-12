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
use Ampache\Module\System\AmpError;
use Ampache\Module\System\Dba;
use Ampache\Module\System\InstallationHelper;
use Ampache\Module\System\Update\Exception\UpdateFailedException;
use Ampache\Module\System\Update\UpdaterInterface;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Mockery;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/** A table the server refused was skipped silently, the install failing later on the missing table (#3349) */
class InstallTablesDatabaseTest extends DatabaseTestCase
{
    private mixed $previousDic;

    public function testATableTheServerRefusesStopsTheInstallWithItsError(): void
    {
        // a foreign key on it keeps the dump from dropping the table
        Dba::write('CREATE TABLE `install_blocker` (`wanted` int(11) unsigned NOT NULL, FOREIGN KEY (`wanted`) REFERENCES `wanted` (`id`)) ENGINE=InnoDB');

        self::assertFalse($this->install());
        self::assertStringStartsWith('Unable to create the tables: SQLSTATE[23000]', AmpError::get('general'));
    }

    public function testEveryTableOfTheDumpIsCreated(): void
    {
        self::assertFalse($this->install());
        // the schema update runs once the tables exist, the test stops the install there
        self::assertSame('Unable to update the database schema from version 1', AmpError::get('general'));
    }

    protected function setUp(): void
    {
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(static fn(string $id): object => new NullLogger());

        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;
        AmpError::$errors  = [];
    }

    protected function tearDown(): void
    {
        Dba::write('DROP TABLE IF EXISTS `install_blocker`');
        $GLOBALS['dic']   = $this->previousDic;
        AmpError::$errors = [];
        Mockery::close();
    }

    private function install(): bool
    {
        $updater = Mockery::mock(UpdaterInterface::class);
        $updater->shouldReceive('update')->andThrow(new UpdateFailedException());

        $updateInfo = Mockery::mock(UpdateInfoRepositoryInterface::class);
        $updateInfo->shouldReceive('getValueByKey')->andReturn('1');

        return new InstallationHelper($updater, $updateInfo)->install_insert_db(null, null, false);
    }
}
