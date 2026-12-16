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

namespace Ampache;

use Ampache\Config\AmpConfig;
use Ampache\Module\System\Dba;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real MariaDB/MySQL built from resources/sql/ampache.sql; skipped unless AMPACHE_TEST_DB_HOST is set.
 * See CONTRIBUTING.md for the variables.
 */
#[Group('database')]
abstract class DatabaseTestCase extends TestCase
{
    protected static PDO $pdo;
    private static ?string $database = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('AMPACHE_TEST_DB_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('AMPACHE_TEST_DB_HOST is not set');
        }

        $port     = (string) (getenv('AMPACHE_TEST_DB_PORT') ?: '3306');
        $user     = (string) (getenv('AMPACHE_TEST_DB_USER') ?: 'root');
        $password = (string) (getenv('AMPACHE_TEST_DB_PASSWORD') ?: '');

        self::$pdo = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port), $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // fixtures only set the columns a test cares about
        self::$pdo->exec("SET SESSION sql_mode = ''");

        // php runs as pid 1 in every container, so two suites at once would share and drop one database
        self::$database = 'ampache_phpunit_' . getmypid() . '_' . uniqid();
        self::$pdo->exec(sprintf('DROP DATABASE IF EXISTS `%1$s`; CREATE DATABASE `%1$s` CHARACTER SET utf8mb4; USE `%1$s`', self::$database));
        self::$pdo->exec((string) file_get_contents(__DIR__ . '/../resources/sql/ampache.sql'));

        // the dump predates the tables later migrations create, so the ones the code now writes to are added here
        self::$pdo->exec('CREATE TABLE IF NOT EXISTS `rating_average` (`object_type` varchar(32) NOT NULL, `object_id` int(11) UNSIGNED NOT NULL, `average` decimal(4,2) NOT NULL DEFAULT 0, `latest` int(11) UNSIGNED NOT NULL DEFAULT 0, `voters` int(11) UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (`object_type`, `object_id`))');

        self::$pdo->exec('CREATE TABLE IF NOT EXISTS `user_playlist_queue` (`id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT, `user` int(11) NOT NULL, `client` varchar(255) NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `user_playlist_queue_user_client_IDX` (`user`, `client`))');

        self::$pdo->exec('ALTER TABLE `object_count` ADD KEY `object_count_user_date_IDX` (`user`, `count_type`, `object_type`, `date`, `object_id`)');

        AmpConfig::set_by_array([
            'database_hostname' => $host,
            'database_port' => $port,
            'database_username' => $user,
            'database_password' => $password,
            'database_name' => self::$database,
        ], true);
        // a connection from an earlier class would point at a dropped database
        Dba::disconnect(self::$database);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$database !== null) {
            Dba::disconnect(self::$database);
            self::$pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', self::$database));
            self::$database = null;
        }
    }

    /**
     * @param array<string, scalar|null> $values
     */
    protected static function insert(string $table, array $values): int
    {
        $stmt = self::$pdo->prepare(sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', array_keys($values)),
            implode(', ', array_fill(0, count($values), '?'))
        ));
        $stmt->execute(array_values($values));

        return (int) self::$pdo->lastInsertId();
    }
}
