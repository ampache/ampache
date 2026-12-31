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

namespace Ampache\Module\System\Update\Migration;

use Ahc\Cli\IO\Interactor;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\Exception\DatabaseException;
use Ampache\Module\System\Dba;
use ArrayIterator;
use Traversable;

abstract class AbstractMigration implements MigrationInterface
{
    /** @var list<non-empty-string> */
    protected array $changelog = [];

    /**
     * If the migration should trigger a warning, set to `true`
     */
    protected bool $warning = false;

    private DatabaseConnectionInterface $connection;
    private ?Interactor $interactor = null;

    public function __construct(
        DatabaseConnectionInterface $connection,
    ) {
        $this->connection = $connection;
    }

    /**
     * Returns a list of changelog-strings
     *
     * @return list<non-empty-string>
     */
    public function getChangelog(): array
    {
        return $this->changelog;
    }

    /**
     * Returns the sql-statements that restore the columns and indexes this migration adds when they are missing
     *
     * @return Traversable<string, string> Dictionary with the key being `column table.name` or `index table.name` and value the sql-statement
     */
    public function getSchemaMigrations(int $build): Traversable
    {
        return new ArrayIterator();
    }

    /**
     * Returns the sql-statements used for migrating the database tables
     *
     * @return Traversable<string, string> Dictionary with the key being the table name and value the sql-statements
     */
    public function getTableMigrations(
        string $collation,
        string $charset,
        string $engine,
        int $build,
    ): Traversable {
        return new ArrayIterator();
    }

    /**
     * Returns `true` if the migration should trigger a warning within the UI
     */
    public function hasWarning(): bool
    {
        return $this->warning;
    }

    /**
     * Sets the cli interactor instance
     */
    public function setInteractor(?Interactor $interactor): void
    {
        $this->interactor = $interactor;
    }

    /**
     * Removes a preference and every value held for it
     */
    protected function deletePreference(string $name): void
    {
        $this->updateDatabase('DELETE `user_preference` FROM `user_preference` INNER JOIN `preference` ON `preference`.`id` = `user_preference`.`preference` WHERE `preference`.`name` = ?;', [$name]);
        $this->updateDatabase('DELETE FROM `preference` WHERE `name` = ?;', [$name]);
    }

    /**
     * Adds a preference for the server and, unless it is a system one, for every user; an existing one is left alone
     */
    protected function insertPreference(
        string           $name,
        string           $description,
        float|int|string $default,
        int              $level,
        string           $type,
        string           $category,
        ?string          $subcategory = null,
    ): void {
        if (Dba::fetch_assoc(Dba::read('SELECT `id` FROM `preference` WHERE `name` = ?;', [$name]))) {
            return;
        }

        // old schemas misspell the category columns and do not name the user rows
        $columns = (Dba::has_column('preference', 'category')) ? '`category`, `subcategory`' : '`catagory`, `subcatagory`';
        $this->updateDatabase(
            "INSERT INTO `preference` (`name`, `description`, `value`, `level`, `type`, $columns) VALUES (?, ?, ?, ?, ?, ?, ?);",
            [$name, $description, $default, $level, $type, $category, ($subcategory === null) ? null : strtolower($subcategory)]
        );

        $named = Dba::has_column('user_preference', 'name');
        $into  = ($named) ? '`user`, `preference`, `value`, `name`' : '`user`, `preference`, `value`';
        $from  = ($named) ? '`id`, `value`, `name`' : '`id`, `value`';
        $this->updateDatabase("INSERT INTO `user_preference` ($into) SELECT -1, $from FROM `preference` WHERE `name` = ?;", [$name]);
        if ($category !== 'system') {
            $from = str_replace('`id`', '`preference`.`id`', $from);
            $this->updateDatabase("INSERT INTO `user_preference` ($into) SELECT `user`.`id`, $from FROM `user`, `preference` WHERE `preference`.`name` = ?;", [$name]);
        }
    }

    /**
     * Performs database migrations
     *
     * @param list<mixed> $params
     * @throws DatabaseException
     */
    protected function updateDatabase(string $sql, array $params = []): void
    {
        $this->interactor?->info(
            $sql . ' ' . json_encode($params),
            true
        );
        $this->connection->query($sql, $params, false, $this->interactor);
    }

    /**
     * Adds a preference afresh, replacing any row and user values of the same name
     */
    protected function updatePreferences(
        string           $name,
        string           $description,
        float|int|string $default,
        int              $level,
        string           $type,
        string           $category,
        ?string          $subcategory = null,
    ): void {
        $this->deletePreference($name);
        $this->insertPreference($name, $description, $default, $level, $type, $category, $subcategory);

        $this->interactor?->info(
            /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
            sprintf(T_('Updated: %s'), $name),
            true
        );
    }
}
