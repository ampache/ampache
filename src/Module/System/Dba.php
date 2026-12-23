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

use Ahc\Cli\IO\Interactor;
use Ampache\Config\AmpConfig;
use PDO;
use PDOException;
use PDOStatement;

/**
 * This is the database abstraction class
 * It duplicates the functionality of mysql_???
 * with a few exceptions, the row and assoc will always
 * return an array, simplifying checking on the far end
 * it will also auto-connect as needed, and has a default
 * database simplifying queries in most cases.
 */
class Dba
{
    /** @var array<string, int> $stats  */
    public static array $stats = ['query' => 0];

    private static string $_error = '';
    private static string $_sql;

    /**
     * affected_rows
     *
     * This emulates the mysql_affected_rows function
     */
    public static function affected_rows(?PDOStatement $resource): int
    {
        if ($resource instanceof PDOStatement) {
            $result = $resource->rowCount();
            if ($result) {
                return $result;
            }
        }

        return 0;
    }

    /**
     * check_database
     *
     * Make sure that we can connect to the database
     */
    public static function check_database(): bool
    {
        $dbh = self::_connect();

        if (!$dbh instanceof PDO || self::_has_error($dbh)) {
            if ($dbh instanceof PDO) {
                self::$_error = (string) json_encode($dbh->errorInfo());
            }

            return false;
        }

        return true;
    }

