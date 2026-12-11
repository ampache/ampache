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
use Ampache\Module\System\Update\Migration\MigrationInterface;
use Ampache\Module\System\Update\Versions;
use ReflectionClass;

/**
 * Every column and index a migration declares can be dropped and restored from its own statement.
 */
class SchemaRestoreDatabaseTest extends DatabaseTestCase
{
    public function testEveryDeclaredColumnAndIndexIsRestorable(): void
    {
        $declared   = 0;
        $failures   = [];

        foreach (Versions::getAllMigrations() as $migrationClass) {
            if (!str_contains($migrationClass, '\\V8\\')) {
                continue;
            }

            foreach ($this->migration($migrationClass)->getSchemaMigrations(PHP_INT_MAX) as $name => $sql) {
                [$kind, $target]  = explode(' ', $name, 2);
                [$table, $object] = explode('.', $target);
                ++$declared;

                try {
                    if ($this->exists($kind, $table, $object)) {
                        self::$pdo->exec(($kind === 'index')
                            ? sprintf('ALTER TABLE `%s` DROP KEY `%s`', $table, $object)
                            : sprintf('ALTER TABLE `%s` DROP COLUMN `%s`', $table, $object));
                    }

                    self::$pdo->exec($sql);
                    if (!$this->exists($kind, $table, $object)) {
                        $failures[] = $name . ' was not restored';
                    }
                } catch (\Throwable $error) {
                    $failures[] = $name . ': ' . $error->getMessage();
                }
            }
        }

        $this->assertGreaterThan(20, $declared);
        $this->assertSame([], $failures);
    }

    private function exists(string $kind, string $table, string $object): bool
    {
        $sql = ($kind === 'index')
            ? 'SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `INDEX_NAME` = ? LIMIT 1'
            : 'SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ? LIMIT 1';
        $stmt = self::$pdo->prepare($sql);
        $stmt->execute([$table, $object]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param class-string<MigrationInterface> $class
     */
    private function migration(string $class): MigrationInterface
    {
        $arguments = [];
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            /** @var class-string $type */
            $type        = (string) $parameter->getType();
            $arguments[] = $this->createMock($type);
        }

        return new $class(...$arguments);
    }
}
