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

namespace Ampache\Module\Database\Query;

use Ampache\Config\AmpConfig;

/**
 * The played, played_by, played_gt, played_lt and played_days filters and the play_count and play_date sorts, shared by every type that records plays.
 *
 * `played_days` is the popular window: with `cron_cache` on it reads the cached counts instead of scanning the play history.
 */
final class PlayHistoryFilter
{
    public const array FILTERS = ['played', 'played_by', 'played_days', 'played_gt', 'played_lt', 'unplayed'];

    public const array SORTS = ['play_count', 'play_date'];

    private const array CACHED_TYPES = ['album', 'album_disk', 'artist', 'live_stream', 'playlist', 'podcast', 'podcast_episode', 'song', 'tag', 'video'];

    /** @var list<string> Types whose plays live only in the play history, with no counters of their own */
    private const array NO_COUNTER_TYPES = ['collection', 'live_stream', 'playlist', 'tag'];

    /**
     * SQL for a played filter, empty when the filter is not one of FILTERS or has nothing to select
     *
     * `$idColumn` is the column the plays are keyed on, which differs from the table id for an album disk
     */
    public static function filter(Query $query, string $filter, mixed $value, string $table, string $objectType, ?string $idColumn = null): string
    {
        $perDisk = ($table === 'album_disk');

        // unplayed is played with the value reversed, so there is one implementation of both
        if ($filter === 'unplayed') {
            if ($value === '' || $value === null || !in_array((int) $value, [0, 1], true)) {
                return '';
            }

            $filter = 'played';
            $value  = 1 - (int) $value;
        }
        if ($filter === 'played') {
            if ($value === '' || $value === null || !in_array((int) $value, [0, 1], true)) {
                return '';
            }

            // some types keep no counters of their own, so only their play history can say whether they were played
            if (in_array($table, self::NO_COUNTER_TYPES, true)) {
                return sprintf(
                    " %s %s (SELECT `object_id` FROM `object_count` WHERE `object_type` = '%s' AND `count_type` = 'stream') AND ",
                    $idColumn ?? sprintf('`%s`.`id`', $table),
                    ((int) $value === 1) ? 'IN' : 'NOT IN',
                    $objectType
                );
            }

            return sprintf(
                ((int) $value === 1) ? ' `%s`.`last_played` > 0 AND ' : ' COALESCE(`%s`.`last_played`, 0) = 0 AND ',
                $table
            );
        }

        if (!in_array($filter, ['played_by', 'played_days', 'played_gt', 'played_lt'], true)) {
            return '';
        }

        $cacheDays = self::cacheDays($query, $table);
        if ($cacheDays !== null) {
            return sprintf(
                " %s IN (SELECT `object_id` FROM `cache_object_count` WHERE `object_type` = '%s' AND `count_type` = 'stream' AND `threshold` = %d) AND ",
                $idColumn ?? sprintf('`%s`.`id`', $table),
                $table,
                $cacheDays
            );
        }

        // an empty selection would match every play, so a filter with nothing to select is ignored
        if (self::selection($query) === '') {
            return '';
        }

        if ($perDisk) {
            return sprintf(" `album_disk`.`id` IN (%s) AND ", self::diskSql('`album_disk_plays`.`id`', self::selection($query, true)));
        }

        return sprintf(
            " %s IN (SELECT `object_id` FROM `object_count` WHERE `object_type` = '%s' AND `count_type` = 'stream'%s) AND ",
            $idColumn ?? sprintf('`%s`.`id`', $table),
            $objectType,
            self::selection($query)
        );
    }

