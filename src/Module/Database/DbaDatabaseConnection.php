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

namespace Ampache\Module\Database;

use Ahc\Cli\IO\Interactor;
use Ampache\Module\Database\Exception\InsertIdInvalidException;
use Ampache\Module\Database\Exception\QueryFailedException;
use Ampache\Module\System\Dba;
use PDO;
use PDOStatement;

/**
 * Provides non-static access to the database
 *
 * @see Dba
 */
final class DbaDatabaseConnection implements DatabaseConnectionInterface
{
    private const int DELETE_CHUNK = 500;

    /**
     * Deletes the rows a plain read names first, a slice of keys per DELETE, so each DELETE locks only those rows
     *
     * @param string $select reads integer keys in its first column
     * @param string $delete ends with `IN`, the keys are appended to it
     * @param list<mixed> $params
     *
     * @throws QueryFailedException
     */
    public function deleteReadKeys(
        string $select,
        string $delete,
        array $params = [],
    ): void {
        $keys = array_map(intval(...), $this->query($select, $params)->fetchAll(PDO::FETCH_COLUMN));
        foreach (array_chunk($keys, self::DELETE_CHUNK) as $chunk) {
            $this->query($delete . ' (' . implode(',', $chunk) . ');');
        }
    }

    /**
     * Fetches a single column from the query result
     *
     * Useful e.g. for counting-queries
     *
     * @param list<mixed> $params
     * @throws QueryFailedException
     */
    public function fetchOne(
        string $sql,
        array $params = [],
    ): mixed {
        return $this->query($sql, $params)->fetchColumn();
    }

    /**
     * Fetches a single whole row and returns it as an associative array
     *
     * @param list<mixed> $params
     * @return false|array<string, mixed> Will return `false` if row is empty
     * @throws QueryFailedException
     */
    public function fetchRow(
        string $sql,
        array $params = [],
    ): array|bool {
        return $this->query($sql, $params)->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Returns the most recent inserted id
     *
     * @return non-negative-int
     * @throws InsertIdInvalidException
     */
    public function getLastInsertedId(): int
    {
        // we assume insertion succeed (errors would throw exceptions), so simply cast it
        $result = (int) Dba::insert_id();

        if ($result <= 0) {
            throw new InsertIdInvalidException();
        }

        return $result;
    }

    /**
     * Executes the provided sql query
     *
     * If the query fails, a DatabaseException will be thrown
     *
     * @param list<mixed> $params
     *
     * @throws QueryFailedException
     */
    public function query(
        string $sql,
        array $params = [],
        bool $silent = false,
        ?Interactor $interactor = null,
    ): PDOStatement {
        $result = Dba::query($sql, $params, $silent, $interactor);

        if (!$result instanceof PDOStatement) {
            if (!$silent) {
                $interactor?->error(
                    'ERROR_query ' . $sql . ' ' . print_r($params, true),
                    true
                );
            }

            // the SQL and the driver error travel with the exception, so a failing query names itself in the
            // stack trace instead of pointing here with nothing
            throw new QueryFailedException(trim(Dba::error() . ' ' . $sql));
        }

        return $result;
    }
}
