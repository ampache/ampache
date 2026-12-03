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
 */

namespace Ampache\Module\System\Update;

use Ahc\Cli\IO\Interactor;
use Ampache\Module\System\Update\Exception\UpdateException;
use Ampache\Module\System\Update\Exception\UpdateFailedException;
use Ampache\Module\System\Update\Migration\MigrationInterface;
use Generator;
use Iterator;

interface UpdaterInterface
{
    /**
     * Checks for columns and indexes a migration added that are missing, and restores them when asked
     *
     * @param bool $migrate Set to `true` if the system should try to add the missing columns and indexes
     * @param int $build Current Ampache database build number
     * @return Iterator<string> The `column table.name` or `index table.name` of each missing item
     *
     * @throws UpdateFailedException
     */
    public function checkSchema(bool $migrate = false, int $build = 0): Iterator;

    /**
     * Checks for missing database tables
     *
     * @param bool $migrate Set to `true` if the system should try to create the missing tables
     * @param int $build Current Ampache database build number
     * @return Iterator<string> The names of the missing database tables
     *
     * @throws UpdateFailedException
     */
    public function checkTables(bool $migrate = false, int $build = 0): Iterator;

    /**
     * This yields a list of the needed updates to the database
     *
     * @return Generator<array{
     *     versionFormatted: string,
     *     version: int,
     *     migration: MigrationInterface
     * }>
     */
    public function getPendingUpdates(): Iterator;

    /**
     * Checks to see if the database db_version is higher than the code db_version
     */
    public function hasOverUpdated(): bool;

    /**
     * Checks to see if we need to update Ampache at all.
     */
    public function hasPendingUpdates(): bool;

    /**
     * Rollback the database to the required version
     *
     * @throws UpdateFailedException
     */
    public function rollback(
        ?Interactor $interactor = null,
    ): void;

    /**
     * Performs update migrations
     *
     * @throws UpdateException
     */
    public function update(
        ?Interactor $interactor = null,
    ): void;
}