    /**
     * check_database_inserted
     *
     * Checks to make sure that you have inserted the database
     * and that the user you are using has access to it.
     */
    public static function check_database_inserted(): bool
    {
        $check = [
            ['table' => 'album', 'action' => 'describe', 'count' => 1],
            ['table' => 'artist', 'action' => 'describe', 'count' => 1],
            ['table' => 'session', 'action' => 'describe', 'count' => 1],
            ['table' => 'song', 'action' => 'describe', 'count' => 1],
            ['table' => 'preference', 'action' => 'count', 'count' => 100],
            ['table' => 'user_preference', 'action' => 'count', 'count' => 100],
            ['table' => 'update_info', 'action' => 'count', 'count' => 1],
        ];

        foreach ($check as $item) {
            if ($item['action'] === 'describe') {
                $sql        = "DESCRIBE `" . $item['table'] . "`";
                $db_results = self::read($sql);

                if (!$db_results instanceof PDOStatement) {
                    return false;
                }

                // Make sure the table is there
                if (self::num_rows($db_results) < $item['count']) {
                    return false;
                }
            } elseif ($item['action'] === 'count') {
                $sql        = "SELECT COUNT(*) FROM `" . $item['table'] . "`";
                $db_results = self::read($sql);

                if (!$db_results instanceof PDOStatement) {
                    return false;
                }

                $row = self::fetch_row($db_results);
                if ((int) $row[0] < $item['count']) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * check_length
     * Truncate strings for the database that are longer than the limits
     */
    public static function check_length(string $value, int $length): string
    {
        $result = substr($value, 0, $length);
        if ($result === '' || $result === '0') {
            return $value;
        }

        return $result;
    }

    /**
     * dbh
     *
     * This is called by the class to return the database handle
     * for the specified database, if none is found it connects
     */
    public static function dbh(): ?PDO
    {
        $database = AmpConfig::get('database_name');
        if ($database == '') {
            return null;
        }

        // Assign the Handle name that we are going to store
        $handle = sprintf('dbh_%s', $database);

        /** * @var null|PDO $connection */
        $dbh = AmpConfig::get($handle);

        if ($dbh === null) {
            $dbh = self::_connect();
            if (!self::_setup_dbh($dbh, $database)) {
                return null;
            }

            AmpConfig::set($handle, $dbh, true);
        }

        return $dbh;
    }

    /**
     * disconnect
     *
     * This nukes the dbh connection, this isn't used very often...
     */
    public static function disconnect(?string $database = ''): bool
    {
        if (!$database) {
            $database = AmpConfig::get('database_name');
        }

        $handle = 'dbh_' . $database;

        // Nuke it
        debug_event(self::class, 'Database disconnection.', 6);
        AmpConfig::set($handle, null, true);

        return true;
    }

    /**
     * error
     * this returns the error of the db
     */
    public static function error(): string
    {
        return self::$_error;
    }

    /**
     * escape
     *
     * This runs an escape on a variable so that it can be safely inserted
     * into the sql
     */
    public static function escape(mixed $var): ?string
    {
        $dbh = self::dbh();
        if (!$dbh instanceof PDO) {
            debug_event(self::class, 'Wrong dbh.', 1);

            return '';
        }

        if ($var === null) {
            return '';
        }

        $out_var = $dbh->quote((string) $var);

        // This is slightly less ugly than it was, but still ugly
        return substr($out_var, 1, -1);
    }

    /**
     * fetch_assoc
     *
     * This emulates the mysql_fetch_assoc.
     * We force it to always return an array, albeit an empty one
     * The optional finish parameter affects whether we automatically clean
     * up the result set after the last row is read.
     * @return array<string, mixed>
     */
    public static function fetch_assoc(?PDOStatement $resource, bool $finish = true): array
    {
        if (!$resource instanceof PDOStatement) {
            return [];
        }

        $result = $resource->fetch(PDO::FETCH_ASSOC);

        if (!$result) {
            if ($finish) {
                self::finish($resource);
            }

            return [];
        }

        return $result;
    }

    /**
     * fetch_row
     *
     * This emulates the mysql_fetch_row
     * we force it to always return an array, albeit an empty one
     * The optional finish parameter affects whether we automatically clean
     * up the result set after the last row is read.
     * @return array<int, mixed>
     */
    public static function fetch_row(?PDOStatement $resource, bool $finish = true): array
    {
        if (!$resource instanceof PDOStatement) {
            return [];
        }

        $result = $resource->fetch(PDO::FETCH_NUM);

        if (!$result) {
            if ($finish) {
                self::finish($resource);
            }

            return [];
        }

        return $result;
    }

    /**
     * finish
     *
     * This closes a result handle and clears the memory associated with it
     */
    public static function finish(?PDOStatement $resource): void
    {
        $resource?->closeCursor();
    }

    /**
     * has_column
     *
     * Whether a column exists on a table of the current database.
     */
    public static function has_column(string $table, string $column): bool
    {
        $db_results = self::read(
            'SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?;',
            [$table, $column]
        );

        return self::fetch_assoc($db_results) !== [];
    }

    /**
     * has_index
     *
     * Whether an index exists on a table of the current database.
     */
    public static function has_index(string $table, string $index): bool
    {
        $db_results = self::read(
            'SELECT `INDEX_NAME` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `INDEX_NAME` = ?;',
            [$table, $index]
        );

        return self::fetch_assoc($db_results) !== [];
    }

    /**
     * insert_id
     */
    public static function insert_id(): false|string
    {
        $dbh = self::dbh();
        if ($dbh instanceof PDO) {
            return $dbh->lastInsertId();
        }

        return false;
    }

    /**
     * num_rows
     *
     * This emulates the mysql_num_rows function which is really
     * just a count of rows returned by our select statement, this
     * doesn't work for updates or inserts.
     */
    public static function num_rows(?PDOStatement $resource): int
    {
        if ($resource instanceof PDOStatement) {
            $result = $resource->rowCount();
            if ($result) {
                return $result;
            }
        }

        return 0;
    }

    /**
     * optimize_tables
     *
     * This runs an optimize on the tables and updates the stats to improve join speed.
     * This can be slow, but is a good idea to do from time to time.
     * We do it in case the dba isn't doing it... which we're going to assume they aren't.
     */
    public static function optimize_tables(): void
    {
        $sql        = "SHOW TABLES";
        $db_results = self::read($sql);

        while ($row = self::fetch_row($db_results)) {
            debug_event(self::class, 'optimize_tables ' . $row[0], 5);
            $sql = "OPTIMIZE TABLE `" . $row[0] . "`;";
            self::write($sql);

            $sql = "ANALYZE TABLE `" . $row[0] . "`;";
            self::write($sql);
        }
    }

    /**
     * query
     * @param array<int|string, mixed> $params
     */
    public static function query(string $sql, array $params = [], bool $silent = false, ?Interactor $interactor = null): ?PDOStatement
    {
        // json_encode throws errors about UTF-8 cleanliness, which we don't care about here.
        //debug_event(self::class, $sql . ' ' . json_encode($params), 5);
        if (in_array(trim($sql), ['', '0'], true)) {
            return null;
        }

        // Be aggressive, be strong, be dumb
        $tries = 0;
        do {
            $stmt = self::_query($sql, $params, $silent);
        } while (!$stmt && $tries++ < 3);

        if (!$stmt instanceof PDOStatement) {
            $interactor?->error(
                self::error(),
                true
            );
        }

        return $stmt ?: null;
    }

    /**
     * read
     * @param array<int|string, mixed> $params
     */
    public static function read(string $sql, array $params = [], bool $silent = false): ?PDOStatement
    {
        return self::query($sql, $params, $silent) ?: null;
    }

    /**
     * show_profile
     *
     * This function is used for debug, helps with profiling
     */
    public static function show_profile(): void
    {
        if (AmpConfig::get('sql_profiling')) {
            print '<br/>Profiling data: <br/>';
            $res = self::read('SHOW PROFILES');
            print '<table>';
            while ($row = self::fetch_row($res)) {
                print '<tr><td>' . implode('</td><td>', array_map(static fn(mixed $value): string => scrub_out((string) $value), $row)) . '</td></tr>';
            }

            print '</table>';
        }
    }

    /**
     * supports_generated_columns
     *
     * Whether the server can add a stored generated column: MySQL 5.7.6 and later, MariaDB 10.2.1 and later.
     */
    public static function supports_generated_columns(): bool
    {
        $db_results = self::read('SELECT VERSION() AS `version`;');
        $row        = self::fetch_assoc($db_results);

        return self::version_supports_generated_columns((string) ($row['version'] ?? ''));
    }

    /**
     * translate_to_mysqlcharset
     *
     * This translates the specified charset to a mysql charset.
     * @return array{charset: string, collation: string}
     */
    public static function translate_to_mysqlcharset(?string $charset): array
    {
        // Translate real charset names into fancy MySQL land names
        switch (strtoupper((string) $charset)) {
            case 'CP1250':
            case 'WINDOWS-1250':
                $target_charset   = AmpConfig::get('database_charset', 'cp1250');
                $target_collation = AmpConfig::get('database_collation', 'cp1250_general_ci');
                break;
            case 'ISO-8859':
            case 'ISO-8859-2':
                $target_charset   = AmpConfig::get('database_charset', 'latin2');
                $target_collation = AmpConfig::get('database_collation', 'latin2_general_ci');
                break;
            case 'ISO-8859-1':
            case 'CP1252':
            case 'WINDOWS-1252':
                $target_charset   = AmpConfig::get('database_charset', 'latin1');
                $target_collation = AmpConfig::get('database_collation', 'latin1_general_ci');
                break;
            case 'EUC-KR':
                $target_charset   = AmpConfig::get('database_charset', 'euckr');
                $target_collation = AmpConfig::get('database_collation', 'euckr_korean_ci');
                break;
            case 'CP932':
                $target_charset   = AmpConfig::get('database_charset', 'sjis');
                $target_collation = AmpConfig::get('database_collation', 'sjis_japanese_ci');
                break;
            case 'KOI8-U':
                $target_charset   = AmpConfig::get('database_charset', 'koi8u');
                $target_collation = AmpConfig::get('database_collation', 'koi8u_general_ci');
                break;
            case 'KOI8-R':
                $target_charset   = AmpConfig::get('database_charset', 'koi8r');
                $target_collation = AmpConfig::get('database_collation', 'koi8r_general_ci');
                break;
            case 'UTF-8':
            default:
                $target_charset   = AmpConfig::get('database_charset', 'utf8mb4');
                $target_collation = AmpConfig::get('database_collation', 'utf8mb4_unicode_ci');
                break;
        }

        return [
            'charset' => $target_charset,
            'collation' => $target_collation,
        ];
    }

    /**
     * version_supports_generated_columns
     *
     * Reads a `VERSION()` string, which MariaDB can prefix with a replication-compatible `5.5.5-`.
     */
    public static function version_supports_generated_columns(string $version): bool
    {
        $mariadb = stripos($version, 'mariadb') !== false;
        $version = (string) preg_replace('/^5\.5\.5-/', '', $version);
        if (preg_match('/\d+\.\d+\.\d+/', $version, $match) !== 1) {
            return false;
        }

        return version_compare($match[0], $mariadb ? '10.2.1' : '5.7.6', '>=');
    }

    /**
     * write
     * @param array<int|string, mixed> $params
     */
    public static function write(string $sql, array $params = [], bool $silent = false): ?PDOStatement
    {
        return self::query($sql, $params, $silent);
    }

    /**
     * _connect
     *
     * This connects to the database, used by the DBH function
     */
    private static function _connect(): ?PDO
    {
        $username = AmpConfig::get('database_username');
        $hostname = AmpConfig::get('database_hostname', '');
        $password = AmpConfig::get('database_password');
        $port     = AmpConfig::get('database_port');

        if ($hostname === '') {
            return null;
        }

        // Build the data source name
        $dsn = (str_starts_with((string) $hostname, '/')) ? 'mysql:unix_socket=' . $hostname : 'mysql:host=' . $hostname;

        if ($port) {
            $dsn .= ';port=' . (int) ($port);
        }

        // PDO::quote() and the emulated prepares escape with the charset the dsn names; the later `SET NAMES` never
        // reaches them, so a connection charset whose trail bytes include 0x5c would let an escaped quote break out.
        $charset  = (string) self::translate_to_mysqlcharset(AmpConfig::get('site_charset', 'UTF-8'))['charset'];
        $base_dsn = $dsn;
        $dsn .= (preg_match('/^[a-zA-Z0-9_]+$/', $charset) === 1) ? ';charset=' . $charset : '';

        try {
            debug_event(self::class, 'Database connection...', 5);
            $dbh = new PDO($dsn, $username, $password);
        } catch (PDOException $pdoException) {
            // A charset valid for `SET NAMES` is not always valid in a dsn (utf8mb3, ucs2, utf16). Retry without it
            // rather than break a working install; credentials come from config, so the extra attempt is harmless.
            if ($dsn !== $base_dsn) {
                try {
                    return self::_prepare(new PDO($base_dsn, $username, $password));
                } catch (PDOException) {
                }
            }

            self::$_error = $pdoException->getMessage();
            debug_event(self::class, 'Connection failed: ' . $pdoException->getMessage(), 1);

            return null;
        }

        return self::_prepare($dbh);
    }

    /**
     * Whether a handle carries a real error, which a bare errorCode() cannot answer
     *
     * PDO reports '00000' once any statement has run cleanly, and that string is truthy: a connection that had
     * been prepared at all would read as broken.
     */
    private static function _has_error(PDO $dbh): bool
    {
        return !in_array($dbh->errorCode(), [null, PDO::ERR_NONE], true);
    }

    /**
     * _is_lost_connection
     *
     * The driver errors that mean the server closed the connection on us (idle timeout, restart, killed thread)
     */
    private static function _is_lost_connection(PDOException $pdoException): bool
    {
        if (in_array((int) ($pdoException->errorInfo[1] ?? 0), [2006, 2013], true)) {
            return true;
        }

        $message = $pdoException->getMessage();

        return str_contains($message, 'server has gone away') || str_contains($message, 'Lost connection');
    }

    /**
     * Puts a fresh connection into the state the rest of the code assumes
     */
    private static function _prepare(PDO $dbh): PDO
    {
        // nothing outside the two stats commands ever commits, so a server left with autocommit off would hold a
        // single transaction open for a whole cron run. pdo_mysql ignores PDO::ATTR_AUTOCOMMIT, so it takes a statement
        $dbh->exec('SET SESSION autocommit = 1');

        return $dbh;
    }

    /**
     * _query
     * @param array<int|string, mixed> $params
     */
    private static function _query(string $sql, array $params, bool $silent = false): ?PDOStatement
    {
        $dbh = self::dbh();
        if (!$dbh instanceof PDO) {
            debug_event(self::class, 'Error: failed to get database handle', 1);

            return null;
        }

        self::$_sql = $sql;
        try {
            // Run the query
            if ($params !== [] && strpos(self::$_sql, '?')) {
                $stmt = $dbh->prepare(self::$_sql);
                $stmt->execute($params);
            } else {
                $stmt = $dbh->query(self::$_sql);
            }
        } catch (PDOException $pdoException) {
            // are you trying to write to something that doesn't exist?
            self::$_error = $pdoException->getMessage();
            if (!$silent) {
                debug_event(self::class, 'Error_query SQL: ' . self::$_sql . ' ' . json_encode($params), 2);
                debug_event(self::class, 'Error_query MSG: ' . $pdoException->getMessage(), 1);
            }

            // a dead handle stays cached, so nuke it and let the retry in query() open a fresh connection
            if (self::_is_lost_connection($pdoException)) {
                self::disconnect();
            }

            return null;
        }

        if (!$stmt) {
            self::$_error = (string) json_encode($dbh->errorInfo());
            if (!$silent) {
                debug_event(self::class, 'Error_query SQL: ' . self::$_sql . ' ' . json_encode($params), 2);
                debug_event(self::class, 'Error_query MSG: ' . json_encode($dbh->errorInfo()), 1);
            }

            self::disconnect();
        } elseif ($stmt->errorCode() && $stmt->errorCode() !== '00000') {
            self::$_error = (string) json_encode($stmt->errorInfo());
            if (!$silent) {
                debug_event(self::class, 'Error_query SQL: ' . self::$_sql . ' ' . json_encode($params), 2);
                debug_event(self::class, 'Error_query MSG: ' . json_encode($stmt->errorInfo()), 1);
            }

            self::finish($stmt);
            self::disconnect();

            return null;
        }

        self::$stats['query']++;

        return $stmt ?: null;
    }

    /**
     * _setup_dbh
     */
    private static function _setup_dbh(?PDO $dbh, string $database): bool
    {
        if (!$dbh instanceof PDO || self::_has_error($dbh)) {
            return false;
        }

        $charset = self::translate_to_mysqlcharset(AmpConfig::get('site_charset', 'UTF-8'));
        $charset = $charset['charset'];
        try {
            $dbh->exec('SET NAMES ' . $charset);
        } catch (PDOException) {
            debug_event(self::class, 'Unable to set connection charset to ' . $charset, 1);
        }

        // READ COMMITTED avoids the 1020 that innodb_snapshot_isolation (MariaDB 11.6.2 default) raises under
        // REPEATABLE READ, which matters most for a long-running cron: mariadb.com/kb/en/e1020
        try {
            $dbh->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        } catch (PDOException) {
            debug_event(self::class, 'Unable to set the transaction isolation level', 1);
        }

        try {
            $dbh->exec('USE `' . $database . '`');
        } catch (PDOException) {
            self::$_error = (string) json_encode($dbh->errorInfo());
            debug_event(self::class, 'Unable to select database ' . $database . ': ' . json_encode($dbh->errorInfo()), 1);
        }

        if (AmpConfig::get('sql_profiling')) {
            try {
                $dbh->exec('SET profiling=1');
                $dbh->exec('SET profiling_history_size=50');
                // gone in mysql 8, still there in mariadb
                $dbh->exec('SET query_cache_type=0');
            } catch (PDOException $pdoException) {
                debug_event(self::class, 'Unable to enable sql profiling: ' . $pdoException->getMessage(), 1);
            }
        }

        return true;
    }
}