    /**
     * SQL value to order by for play_count or play_date, empty for any other sort
     *
     * With no played_by or played_gt filter the row's own totals answer it, which needs no scan of the play history.
     */
    public static function sort(Query $query, string $field, string $table, string $objectType, ?string $idColumn = null): string
    {
        if ($field !== 'play_count' && $field !== 'play_date') {
            return '';
        }

        $cacheDays = self::cacheDays($query, $table);
        if ($cacheDays !== null && $field === 'play_count') {
            return sprintf(
                "(SELECT MAX(`cache_object_count`.`count`) FROM `cache_object_count` WHERE `cache_object_count`.`object_id` = %s AND `cache_object_count`.`object_type` = '%s' AND `cache_object_count`.`count_type` = 'stream' AND `cache_object_count`.`threshold` = %d)",
                $idColumn ?? sprintf('`%s`.`id`', $table),
                $table,
                $cacheDays
            );
        }

        if (($cacheDays !== null || self::selection($query) === '') && !in_array($table, self::NO_COUNTER_TYPES, true)) {
            return sprintf('`%s`.`%s`', $table, ($field === 'play_date') ? 'last_played' : 'total_count');
        }

        if ($table === 'album_disk') {
            return '(' . self::diskSql(($field === 'play_date') ? 'MAX(`object_count`.`date`)' : 'COUNT(*)', self::selection($query, true), true) . ')';
        }

        return sprintf(
            "(SELECT %s FROM `object_count` WHERE `object_count`.`object_id` = %s AND `object_count`.`object_type` = '%s' AND `object_count`.`count_type` = 'stream'%s)",
            ($field === 'play_date') ? 'MAX(`object_count`.`date`)' : 'COUNT(*)',
            $idColumn ?? sprintf('`%s`.`id`', $table),
            $objectType,
            self::selection($query, true)
        );
    }

    /**
     * The popular window in days when the cached counts can answer it, which they only can for the whole library's plays
     */
    private static function cacheDays(Query $query, string $table): ?int
    {
        $days = (int) $query->get_filter('played_days');
        if ($days < 1 || !AmpConfig::get_bool('cron_cache') || !in_array($table, self::CACHED_TYPES, true)) {
            return null;
        }

        $narrowed = (int) $query->get_filter('played_by') > 0
            || (int) $query->get_filter('played_gt') > 0
            || (int) $query->get_filter('played_lt') > 0;

        return ($narrowed) ? null : $days;
    }

    /**
     * A disk has no plays of its own, so they are counted through its songs, the way the popular list always did
     */
    private static function diskSql(string $select, string $selection, bool $correlated = false): string
    {
        $disk = ($correlated)
            ? '`song`.`album` = `album_disk`.`album_id` AND `song`.`disk` = `album_disk`.`disk`'
            : '`song`.`album` = `album_disk_plays`.`album_id` AND `song`.`disk` = `album_disk_plays`.`disk`';
        $from = ($correlated) ? '`song`' : '`album_disk` AS `album_disk_plays` INNER JOIN `song` ON ' . $disk;

        return sprintf(
            "SELECT %s FROM %s INNER JOIN `object_count` ON `object_count`.`object_id` = `song`.`id` AND `object_count`.`object_type` = 'song' AND `object_count`.`count_type` = 'stream'%s%s",
            $select,
            $from,
            $selection,
            ($correlated) ? ' WHERE ' . $disk : ''
        );
    }

    /**
     * The played_by, played_gt, played_lt and played_days filters as an AND clause on `object_count`, empty when none is set
     */
    private static function selection(Query $query, bool $qualified = false): string
    {
        $prefix = ($qualified) ? '`object_count`.' : '';
        $sql    = '';
        $user   = (int) $query->get_filter('played_by');
        if ($user > 0) {
            $sql .= sprintf(' AND %s`user` = %d', $prefix, $user);
        }

        $since = (int) $query->get_filter('played_gt');
        $days  = (int) $query->get_filter('played_days');
        if ($days > 0) {
            $since = max($since, time() - ($days * 86400));
        }

        if ($since > 0) {
            $sql .= sprintf(' AND %s`date` >= %d', $prefix, $since);
        }

        $before = (int) $query->get_filter('played_lt');
        if ($before > 0) {
            $sql .= sprintf(' AND %s`date` <= %d', $prefix, $before);
        }

        return $sql;
    }
}
