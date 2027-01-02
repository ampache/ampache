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
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\Search\AlbumSearch;
use Ampache\Module\Database\Search\ArtistSearch;
use Ampache\Module\Database\Search\FolderSearch;
use Ampache\Module\Database\Search\LabelSearch;
use Ampache\Module\Database\Search\PlaylistSearch;
use Ampache\Module\Database\Search\PodcastEpisodeSearch;
use Ampache\Module\Database\Search\PodcastSearch;
use Ampache\Module\Database\Search\SearchInterface;
use Ampache\Module\Database\Search\SongSearch;
use Ampache\Module\Database\Search\TagSearch;
use Ampache\Module\Database\Search\UserSearch;
use Ampache\Module\Database\Search\VideoSearch;
use Ampache\Module\Metadata\MetadataManagerInterface;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\MetadataFieldRepositoryInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\User;
use Ampache\Repository\SearchRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use JsonException;
use Override;

/**
 * Search-related voodoo.  Beware tentacles.
 */
class Search extends playlist_object
{
    public const array VALID_TYPES = [
        'album_artist',
        'album_disk',
        'album',
        'artist',
        'folder',
        'genre',
        'label',
        'playlist',
        'podcast_episode',
        'podcast',
        'song_artist',
        'song',
        'tag',
        'user',
        'video',
    ];
    protected const string DB_TABLENAME = 'search';
    /** @var array<string, array<int, array{name: string, description: string, sql: string, preg_match?: string|array{string, string}, preg_replace?:string|array{string, string}}>> BASE_TYPES */
    private const array BASE_TYPES = [
        'numeric' => [
            ['name' => 'gte', 'description' => 'is greater than or equal to', 'sql' => '>='],
            ['name' => 'lte', 'description' => 'is less than or equal to', 'sql' => '<='],
            ['name' => 'equal', 'description' => 'equals', 'sql' => '<=>'],
            ['name' => 'ne', 'description' => 'does not equal', 'sql' => '<>'],
            ['name' => 'gt', 'description' => 'is greater than', 'sql' => '>'],
            ['name' => 'lt', 'description' => 'is less than', 'sql' => '<'],
        ],

        'is_true' => [
            ['name' => 'true', 'description' => 'is true', 'sql' => '1'],
        ],

        'boolean' => [
            ['name' => 'true', 'description' => 'is true', 'sql' => '1'],
            ['name' => 'false', 'description' => 'is false', 'sql' => '0'],
        ],

        'text' => [
            ['name' => 'contain', 'description' => 'contains', 'sql' => 'LIKE', 'preg_match' => ['/^/', '/$/'], 'preg_replace' => ['%', '%']],
            ['name' => 'notcontain', 'description' => 'does not contain', 'sql' => 'NOT LIKE', 'preg_match' => ['/^/', '/$/'], 'preg_replace' => ['%', '%']],
            ['name' => 'start', 'description' => 'starts with', 'sql' => 'LIKE', 'preg_match' => '/$/', 'preg_replace' => '%'],
            ['name' => 'end', 'description' => 'ends with', 'sql' => 'LIKE', 'preg_match' => '/^/', 'preg_replace' => '%'],
            ['name' => 'equal', 'description' => 'is', 'sql' => '='],
            ['name' => 'not equal', 'description' => 'is not', 'sql' => '!='],
            ['name' => 'sounds', 'description' => 'sounds like', 'sql' => 'SOUNDS LIKE'],
            ['name' => 'notsounds', 'description' => 'does not sound like', 'sql' => 'NOT SOUNDS LIKE'],
            ['name' => 'regexp', 'description' => 'matches regular expression', 'sql' => 'REGEXP'],
            ['name' => 'notregexp', 'description' => 'does not match regular expression', 'sql' => 'NOT REGEXP'],
        ],

        'tags' => [
            ['name' => 'contain', 'description' => 'contains', 'sql' => 'LIKE', 'preg_match' => ['/^/', '/$/'], 'preg_replace' => ['%', '%']],
            ['name' => 'notcontain', 'description' => 'does not contain', 'sql' => 'NOT LIKE', 'preg_match' => ['/^/', '/$/'], 'preg_replace' => ['%', '%']],
            ['name' => 'start', 'description' => 'starts with', 'sql' => 'LIKE', 'preg_match' => '/$/', 'preg_replace' => '%'],
            ['name' => 'end', 'description' => 'ends with', 'sql' => 'LIKE', 'preg_match' => '/^/', 'preg_replace' => '%'],
            ['name' => 'equal', 'description' => 'is', 'sql' => '>'],
            ['name' => 'not equal', 'description' => 'is not', 'sql' => '='],
        ],

        'boolean_numeric' => [
            ['name' => 'equal', 'description' => 'is', 'sql' => '<=>'],
            ['name' => 'ne', 'description' => 'is not', 'sql' => '<>'],
        ],

        'boolean_subsearch' => [
            ['name' => 'equal', 'description' => 'is', 'sql' => ''],
            ['name' => 'ne', 'description' => 'is not', 'sql' => 'NOT'],
        ],

        'date' => [
            ['name' => 'lt', 'description' => 'before', 'sql' => '<'],
            ['name' => 'gt', 'description' => 'after', 'sql' => '>'],
        ],

        'days' => [
            ['name' => 'lt', 'description' => 'before (x) days ago', 'sql' => '<'],
            ['name' => 'gt', 'description' => 'after (x) days ago', 'sql' => '>'],
            ['name' => 'notlt', 'description' => 'is not before (x) days ago', 'sql' => '!<'],
            ['name' => 'notgt', 'description' => 'is not after (x) days ago', 'sql' => '!>'],
        ],

        'recent_played' => [
            ['name' => 'ply', 'description' => 'Limit', 'sql' => '`date`'],
        ],

        'recent_added' => [
            ['name' => 'add', 'description' => 'Limit', 'sql' => '`addition_time`'],
        ],

        'recent_updated' => [
            ['name' => 'upd', 'description' => 'Limit', 'sql' => '`update_time`'],
        ],

        'user_numeric' => [
            ['name' => 'love', 'description' => 'has loved', 'sql' => 'userflag'],
            ['name' => '5star', 'description' => 'has rated 5 stars', 'sql' => '`rating` = 5'],
            ['name' => '4star', 'description' => 'has rated 4 stars', 'sql' => '`rating` = 4'],
            ['name' => '3star', 'description' => 'has rated 3 stars', 'sql' => '`rating` = 3'],
            ['name' => '2star', 'description' => 'has rated 2 stars', 'sql' => '`rating` = 2'],
            ['name' => '1star', 'description' => 'has rated 1 star', 'sql' => '`rating` = 1'],
            ['name' => 'unrated', 'description' => 'has not rated', 'sql' => 'unrated'],
            // appended so the API operator numbers above keep their meaning
            ['name' => '4starplus', 'description' => 'has rated 4 stars or more', 'sql' => '`rating` >= 4'],
            ['name' => '3starplus', 'description' => 'has rated 3 stars or more', 'sql' => '`rating` >= 3'],
            ['name' => '2starplus', 'description' => 'has rated 2 stars or more', 'sql' => '`rating` >= 2'],
        ],
    ];

    private static ?bool $hasFileSort = null;
    public ?int $catalog_id           = null; // filter a search for a single catalog
    public int $limit                 = 0;
    public ?string $logic_operator    = 'and';
    public string $objectType; // the type of object you want to return (self::VALID_TYPES)
    public ?int $random = 0;

    /**
     * A top-level element is a plain rule tuple, or a 2-level group wrapper -- see `RuleGroupCombiner`.
     * @var list<array<int, mixed>|array{group_id?: int, group_operator: string, rules: list<array<int, mixed>>}> $rules
     */
    public array $rules = []; // rules used to run a search (User chooses rules from available types for that object). JSON string to decoded to array

    public User $search_user; // user running the search

    #[Override]
    public ?string $type = 'public'; // override playlist_object

    private string $order_by;

    /** @var null|array<string, string> $rule_type_map */
    private ?array $rule_type_map = null; // lazy name => type lookup built from the rule list for this object type

    private SearchInterface $searchType;

    /** @var string[] $stars */
    private readonly array $stars; // generate sql for the object type (Ampache\Module\Database\Search\*)

    /**
     * constructor
     * @param int $search_id // saved searches have rules already
     * @param string $object_type // map to self::VALID_TYPES
     */
    public function __construct(
        int $search_id = 0,
        string $object_type = 'song',
        ?User $user = null,
    ) {
        $this->search_user = ($user instanceof User)
            ? $user
            : User::get_from_global() ?? new User(-1);

        $this->objectType = (in_array(strtolower($object_type), self::VALID_TYPES, true))
            ? strtolower($object_type)
            : 'song';
        $this->user = $this->search_user->id ?: -1; // define a user for live searches (overwriten if saved before)
        if ($search_id > 0) {
            $info = $this->get_info($search_id, static::DB_TABLENAME);
            foreach ($info as $key => $value) {
                if ($key == 'basetypes' || $key == 'types') {
                    continue;
                }

                if ($key == 'rules') {
                    try {
                        $this->rules = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException $error) {
                        debug_event(self::class, "Can't decode key 'rules'. Not a valid json. " . $error, 1);
                        $this->rules = [];
                    }
                } else {
                    switch ($key) {
                        case 'id':
                            $this->id = (int) $value;
                            break;
                        case 'name':
                            $this->name = (string) $value;
                            break;
                        case 'type':
                            $this->type = (string) $value;
                            break;
                        case 'user':
                            $this->user = (int) $value;
                            break;
                        case 'username':
                            $this->username = (string) $value;
                            break;
                        case 'date':
                            $this->date = (int) $value;
                            break;
                        case 'last_update':
                            $this->last_update = ($value === null) ? null : (int) $value;
                            break;
                        case 'last_count':
                            $this->last_count = ($value === null) ? null : (int) $value;
                            break;
                        case 'last_duration':
                            $this->last_duration = ($value === null) ? null : (int) $value;
                            break;
                        case 'collaborate':
                            $this->collaborate = ($value === null) ? null : (string) $value;
                            break;
                        case 'catalog_id':
                            $this->catalog_id = ($value === null) ? null : (int) $value;
                            break;
                        case 'limit':
                            $this->limit = (int) $value;
                            break;
                        case 'logic_operator':
                            $this->logic_operator = ($value === null) ? null : self::normalizeLogicOperator($value);
                            break;
                        case 'random':
                            $this->random = ($value === null) ? null : (int) $value;
                            break;
                    }
                }
            }

            // make sure saved rules match the correct names
            $this->_normalizeRuleNames();

            // When loading a search use the owner ID for the search
            if ($this->user > 0) {
                $this->search_user = new User($this->user);
            }
        }

        $this->stars = [
            T_('0 Stars'),
            T_('1 Star'),
            T_('2 Stars'),
            T_('3 Stars'),
            T_('4 Stars'),
            T_('5 Stars'),
        ];

        switch ($this->objectType) {
            case 'album':
                $this->searchType = new AlbumSearch();
                $this->order_by   = '`album`.`name`';
                break;
            case 'album_disk':
                $this->searchType = new AlbumSearch('album_disk');
                $this->order_by   = '`album`.`name`';
                break;
            case 'artist':
            case 'album_artist':
            case 'song_artist':
                $this->searchType = new ArtistSearch($this->objectType);
                $this->order_by   = '`artist`.`name`';
                $this->objectType = 'artist';
                break;
            case 'folder':
                $this->searchType = new FolderSearch();
                $this->order_by   = '`folder`.`name`';
                break;
            case 'label':
                $this->searchType = new LabelSearch();
                $this->order_by   = '`label`.`name`';
                break;
            case 'playlist':
                $this->searchType = new PlaylistSearch();
                $this->order_by   = '`playlist`.`name`';
                break;
            case 'podcast':
                $this->searchType = new PodcastSearch();
                $this->order_by   = '`podcast`.`title`';
                break;
            case 'podcast_episode':
                $this->searchType = new PodcastEpisodeSearch();
                $this->order_by   = '`podcast_episode`.`pubdate` DESC';
                break;
            case 'song':
                $this->searchType = new SongSearch();
                $this->order_by   = $this->hasFileSort() ? '`song`.`file_sort`' : '`song`.`file`';
                break;
            case 'tag':
            case 'genre':
                $this->searchType = new TagSearch();
                $this->order_by   = '`tag`.`name`';
                break;
            case 'user':
                $this->searchType = new UserSearch();
                $this->order_by   = '`user`.`username`';
                break;
            case 'video':
                $this->searchType = new VideoSearch();
                $this->order_by   = '`video`.`file`';
                break;
        }
    }

    /**
     * applyDurationAndSizeLimits
     *
     * Pure budget-trimming pass, factored out of truncateByLimits() so it is testable without a database.
     * Walks the given rows in the order they were handed in and keeps only as many as fit within an
     * optional total duration (minutes) and/or total size (MB) cap, fuzzily skipping a row that would
     * blow the budget rather than reordering to fit a smaller one in its place.
     * @param array<int, array{size: int, time: int}> $rows keyed by object id, in the order to keep them
     * @return int[]
     */
    public static function applyDurationAndSizeLimits(array $rows, int $length, int $sizeLimit): array
    {
        if ($rows === [] || ($length <= 0 && $sizeLimit <= 0)) {
            return array_keys($rows);
        }

        $results    = [];
        $size_total = 0.0;
        $fuzzy_size = 0;
        $time_total = 0;
        $fuzzy_time = 0;
        foreach ($rows as $object_id => $row) {
            if ($sizeLimit > 0) {
                $new_size = ($row['size'] / 1024) / 1024;
                if ($fuzzy_size > 100) {
                    break;
                }

                if (($size_total + $new_size) > $sizeLimit) {
                    ++$fuzzy_size;
                    continue;
                }

                $size_total += $new_size;
            }

            if ($length > 0) {
                $new_time = (int) floor($row['time'] / 60);
                if ($fuzzy_time > 100) {
                    break;
                }

                if (($time_total + $new_time) > $length) {
                    ++$fuzzy_time;
                    continue;
                }

                $time_total += $new_time;
            }

            $results[] = $object_id;

            if ($sizeLimit > 0 && ($sizeLimit - floor($size_total)) < 4) {
                break;
            }

            if ($length > 0 && ($length - $time_total) < 2) {
                break;
            }
        }

        return $results;
    }

    /**
     * Caches a page of smartlists, their owners and their art in three reads instead of three per list
     *
     * @param array<int|string> $ids
     */
    public static function build_cache(array $ids): bool
    {
        if ($ids === [] || !database_object::isCacheEnabled()) {
            return false;
        }

        global $dic;
        $owners = [];
        foreach ($dic->get(SearchRepositoryInterface::class)->getRowsByIds($ids) as $row) {
            parent::add_to_cache('search', (int) $row['id'], $row);
            if (!empty($row['user'])) {
                $owners[(int) $row['user']] = (int) $row['user'];
            }
        }

        User::build_cache(array_values($owners));
        Art::build_cache($ids, 'search');

        return true;
    }

    /**
     * get_search_array
     * Returns a list of searches accessible by the user with formatted name.
     * @return string[]
     */
    public static function get_search_array(?int $user_id = null): array
    {
        $user_id ??= (int) (Core::get_global('user')?->id);

        $key = 'searcharray';
        if (parent::is_cached($key, $user_id)) {
            return parent::get_from_cache($key, $user_id);
        }

        $is_admin = (Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, $user_id) || $user_id === -1);
        $sql      = "SELECT `id`, IF(`user` = ?, `name`, CONCAT(`name`, ' (', `username`, ')')) AS `name` FROM `search` ";
        $params   = [$user_id];

        if (!$is_admin) {
            $sql .= "WHERE (`user` = ? OR `type` = 'public') ";
            $params[] = $user_id;
        }

        $sql .= "ORDER BY `name`";
        //debug_event(self::class, 'get_searches query: ' . $sql . "\n" . print_r($params, true), 5);

        $db_results = Dba::read($sql, $params);
        $results    = [];
        while ($row = Dba::fetch_assoc($db_results)) {
            $results[$row['id']] = $row['name'];
        }

        parent::add_to_cache($key, $user_id, $results);

        return $results;
    }

    /**
     * get_searches
     *
     * Return the IDs of all saved searches accessible by the current user.
     * @return array<int, array{id: int, name: string}>
     */
    public static function get_searches(?int $user_id = null): array
    {
        $user_id ??= (int) (Core::get_global('user')?->id);

        $key = 'searches';
        if (parent::is_cached($key, $user_id)) {
            return parent::get_from_cache($key, $user_id);
        }

        $is_admin = (Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, $user_id) || $user_id === -1);
        $sql      = "SELECT `id`, `name` FROM `search` ";
        $params   = [];

        if (!$is_admin) {
            $sql .= "WHERE (`user` = ? OR `type` = 'public') ";
            $params[] = $user_id;
        }

        $sql .= "ORDER BY `name`";

        $db_results = Dba::read($sql, $params);
        $results    = [];
        while ($row = Dba::fetch_assoc($db_results)) {
            $results[] = [
                'id' => (int) $row['id'],
                'name' => $row['name']
            ];
        }

        parent::add_to_cache($key, $user_id, $results);

        return $results;
    }

    /**
     * get_total_duration
     * Get the total duration of all songs.
     * @param int[]|array<int, array{object_type: LibraryItemEnum, object_id: int, track_id: int, track: int}> $songs
     */
    public static function get_total_duration(array $songs): int
    {
        if ($songs === []) {
            return 0;
        }

        $song_ids = [];
        foreach ($songs as $objects) {
            $song_ids[] = (is_array($objects))
                ? (string) $objects['object_id']
                : $objects;
        }

        $idlist = '(' . implode(',', $song_ids) . ')';
        if ($idlist === '()') {
            return 0;
        }

        $sql = 'SELECT SUM(`time`) FROM `song` WHERE `id` IN ' . $idlist;

        $db_results = Dba::read($sql);
        $row        = Dba::fetch_row($db_results);

        return (int) ($row[0] ?? 0);
    }

    /**
     * prepare
     *
     * This function prepares the sql and parameters for execution.
     * @param array<string, mixed> $data
     * @param bool $require_rules // require a valid rule to return search items (instead of returning all items)
     * @return array{
     *     sql: string,
     *     parameters: array<int, mixed>
     * }
     */
    public static function prepare(array $data, ?User $user = null, bool $require_rules = false): array
    {
        $limit  = (int) ($data['limit'] ?? 0);
        $offset = (int) ($data['offset'] ?? 0);
        $random = ((int) ($data['random'] ?? 0) > 0) ? 1 : 0;
        $search = new Search(0, $data['type'], $user);

        if ($data['weight'] ?? false) {
            $search->set_order_by('weight');
        }

        $search->set_rules($data);

        // Generate BASE SQL
        $limit_sql = "";
        if ($limit > 0) {
            $limit_sql = ' LIMIT ';
            if ($offset > 0) {
                $limit_sql .= $offset . ", ";
            }

            $limit_sql .= $limit;
        }

        $search_info = $search->to_sql();
        if ($require_rules && empty($search_info['where'])) {
            debug_event(self::class, 'require_rules: No rules were set on this search', 5);

            return [
                'sql' => '',
                'parameters' => []
            ];
        }

        $sql = $search_info['base'] . ' ' . $search_info['table_sql'];
        if (!empty($search_info['where_sql'])) {
            $sql .= ' WHERE ' . $search_info['where_sql'];
        }

        if (!empty($search_info['group_sql'])) {
            $sql .= ' GROUP BY ' . $search_info['group_sql'];
            if (!empty($search_info['having_sql'])) {
                $sql .= ' HAVING ' . $search_info['having_sql'];
            }
        }

        $sql .= ($random > 0) ? " ORDER BY RAND()" : " ORDER BY " . $search->order_by;
        $sql .= ' ' . $limit_sql;
        $sql = trim($sql);
        //debug_event(self::class, 'SQL prepare: ' . $sql . "\n" . print_r($search_info['parameters'], true), 5);

        return [
            'sql' => $sql,
            'parameters' => $search_info['parameters'],
        ];
    }

    /**
     * query
     *
     * This function is used to simplify api searches and return valuable data for responses
     * @param array{
     *     sql: string,
     *     parameters: array<int, mixed>
     * } $search_sql
     * @return array{
     *     results: int[],
     *     count: int
     * }
     */
    public static function query(array $search_sql): array
    {
        $db_results = Dba::read((string) $search_sql['sql'], $search_sql['parameters']);
        $num_rows   = Dba::num_rows($db_results);
        $results    = [];
        while ($row = Dba::fetch_assoc($db_results)) {
            $results[] = (int) $row['id'];
        }

        return [
            'results' => $results,
            'count' => $num_rows,
        ];
    }

    /**
     * run
     *
     * This function actually runs the search and returns an array of the
     * results.
     * @param array<string, mixed> $data
     * @param bool $require_rules // require a valid rule to return search items (instead of returning all items)
     * @return int[]
     */
    public static function run(array $data, ?User $user = null, bool $require_rules = false): array
    {
        $search_sql = self::prepare($data, $user, $require_rules);
        $db_results = Dba::read((string) $search_sql['sql'], $search_sql['parameters']);
        $results    = [];
        while ($row = Dba::fetch_assoc($db_results)) {
            $results[] = (int) $row['id'];
        }

        return $results;
    }

    /**
     * truncateByLimits
     *
     * Trims an ordered song/video id list down to a total duration and/or file-size budget, preserving
     * the order the search already produced rather than re-sorting to pack it in tighter.
     * @param int[] $objectIds
     * @return int[]
     */
    public static function truncateByLimits(array $objectIds, string $type, int $length, int $sizeLimit): array
    {
        if ($objectIds === [] || ($length <= 0 && $sizeLimit <= 0) || !in_array($type, ['song', 'video'], true)) {
            return $objectIds;
        }

        $placeholders = implode(',', array_fill(0, count($objectIds), '?'));
        $db_results   = Dba::read(
            sprintf('SELECT `id`, `size`, `time` FROM `%s` WHERE `id` IN (%s)', $type, $placeholders),
            $objectIds
        );

        $rowsById = [];
        while ($row = Dba::fetch_assoc($db_results)) {
            $rowsById[(int) $row['id']] = ['size' => (int) $row['size'], 'time' => (int) $row['time']];
        }

        // keep the caller's order; an id dropped from the result set (deleted between search and here) is skipped
        $rows = [];
        foreach ($objectIds as $object_id) {
            if (isset($rowsById[$object_id])) {
                $rows[$object_id] = $rowsById[$object_id];
            }
        }

        return self::applyDurationAndSizeLimits($rows, $length, $sizeLimit);
    }

    /**
     * year_search
     *
     * Build search rules for year -> year album searches for subsonic.
     * @return array<string, mixed>
     */
    public static function year_search(int $fromYear, int $toYear, int $size, int $offset): array
    {
        $search           = [];
        $search['limit']  = $size;
        $search['offset'] = $offset;
        $search['type']   = "album";
        if ($fromYear) {
            $search['rule_0_input']    = $fromYear;
            $search['rule_0_operator'] = 0;
            $search['rule_0']          = "original_year";
        }

        if ($toYear) {
            $search['rule_1_input']    = $toYear;
            $search['rule_1_operator'] = 1;
            $search['rule_1']          = "original_year";
        }

        return $search;
    }

    /**
     * create
     *
     * Save this search to the database for use as a smart playlist
     */
    public function create(): ?string
    {
        $user = Core::get_global('user');
        if (!$user instanceof User) {
            return null;
        }

        // Make sure we have a unique name
        if (
            in_array($this->name, [null, '', '0'], true)
        ) {
            $this->name = $user->username . ' - ' . get_datetime(time());
        }

        $repository = $this->getSearchRepository();
        if ($repository->nameExists($this->name, $user->getId(), $this->type)) {
            $this->name .= uniqid('', true);
        }

        if (empty($this->logic_operator)) {
            $this->logic_operator = 'and';
        }

        $insert_id = $repository->insert($this, $user, time());
        if ($insert_id === null) {
            return null;
        }

        $this->id = $insert_id;

        return (string) $insert_id;
    }

    /**
     * delete
     *
     * Does what it says on the tin.
     */
    public function delete(): bool
    {
        $this->getSearchRepository()->delete($this);

        $this->getPlaylistObjectRepository()->deleteCollaborators($this);

        return true;
    }

    /**
     * filter_data
     *
     * Private convenience function.  Mangles the input according to a set
     * of predefined rules so that we don't have to include this logic in
     * _get_sql_foo.
     * @param array{
     *     name?: string,
     *     description?: string,
     *     sql?: string,
     *     preg_match?: string|array{string, string},
     *     preg_replace?: string|array{string, string},
     * } $operator
     */
    public function filter_data(string $data, string $type, array $operator): bool|int|string|null
    {
        if (
            array_key_exists('preg_match', $operator)
            && array_key_exists('preg_replace', $operator)
        ) {
            $data = preg_replace($operator['preg_match'], $operator['preg_replace'], $data);
        }

        if (in_array($type, ['numeric', 'days', 'user_numeric'], true)) {
            return (int) ($data);
        }

        if ($type === 'boolean') {
            return make_bool($data);
        }

        if ($data === null) {
            return null;
        }

        return stripslashes($data);
    }

    /**
     * get_basetypes
     *
     * Function called during construction to set the different types and rules for search
     * @return array<string, array<int, array{name: string, description: string, sql: string, preg_match?: string|array{string, string}, preg_replace?:string|array{string, string}}>>
     */
    public function get_basetypes(bool $translate = false): array
    {
        $basetypes = self::BASE_TYPES;
        if ($translate) {
            foreach ($basetypes as $key => $group) {
                foreach ($group as $typeKey => $typeValue) {
                    $basetypes[$key][$typeKey]['description'] = T_($typeValue['description']);
                }
            }
        }

        $basetypes['multiple'] = array_merge($basetypes['text'], $basetypes['numeric']);

        return $basetypes;
    }

    /**
     * get_items
     *
     * Return an array of the items output by our search
     * (part of the playlist interface).
     * @return array<int, array{
     *     object_type: LibraryItemEnum,
     *     object_id: int,
     *     track_id: int,
     *     track: int,
     *     time: int
     * }>
     */
    public function get_items(): array
    {
        $results = [];
        if ($this->isNew()) {
            return $results;
        }

        $sqltbl = $this->to_sql();
        $sql    = $sqltbl['base'] . ' ' . $sqltbl['table_sql'];
        if (!empty($sqltbl['where_sql'])) {
            $sql .= ' WHERE ' . $sqltbl['where_sql'];
        }

        if (!empty($sqltbl['group_sql'])) {
            $sql .= ' GROUP BY ' . $sqltbl['group_sql'];
        }

        if (!empty($sqltbl['having_sql'])) {
            $sql .= ' HAVING ' . $sqltbl['having_sql'];
        }

        $sql .= ($this->random > 0) ? " ORDER BY RAND()" : " ORDER BY " . $this->order_by;
        if ($this->limit > 0) {
            $sql .= " LIMIT " . $this->limit;
        }

        //debug_event(self::class, 'SQL get_items: ' . $sql . "\n" . print_r($sqltbl['parameters'], true), 5);

        $duration   = 0;
        $count      = 0;
        $db_results = Dba::read($sql, $sqltbl['parameters']);
        while ($row = Dba::fetch_assoc($db_results)) {
            $duration += $row['time'] ?? 0;
            $count++;

            $results[] = [
                'object_id' => $row['id'],
                'object_type' => LibraryItemEnum::from($this->objectType),
                'track_id' => $row['id'],
                'track' => $count,
                'time' => $row['time'] ?? 0,
            ];
        }

        $this->set_last($count ?: count($results), 'last_count');
        $this->set_last((int) ($duration ?: self::get_total_duration($results)), 'last_duration');

        return $results;
    }

    /**
     * get_random_items
     *
     * Returns a randomly sorted array (with an optional limit) of the items
     * output by our search (part of the playlist interface)
     * @return array<int, array{object_id: int, object_type: LibraryItemEnum}>
     */
    public function get_random_items(?string $limit = ''): array
    {
        $results = [];
        $sqltbl  = $this->to_sql();
        $sql     = $sqltbl['base'] . ' ' . $sqltbl['table_sql'];
        if (!empty($sqltbl['where_sql'])) {
            $sql .= ' WHERE ' . $sqltbl['where_sql'];
        }

        $rating_filter = AmpConfig::get_rating_filter();
        if ($rating_filter > 0 && $rating_filter <= 5 && Core::get_global('user') instanceof User && Core::get_global('user')->id > 0) {
            $user_id = Core::get_global('user')->id;
            $sql .= (empty($sqltbl['where_sql']))
                ? " WHERE "
                : " AND ";
            $sql .= "`" . $this->objectType . "`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = '" . $this->objectType . sprintf("' AND `rating`.`rating` <=%d AND `rating`.`user` = %d)", $rating_filter, $user_id);
        }

        if (!empty($sqltbl['group_sql'])) {
            $sql .= ' GROUP BY ' . $sqltbl['group_sql'];
        }

        if (!empty($sqltbl['having_sql'])) {
            $sql .= ' HAVING ' . $sqltbl['having_sql'];
        }

        // a smartlist keeps its own limit when the caller names none
        if (empty($limit) && $this->limit > 0) {
            $limit = (string) $this->limit;
        }

        $sql .= " ORDER BY RAND()";
        $sql .= (empty($limit))
            ? ""
            : " LIMIT " . $limit;

        //debug_event(self::class, 'SQL get_random_items: ' . $sql . "\n" . print_r($sqltbl['parameters'], true), 5);
        $db_results = Dba::read($sql, $sqltbl['parameters']);
        while ($row = Dba::fetch_assoc($db_results)) {
            $results[] = ['object_id' => (int) $row['id'], 'object_type' => LibraryItemEnum::from($this->objectType)];
        }

        return $results;
    }

    /**
     * get_rule_type_by_name
     *
     * Validate the rule name and return the rule type (text, date, etc)
     *
     * Every name offered by a _get_types_* list must resolve here or the rule is dropped and the search returns everything
     */
    public function get_rule_type_by_name(string $name): ?string
    {
        //debug_event(self::class, 'get_rule_type: ' . $name, 5);
        $ruleType = match ($name) {
            'anywhere', 'title', 'album', 'song', 'song_artist', 'album_artist', 'composer', 'comment', 'lyrics',
            'label', 'file', 'path', 'parent_name', 'parent_path', 'playlist_name', 'mbid', 'mbid_album', 'mbid_artist', 'mbid_song', 'genre', 'album_genre',
            'artist_genre', 'song_genre', 'mood', 'podcast', 'podcast_episode', 'category', 'name', 'username', 'fullname',
            'email', 'summary',
            'placeformed', 'release_type', 'release_status', 'version', 'barcode', 'catalog_number', 'favorite',
            'favorite_album', 'favorite_artist' => 'text',
            'id', 'track', 'year', 'original_year', 'time', 'disk_count', 'song_count', 'album_count', 'artist_count',
            'episode_count', 'object_count', 'parent_id', 'played_times', 'skipped_times', 'played_or_skipped_times', 'myplayed_times',
            'myskipped_times', 'myplayed_or_skipped_times', 'play_skip_ratio', 'myrating', 'rating', 'albumrating',
            'artistrating', 'songrating', 'podcastrating', 'podcast_episoderating', 'yearformed', 'bitrate',
            'image_width', 'image_height', 'video_count', 'genre_count_song', 'genre_count_album',
            'genre_count_artist', 'weight_song', 'weight_album', 'weight_artist', 'weight_podcast',
            'weight_podcast_episode' => 'numeric',
            'played', 'myplayed', 'myplayedalbum', 'myplayedartist', 'my_flagged_song', 'my_flagged_album',
            'my_flagged_artist', 'my_flagged_podcast', 'my_flagged_podcast_episode', 'my_flagged_folder', 'playable', 'has_image',
            'enabled', 'waveform' => 'boolean',
            'none', 'no_genre', 'no_license', 'possible_duplicate', 'duplicate_tracks', 'possible_duplicate_album',
            'orphaned_album', 'duplicate_mbid_group' => 'is_true',
            'last_play', 'last_skip', 'last_play_or_skip', 'last_play_album', 'last_skip_album', 'last_play_or_skip_album',
            'last_play_artist', 'last_skip_artist', 'last_play_or_skip_artist', 'last_play_song', 'last_skip_song',
            'last_play_or_skip_song', 'days_added', 'days_updated' => 'days',
            'recent_played' => 'recent_played',
            'recent_added' => 'recent_added', 'recent_updated' => 'recent_updated',
            'playlist', 'smartplaylist' => 'boolean_subsearch',
            'catalog', 'license', 'state', 'type', 'owner' => 'boolean_numeric',
            'other_user', 'other_user_album', 'other_user_artist' => 'user_numeric',
            'metadata' => 'multiple',
            'added', 'updated', 'pubdate' => 'date',
            default => null,
        };

        // fall back to the rule list the search form itself is built from so a new rule can never be silently dropped
        return $ruleType ?? $this->_get_rule_type_map()[$name] ?? null;
    }

    /**
     * get_rule_types
     *
     * Return rule list for the current search type, This is used for display purposes only so it's still translated
     *
     * `widget` is a two-element list: the control name followed by either its input type or,
     * for a select, the map of option value to label
     *
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    public function get_rule_types(): array
    {
        $ruleTypes = [];

        return match ($this->objectType) {
            'album', 'album_disk' => $this->_get_types_album(),
            'artist', 'album_artist', 'song_artist' => $this->_get_types_artist(),
            'folder' => $this->_get_types_folder(),
            'label' => $this->_get_types_label(),
            'playlist' => $this->_get_types_playlist(),
            'podcast' => $this->_get_types_podcast(),
            'podcast_episode' => $this->_get_types_podcast_episode(),
            'song' => $this->_get_types_song(),
            'tag', 'genre' => $this->_get_types_tag(),
            'user' => $this->_get_types_user(),
            'video' => $this->_get_types_video(),
            default => $ruleTypes,
        };
    }

    /**
     * get_songs
     * This is called by the batch script, because we can't pass in Dynamic objects they pulled once and then their
     * target song.id is pushed into the array
     * @return int[]
     */
    public function get_songs(): array
    {
        $results = [];
        if ($this->isNew()) {
            return $results;
        }

        $sqltbl = $this->to_sql();
        $sql    = $sqltbl['base'] . ' ' . $sqltbl['table_sql'];
        if (!empty($sqltbl['where_sql'])) {
            $sql .= ' WHERE ' . $sqltbl['where_sql'];
        }

        if (!empty($sqltbl['group_sql'])) {
            $sql .= ' GROUP BY ' . $sqltbl['group_sql'];
        }

        if (!empty($sqltbl['having_sql'])) {
            $sql .= ' HAVING ' . $sqltbl['having_sql'];
        }

        $sql .= ($this->random > 0) ? " ORDER BY RAND()" : " ORDER BY " . $this->order_by;
        if ($this->limit > 0) {
            $sql .= " LIMIT " . $this->limit;
        }

        //debug_event(self::class, 'SQL get_songs: ' . $sql . "\n" . print_r($sqltbl['parameters'], true), 5);

        $db_results = Dba::read($sql, $sqltbl['parameters']);
        while ($row = Dba::fetch_assoc($db_results)) {
            $results[] = (int) $row['id'];
        }

        return $results;
    }

    /**
     * get_subsearch
     *
     * get SQL for an item subsearch
     * @return array{sql: string, parameters: array<int, mixed>}
     */
    public function get_subsearch(string $table): array
    {
        $sqltbl = $this->to_sql();
        $sql    = sprintf('SELECT DISTINCT(`%s`.`id`) FROM `%s` ', $table, $table) . $sqltbl['table_sql'];
        if (!empty($sqltbl['where_sql'])) {
            $sql .= ' WHERE ' . $sqltbl['where_sql'];
        }

        if (!empty($sqltbl['group_sql'])) {
            $sql .= ' GROUP BY ' . $sqltbl['group_sql'];
        }

        if (!empty($sqltbl['having_sql'])) {
            $sql .= ' HAVING ' . $sqltbl['having_sql'];
        }

        //$sql .= ($this->random > 0) ? " ORDER BY RAND()" : " ORDER BY " . $this->order_by; // MYSQL would want file for order by
        if ($this->limit > 0) {
            $sql .= " LIMIT " . $this->limit;
        }

        //debug_event(self::class, 'SQL get_subsearch: ' . $sql . "\n" . print_r($sqltbl['parameters'], true), 5);

        return [
            'sql' => $sql,
            'parameters' => $sqltbl['parameters'],
        ];
    }

    public function getMediaType(): LibraryItemEnum
    {
        return LibraryItemEnum::SEARCH;
    }

    /**
     * The primary (group 0) rule section's own operator, read from a saved wrapper when one exists.
     * A saved search predating groups never had one, so it falls back to the search's own operator.
     */
    public function getPrimaryGroupOperator(): string
    {
        foreach ($this->rules as $rule) {
            if (array_key_exists('rules', $rule) && ($rule['group_id'] ?? null) === 0) {
                return (string) $rule['group_operator'];
            }
        }

        return $this->logic_operator ?? 'and';
    }

    /**
     * set_order_by
     * Allow some display flexibility
     */
    public function set_order_by(string $sort): void
    {
        switch ($this->objectType) {
            case 'album':
                if ($sort === 'weight') {
                    $this->order_by = '`album`.`weight` DESC, `album`.`name`';
                }

                break;
            case 'album_disk':
                if ($sort === 'weight') {
                    $this->order_by = '`album_disk`.`weight` DESC, `album`.`name`';
                }

                break;
            case 'artist':
            case 'album_artist':
            case 'song_artist':
                if ($sort === 'weight') {
                    $this->order_by = '`artist`.`weight` DESC, `artist`.`name`';
                }

                break;
            case 'podcast':
                if ($sort === 'weight') {
                    $this->order_by = '`podcast`.`weight` DESC, `podcast`.`title`';
                }

                break;
            case 'podcast_episode':
                if ($sort === 'weight') {
                    $this->order_by = '`podcast_episode`.`weight` DESC, `podcast_episode`.`pubdate` DESC';
                }

                break;
            case 'song':
                if ($sort === 'weight') {
                    $this->order_by = '`song`.`weight` DESC, `song`.`file_sort`';
                }

                break;
            case 'video':
                if ($sort === 'weight') {
                    $this->order_by = '`video`.`weight` DESC, `video`.`file`';
                }

                break;
        }
    }

    /**
     * set_rules
     *
     * Takes an array of sanitized search data from the form and generates our real array from it.
     * @param array<string, mixed> $data
     */
    public function set_rules(array $data): void
    {
        if (isset($data['playlist_name'])) {
            $this->name = (string) $data['playlist_name'];
        }

        if (isset($data['playlist_type'])) {
            $this->type = (string) $data['playlist_type'];
        }

        if (isset($data['catalog_id'])) {
            $this->catalog_id = (int) $data['catalog_id'];
        }

        // check that a limit or random flag and operator have been sent
        $this->random = (isset($data['random'])) ? (int) $data['random'] : $this->random;
        $this->limit  = (isset($data['limit'])) ? (int) $data['limit'] : $this->limit;
        // the rules array needs to be filtered to just have rules
        $data                 = $this->_filter_request($data);
        $this->rules          = [];
        $user_rules           = [];
        $this->logic_operator = self::normalizeLogicOperator($data['operator'] ?? 'and');
        // match the numeric rules you send (e.g. rule_1, rule_6000)
        foreach (array_keys($data) as $rule) {
            if (preg_match('/^rule_(\d+)$/', $rule, $ruleID)) {
                $user_rules[] = $ruleID[1];
            }
        }

        // get the data for each rule group the user sent, bucketing by the optional 'rule_<N>_group' id
        $grouped = [];
        foreach ($user_rules as $ruleID) {
            $rule_name = $this->_set_rule_name($data["rule_" . $ruleID]);
            $rule_type = $this->get_rule_type_by_name($rule_name);
            if ($rule_type === null) {
                debug_event(self::class, sprintf('set_rules: dropped unknown %s rule "%s"', $this->objectType, $rule_name), 3);

                continue;
            }

            $rule_input    = (string) ($data['rule_' . $ruleID . '_input'] ?? '');
            $rule_operator = $this->get_basetypes()[$rule_type][$data['rule_' . $ruleID . '_operator']]['name'] ?? '';
            // keep vertical bar in regular expression
            $is_regex = in_array($rule_operator, ['regexp', 'notregexp']);
            if ($is_regex) {
                $rule_input = str_replace("|", "\0", $rule_input);
            }

            $groupID = isset($data['rule_' . $ruleID . '_group']) ? (int) $data['rule_' . $ruleID . '_group'] : null;

            // attach the rules to the search, or to their group's bucket if one was sent
            foreach (explode('|', $rule_input) as $input) {
                $tuple = [
                    $rule_name,
                    // name
                    $rule_operator,
                    // operator
                    ($is_regex) ? str_replace("\0", "|", $input) : $input,
                    // input
                    $data['rule_' . $ruleID . '_subtype'] ?? null,
                ];

                if ($groupID === null) {
                    $this->rules[] = $tuple;
                } else {
                    $grouped[$groupID][] = $tuple;
                }
            }
        }

        // each non-empty group is one wrapper stamped with its own id, so to_js() rebuilds it under that id
        foreach ($grouped as $groupID => $groupRules) {
            $this->rules[] = [
                'group_id' => $groupID,
                'group_operator' => self::normalizeLogicOperator($data['group_' . $groupID . '_operator'] ?? 'and'),
                'rules' => $groupRules,
            ];
        }
    }

    /**
     * to_js
     *
     * Outputs the javascript necessary to re-show the current set of rules, groups included.
     */
    public function to_js(): string
    {
        $javascript = "";
        $groupID    = 0;
        $opened     = [];
        foreach ($this->rules as $rule) {
            // an ungrouped (legacy) rule belongs to the primary group, id 0
            $thisGroup     = 0;
            $groupOperator = $this->getPrimaryGroupOperator();
            $groupRules    = [$rule];
            if (array_key_exists('rules', $rule)) {
                // a stamped id (new data) wins; a legacy wrapper with none is auto-numbered as before
                $thisGroup     = $rule['group_id'] ?? ++$groupID;
                $groupOperator = $rule['group_operator'];
                $groupRules    = $rule['rules'];
            }

            if (!isset($opened[$thisGroup])) {
                // @see search.js SearchRow.addGroup(groupId, groupOperator)
                $javascript .= '<script>SearchRow.addGroup(' . $thisGroup . ', "' . scrub_out($groupOperator) . '"); </script>';
                $opened[$thisGroup] = true;
            }

            foreach ($groupRules as $innerRule) {
                $javascript .= $this->_rule_to_js($innerRule, $thisGroup);
            }
        }

        return $javascript;
    }

    /**
     * A rule whose operator its type does not have makes the whole search match nothing, not invalid SQL.
     *
     * @return array{
     *     base: string,
     *     join: array<string, bool>,
     *     where: string[],
     *     where_sql: string,
     *     table: array<string, string>,
     *     table_sql: string,
     *     group_sql: string,
     *     having_sql: string,
     *     parameters: array<int, mixed>,
     * }
     */
    public function to_sql(): array
    {
        $sql     = $this->searchType->getSql($this);
        $unknown = $this->findUnknownOperator();
        if ($unknown !== null) {
            debug_event(self::class, 'to_sql: ' . $unknown . ', the search matches nothing', 3);
            // the joins stay: album_disk selects and sorts on `album`.`name` through one
            $sql['where']      = ['FALSE'];
            $sql['where_sql']  = 'FALSE';
            $sql['having_sql'] = '';
            $sql['parameters'] = [];
        }

        return $sql;
    }

    /**
     * validateRequest
     *
     * Names the first problem in a request's rules, or null when every rule can be saved as sent.
     *
     * @param array<array-key, mixed> $data
     */
    public function validateRequest(array $data): ?string
    {
        $basetypes = $this->get_basetypes();
        $ruleTypes = $this->_get_rule_type_map();
        $found     = 0;
        foreach ($data as $key => $value) {
            if (preg_match('/^rule_(\d+)$/', (string) $key, $match) !== 1) {
                continue;
            }

            $found++;
            $id   = $match[1];
            $name = $this->_set_rule_name((string) $value);
            $type = $ruleTypes[$name] ?? null;
            if ($type === null) {
                return sprintf('rule_%s: unknown %s rule "%s"', $id, $this->objectType, (string) $value);
            }

            $operator = (string) ($data['rule_' . $id . '_operator'] ?? '');
            if (!ctype_digit($operator) || !isset($basetypes[$type][(int) $operator])) {
                return sprintf('rule_%s_operator: "%s" is not an operator of the %s rule', $id, $operator, $name);
            }

            if (!in_array($type, ['is_true', 'boolean', 'user_numeric'], true)) {
                $input = (string) ($data['rule_' . $id . '_input'] ?? '');
                if (trim($input) === '') {
                    return sprintf('rule_%s_input: the %s rule needs an input', $id, $name);
                }

                if (in_array($type, ['numeric', 'days', 'recent_played', 'recent_added', 'recent_updated'], true)) {
                    foreach (explode('|', $input) as $part) {
                        if (!is_numeric($part)) {
                            return sprintf('rule_%s_input: "%s" is not a number', $id, $part);
                        }
                    }
                }
            }

            $group = $data['rule_' . $id . '_group'] ?? null;
            if ($group !== null && !ctype_digit((string) $group)) {
                return sprintf('rule_%s_group: "%s" is not a group number', $id, (string) $group);
            }
        }

        if ($found === 0) {
            return 'rule_1: at least one rule is required';
        }

        foreach ($data as $key => $value) {
            if (($key === 'operator' || preg_match('/^group_\d+_operator$/', (string) $key) === 1) && !in_array(strtolower((string) $value), ['and', 'or'], true)) {
                return sprintf('%s: "%s" is not and, or', (string) $key, (string) $value);
            }
        }

        return null;
    }

    /**
     * _filter_request
     *
     * Sanitizes raw search data
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function _filter_request(array $data): array
    {
        $request = [];
        foreach ($data as $key => $value) {
            $prefix = substr($key, 0, 4);
            $value  = (string) $value;

            // 'rule_<N>_group' keeps the 'rule' prefix; 'group_<G>_operator' needs its own, or it's dropped silently
            if (($prefix === 'rule' || $prefix === 'grou') && strlen($value)) {
                $request[$key] = Dba::escape($value);
            }
        }

        // Figure out if they want an AND based search or an OR based search
        $operator            = $data['operator'] ?? '';
        $request['operator'] = match (strtolower((string) $operator)) {
            'or' => 'or',
            default => 'and',
        };
        if (array_key_exists('limit', $data)) {
            $request['limit'] = $data['limit'];
        }

        if (array_key_exists('offset', $data)) {
            $request['offset'] = $data['offset'];
        }

        if (array_key_exists('random', $data)) {
            $request['random'] = (int) $data['random'];
        }

        // Verify the type
        $search_type = strtolower($data['type'] ?? '');
        //Search::VALID_TYPES = array('song', 'album', 'album_disk', 'song_artist', 'album_artist', 'artist', 'label', 'playlist', 'podcast', 'podcast_episode', 'tag', 'user', 'video')
        switch ($search_type) {
            case 'album_artist':
            case 'album_disk':
            case 'album':
            case 'artist':
            case 'folder':
            case 'label':
            case 'playlist':
            case 'podcast_episode':
            case 'podcast':
            case 'song_artist':
            case 'song':
            case 'tag':  // for Genres
            case 'user':
            case 'video':
                $request['type'] = $search_type;
                break;
            case 'genre':
                $request['type'] = 'tag';
                break;
            default:
                debug_event(self::class, sprintf("_filter_request: search_type '%s' reset to: song", $search_type), 5);
                $request['type'] = 'song';
                break;
        }

        return $request;
    }

    /**
     * _get_rule_boolean
     *
     * True or false generic searches
     * @return array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: string[],
     *     title:string
     * }
     */
    private function _get_rule_boolean(string $name, string $label, string $type = 'boolean', string $group = ''): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => $type,
            'widget' => [
                'input',
                'hidden',
            ],
            'title' => $group,
        ];
    }

    /**
     * _get_rule_date
     *
     * Generic date searches rules
     * @return array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: string[],
     *     title:string
     * }
     */
    private function _get_rule_date(string $name, string $label, string $group = ''): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'date',
            'widget' => [
                'input',
                'date',
            ],
            'title' => $group,
        ];
    }

    /**
     * _get_rule_numeric
     *
     * Generic integer searches rules
     * @return array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: string[],
     *     title:string
     * }
     */
    private function _get_rule_numeric(string $name, string $label, string $type = 'numeric', string $group = ''): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => $type,
            'widget' => [
                'input',
                'number',
            ],
            'title' => $group,
        ];
    }

    /**
     * _get_rule_select
     *
     * Generic rule to select from a list
     * @param string[] $array
     * @return array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array{
     *         string,
     *         string[]
     *     },
     *     title:string
     * }
     */
    private function _get_rule_select(string $name, string $label, string $type, array $array, string $group = ''): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => $type,
            'widget' => [
                'select',
                $array,
            ],
            'title' => $group,
        ];
    }

    /**
     * _get_rule_text
     *
     * Generic text rules
     * @return array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: string[],
     *     title:string
     * }
     */
    private function _get_rule_text(string $name, string $label, string $group = ''): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'text',
            'widget' => [
                'input',
                'text',
            ],
            'title' => $group,
        ];
    }

    /**
     * _get_rule_type_map
     *
     * Build the name => type lookup from the rules offered for this object type
     * @return array<string, string>
     */
    private function _get_rule_type_map(): array
    {
        if ($this->rule_type_map === null) {
            $this->rule_type_map = [];
            foreach ($this->get_rule_types() as $ruleType) {
                $this->rule_type_map[$ruleType['name']] = $ruleType['type'];
            }
        }

        return $this->rule_type_map;
    }

    /**
     * _get_types_album
     *
     * this is where all the available rules for albums are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_album(): array
    {
        $rule_type = [];

        $t_album_data = T_('Album Data');
        $rule_type[]  = $this->_get_rule_text('title', T_('Title'), $t_album_data);
        $rule_type[]  = $this->_get_rule_text('album_artist', T_('Album Artist'), $t_album_data);
        $rule_type[]  = $this->_get_rule_text('song_artist', T_('Song Artist'), $t_album_data);
        $rule_type[]  = $this->_get_rule_text('song', T_('Song Title'), $t_album_data);
        $rule_type[]  = $this->_get_rule_numeric('year', T_('Year'), 'numeric', $t_album_data);
        $rule_type[]  = $this->_get_rule_numeric('original_year', T_('Original Year'), 'numeric', $t_album_data);
        $rule_type[]  = $this->_get_rule_numeric('time', T_('Length (in minutes)'), 'numeric', $t_album_data);
        $rule_type[]  = $this->_get_rule_text('release_type', T_('Release Type'), $t_album_data);
        $rule_type[]  = $this->_get_rule_text('release_status', T_('Release Status'), $t_album_data);
        $rule_type[]  = $this->_get_rule_text('version', T_('Release Comment'), $t_album_data);
        $rule_type[]  = $this->_get_rule_text('barcode', T_('Barcode'), $t_album_data);
        $rule_type[]  = $this->_get_rule_text('catalog_number', T_('Catalog Number'), $t_album_data);
        $rule_type[]  = $this->_get_rule_numeric('disk_count', T_('Disk Count'), 'numeric', $t_album_data);
        $rule_type[]  = $this->_get_rule_numeric('song_count', T_('Song Count'), 'numeric', $t_album_data);
        $rule_type[]  = $this->_get_rule_numeric('id', T_('Database ID'), 'numeric', $t_album_data);

        if (AmpConfig::get('ratings')) {
            $t_ratings   = T_('Ratings');
            $rule_type[] = $this->_get_rule_select('myrating', T_('My Rating'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('rating', T_('Rating (Average)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('songrating', T_('My Rating (Song)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('artistrating', T_('My Rating (Artist)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_song', T_('My Favorite Songs'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_album', T_('My Favorite Albums'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_artist', T_('My Favorite Artists'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_song', T_('Song popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_album', T_('Album popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_artist', T_('Artist popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_text('favorite', T_('Favorites'), $t_ratings);
            $users       = $this->getUserRepository()->getValidArray();
            $rule_type[] = $this->_get_rule_select('other_user', T_('Another User'), 'user_numeric', $users, $t_ratings);
        }

        $t_play_data = T_('Play History');
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('played_times', T_('# Played'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('skipped_times', T_('# Skipped'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('played_or_skipped_times', T_('# Played or Skipped'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play', T_('My Last Play'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip', T_('My Last Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip', T_('My Last Play or Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_song', T_('My Last Play (Song)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip_song', T_('My Last Skip (Song)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip_song', T_('My Last Play or Skip (Song)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_artist', T_('My Last Play (Artist)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip_artist', T_('My Last Skip (Artist)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip_artist', T_('My Last Play or Skip (Artist)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('played', T_('Played'), 'boolean', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('myplayed', T_('Played by Me'), 'boolean', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('myplayedartist', T_('Played by Me (Artist)'), 'boolean', $t_play_data);
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('myplayed_times', T_('# Played by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('myskipped_times', T_('# Skipped by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('myplayed_or_skipped_times', T_('# Played or Skipped by Me'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('recent_played', T_('Recently Played'), 'recent_played', $t_play_data);

        $t_genre     = T_('Genre');
        $rule_type[] = $this->_get_rule_text('genre', $t_genre, $t_genre);
        $rule_type[] = $this->_get_rule_text('mood', T_('Mood'), $t_genre);
        $rule_type[] = $this->_get_rule_text('song_genre', T_('Song Genre'), $t_genre);
        $rule_type[] = $this->_get_rule_boolean('no_genre', T_('No Genre'), 'is_true', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_song', T_('Song Count (Genre)'), 'numeric', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_album', T_('Album Count (Genre)'), 'numeric', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_artist', T_('Artist Count (Genre)'), 'numeric', $t_genre);

        $t_playlists = T_('Playlists');
        $playlists   = Playlist::get_playlist_array($this->user);
        if ($playlists !== []) {
            $rule_type[] = $this->_get_rule_select('playlist', T_('Playlist'), 'boolean_subsearch', $playlists, $t_playlists);
        }

        $playlists = self::get_search_array($this->user);
        if ($playlists !== []) {
            $rule_type[] = $this->_get_rule_select('smartplaylist', T_('Smart Playlist'), 'boolean_subsearch', $playlists, $t_playlists);
        }

        $rule_type[] = $this->_get_rule_text('playlist_name', T_('Playlist Name'), $t_playlists);

        $t_file_data = T_('File Data');
        $rule_type[] = $this->_get_rule_text('file', T_('Filename'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('added', T_('Date Added'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('updated', T_('Date Updated'), $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('has_image', T_('Local Image'), 'boolean', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('enabled', T_('Enabled'), 'boolean', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('image_width', T_('Image Width'), 'numeric', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('image_height', T_('Image Height'), 'numeric', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('recent_added', T_('Recently Added'), 'recent_added', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_added', T_('Added'), 'days', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_updated', T_('Updated'), 'days', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('possible_duplicate', T_('Possible Duplicate'), 'is_true', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('duplicate_tracks', T_('Duplicate Album Tracks'), 'is_true', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('duplicate_mbid_group', T_('Duplicate MusicBrainz Release Group'), 'is_true', $t_file_data);

        $catalogs = [];
        foreach (Catalog::get_catalogs('music', $this->user) as $catid) {
            $catalog = Catalog::create_from_id($catid);
            if (!$catalog instanceof Catalog || !$catalog->name) {
                break;
            }

            $catalogs[$catid] = $catalog->name;
        }

        if ($catalogs !== []) {
            $rule_type[] = $this->_get_rule_select('catalog', T_('Catalog'), 'boolean_numeric', $catalogs, $t_file_data);
        }

        $t_musicbrainz = T_('MusicBrainz');
        $rule_type[]   = $this->_get_rule_text('mbid', T_('MusicBrainz ID'), $t_musicbrainz);
        $rule_type[]   = $this->_get_rule_text('mbid_artist', T_('MusicBrainz ID (Artist)'), $t_musicbrainz);
        $rule_type[]   = $this->_get_rule_text('mbid_song', T_('MusicBrainz ID (Song)'), $t_musicbrainz);

        return $rule_type;
    }

    /**
     * _get_types_artist
     *
     * this is where all the available rules for artists are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_artist(): array
    {
        $rule_type = [];

        $t_artist_data = T_('Artist Data');
        $rule_type[]   = $this->_get_rule_text('title', T_('Name'), $t_artist_data);
        $rule_type[]   = $this->_get_rule_text('album', T_('Album Title'), $t_artist_data);
        $rule_type[]   = $this->_get_rule_text('song', T_('Song Title'), $t_artist_data);
        $rule_type[]   = $this->_get_rule_text('summary', T_('Summary'), $t_artist_data);
        $rule_type[]   = $this->_get_rule_numeric('yearformed', T_('Year Formed'), 'numeric', $t_artist_data);
        $rule_type[]   = $this->_get_rule_text('placeformed', T_('Place Formed'), $t_artist_data);
        $rule_type[]   = $this->_get_rule_numeric('time', T_('Length (in minutes)'), 'numeric', $t_artist_data);
        $rule_type[]   = $this->_get_rule_numeric('album_count', T_('Album Count'), 'numeric', $t_artist_data);
        $rule_type[]   = $this->_get_rule_numeric('song_count', T_('Song Count'), 'numeric', $t_artist_data);
        $rule_type[]   = $this->_get_rule_numeric('id', T_('Database ID'), 'numeric', $t_artist_data);

        if (AmpConfig::get('ratings')) {
            $t_ratings   = T_('Ratings');
            $rule_type[] = $this->_get_rule_select('myrating', T_('My Rating'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('rating', T_('Rating (Average)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('songrating', T_('My Rating (Song)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('albumrating', T_('My Rating (Album)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_song', T_('My Favorite Songs'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_album', T_('My Favorite Albums'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_artist', T_('My Favorite Artists'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_song', T_('Song popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_album', T_('Album popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_artist', T_('Artist popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_text('favorite', T_('Favorites'), $t_ratings);
            $users       = $this->getUserRepository()->getValidArray();
            $rule_type[] = $this->_get_rule_select('other_user', T_('Another User'), 'user_numeric', $users, $t_ratings);
        }

        $t_play_data = T_('Play History');
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('played_times', T_('# Played'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('skipped_times', T_('# Skipped'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('played_or_skipped_times', T_('# Played or Skipped'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play', T_('My Last Play'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip', T_('My Last Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip', T_('My Last Play or Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_song', T_('My Last Play (Song)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip_song', T_('My Last Skip (Song)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip_song', T_('My Last Play or Skip (Song)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_album', T_('My Last Play (Album)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip_album', T_('My Last Skip (Album)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip_album', T_('My Last Play or Skip (Album)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('played', T_('Played'), 'boolean', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('myplayed', T_('Played by Me'), 'boolean', $t_play_data);
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('myplayed_times', T_('# Played by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('myskipped_times', T_('# Skipped by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('myplayed_or_skipped_times', T_('# Played or Skipped by Me'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('recent_played', T_('Recently Played'), 'recent_played', $t_play_data);

        $t_genre     = T_('Genre');
        $rule_type[] = $this->_get_rule_text('genre', $t_genre, $t_genre);
        $rule_type[] = $this->_get_rule_text('mood', T_('Mood'), $t_genre);
        $rule_type[] = $this->_get_rule_text('song_genre', T_('Song Genre'), $t_genre);
        $rule_type[] = $this->_get_rule_boolean('no_genre', T_('No Genre'), 'is_true', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_song', T_('Song Count (Genre)'), 'numeric', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_album', T_('Album Count (Genre)'), 'numeric', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_artist', T_('Artist Count (Genre)'), 'numeric', $t_genre);

        $t_playlists = T_('Playlists');
        $playlists   = Playlist::get_playlist_array($this->user);
        if ($playlists !== []) {
            $rule_type[] = $this->_get_rule_select('playlist', T_('Playlist'), 'boolean_subsearch', $playlists, $t_playlists);
        }

        $rule_type[] = $this->_get_rule_text('playlist_name', T_('Playlist Name'), $t_playlists);

        $t_file_data = T_('File Data');
        $rule_type[] = $this->_get_rule_text('file', T_('Filename'), $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('has_image', T_('Local Image'), 'boolean', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('enabled', T_('Enabled'), 'boolean', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('image_width', T_('Image Width'), 'numeric', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('image_height', T_('Image Height'), 'numeric', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_added', T_('Added'), 'days', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('possible_duplicate', T_('Possible Duplicate'), 'is_true', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('possible_duplicate_album', T_('Possible Duplicate Albums'), 'is_true', $t_file_data);

        $catalogs = [];
        foreach (Catalog::get_catalogs('music', $this->user) as $catid) {
            $catalog = Catalog::create_from_id($catid);
            if (!$catalog instanceof Catalog || !$catalog->name) {
                break;
            }

            $catalogs[$catid] = $catalog->name;
        }

        if ($catalogs !== []) {
            $rule_type[] = $this->_get_rule_select('catalog', T_('Catalog'), 'boolean_numeric', $catalogs, $t_file_data);
        }

        $t_musicbrainz = T_('MusicBrainz');
        $rule_type[]   = $this->_get_rule_text('mbid', T_('MusicBrainz ID'), $t_musicbrainz);
        $rule_type[]   = $this->_get_rule_text('mbid_album', T_('MusicBrainz ID (Album)'), $t_musicbrainz);
        $rule_type[]   = $this->_get_rule_text('mbid_song', T_('MusicBrainz ID (Song)'), $t_musicbrainz);

        return $rule_type;
    }

    /**
     * _get_types_folder
     *
     * this is where all the available rules for folders are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_folder(): array
    {
        $rule_type = [];

        $t_folder    = T_('Folder');
        $rule_type[] = $this->_get_rule_text('title', T_('Name'), $t_folder);
        $rule_type[] = $this->_get_rule_text('path', T_('Path'), $t_folder);
        $rule_type[] = $this->_get_rule_numeric('time', T_('Length (in minutes)'), 'numeric', $t_folder);
        $rule_type[] = $this->_get_rule_numeric('object_count', T_('# Items'), 'numeric', $t_folder);
        $rule_type[] = $this->_get_rule_boolean('playable', T_('Playable'), 'boolean', $t_folder);
        $rule_type[] = $this->_get_rule_numeric('id', T_('Database ID'), 'numeric', $t_folder);

        $catalogs = [];
        foreach (Catalog::get_catalogs('', $this->user) as $catid) {
            $catalog = Catalog::create_from_id($catid);
            if (!$catalog instanceof Catalog || !$catalog->name) {
                break;
            }

            $catalogs[$catid] = $catalog->name;
        }

        if ($catalogs !== []) {
            $rule_type[] = $this->_get_rule_select('catalog', T_('Catalog'), 'boolean_numeric', $catalogs, $t_folder);
        }

        if (AmpConfig::get('ratings')) {
            $t_ratings   = T_('Ratings');
            $rule_type[] = $this->_get_rule_select('myrating', T_('My Rating'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('rating', T_('Rating (Average)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_folder', T_('My Favorite Folders'), 'boolean', $t_ratings);
            $users       = $this->getUserRepository()->getValidArray();
            $rule_type[] = $this->_get_rule_select('other_user', T_('Another User'), 'user_numeric', $users, $t_ratings);
        }

        $t_play_data = T_('Play History');
        $rule_type[] = $this->_get_rule_numeric('played_times', T_('# Played'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('skipped_times', T_('# Skipped'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('played_or_skipped_times', T_('# Played or Skipped'), 'numeric', $t_play_data);

        $t_file_data = T_('File Data');
        $rule_type[] = $this->_get_rule_date('added', T_('Date Added'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('updated', T_('Date Updated'), $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('recent_added', T_('Recently Added'), 'recent_added', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_added', T_('Added'), 'days', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_updated', T_('Updated'), 'days', $t_file_data);

        $t_parent    = T_('Parent Folder');
        $rule_type[] = $this->_get_rule_text('parent_name', T_('Name'), $t_parent);
        $rule_type[] = $this->_get_rule_text('parent_path', T_('Path'), $t_parent);
        $rule_type[] = $this->_get_rule_numeric('parent_id', T_('Database ID'), 'numeric', $t_parent);

        return $rule_type;
    }

    /**
     * _get_types_label
     *
     * this is where all the available rules for labels are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_label(): array
    {
        $rule_type = [];

        $t_label     = T_('Label');
        $rule_type[] = $this->_get_rule_text('title', T_('Name'), $t_label);
        $rule_type[] = $this->_get_rule_text('category', T_('Category'), $t_label);
        $rule_type[] = $this->_get_rule_numeric('id', T_('Database ID'), 'numeric', $t_label);

        return $rule_type;
    }

    /**
     * _get_types_playlist
     *
     * this is where all the available rules for playlists are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_playlist(): array
    {
        $rule_type = [];

        $t_playlist  = T_('Playlist');
        $rule_type[] = $this->_get_rule_text('title', T_('Name'), $t_playlist);

        $playlist_types = [
            0 => T_('public'),
            1 => T_('private'),
        ];
        $rule_type[] = $this->_get_rule_select('type', T_('Type'), 'boolean_numeric', $playlist_types, $t_playlist);
        $users       = $this->getUserRepository()->getValidArray();
        // owner compares against `playlist`.`user` so it needs the is/is not operators, not the rating ones in user_numeric
        $rule_type[] = $this->_get_rule_select('owner', T_('Owner'), 'boolean_numeric', $users, $t_playlist);
        $rule_type[] = $this->_get_rule_numeric('id', T_('Database ID'), 'numeric', $t_playlist);

        return $rule_type;
    }

    /**
     * _get_types_podcast
     *
     * this is where all the available rules for podcasts are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_podcast(): array
    {
        $rule_type = [];

        $t_podcasts  = T_('Podcast');
        $rule_type[] = $this->_get_rule_text('title', T_('Name'), $t_podcasts);
        $rule_type[] = $this->_get_rule_numeric('episode_count', T_('Episode Count'), 'numeric', $t_podcasts);
        $rule_type[] = $this->_get_rule_numeric('id', T_('Database ID'), 'numeric', $t_podcasts);

        $t_podcast_episodes = T_('Podcast Episodes');
        $rule_type[]        = $this->_get_rule_text('podcast_episode', T_('Podcast Episode'), $t_podcast_episodes);
        $episode_states     = [
            0 => T_('skipped'),
            1 => T_('pending'),
            2 => T_('completed'),
        ];
        $rule_type[] = $this->_get_rule_select('state', T_('Status'), 'boolean_numeric', $episode_states, $t_podcast_episodes);
        $rule_type[] = $this->_get_rule_numeric('time', T_('Length (in minutes)'), 'numeric', $t_podcast_episodes);

        if (AmpConfig::get('ratings')) {
            $t_ratings   = T_('Ratings');
            $rule_type[] = $this->_get_rule_select('myrating', T_('My Rating'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('rating', T_('Rating (Average)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('podcastrating', T_('My Rating (Podcast)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('podcast_episoderating', T_('My Rating (Podcast Episode)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_podcast', T_('My Favorite Podcasts'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_podcast_episode', T_('My Favorite Podcast Episodes'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_podcast', T_('Podcast popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_podcast_episode', T_('Podcast Episode popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_text('favorite', T_('Favorites'), $t_ratings);
            $users       = $this->getUserRepository()->getValidArray();
            $rule_type[] = $this->_get_rule_select('other_user', T_('Another User'), 'user_numeric', $users, $t_ratings);
        }

        $t_play_data = T_('Play History');
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('played_times', T_('# Played'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('skipped_times', T_('# Skipped'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('played_or_skipped_times', T_('# Played or Skipped'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play', T_('My Last Play'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip', T_('My Last Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip', T_('My Last Play or Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('played', T_('Played'), 'boolean', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('myplayed', T_('Played by Me'), 'boolean', $t_play_data);
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('myplayed_times', T_('# Played by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('myskipped_times', T_('# Skipped by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('myplayed_or_skipped_times', T_('# Played or Skipped by Me'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('recent_played', T_('Recently Played'), 'recent_played', $t_play_data);

        $t_file_data = T_('File Data');
        $rule_type[] = $this->_get_rule_text('file', T_('Filename'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('pubdate', T_('Publication Date'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('added', T_('Date Added'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('updated', T_('Date Updated'), $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_added', T_('Added'), 'days', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_updated', T_('Updated'), 'days', $t_file_data);

        return $rule_type;
    }

    /**
     * _get_types_podcast_episode
     *
     * this is where all the available rules for podcast_episodes are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_podcast_episode(): array
    {
        $rule_type = [];

        $t_podcast_episodes = T_('Podcast Episode');
        $rule_type[]        = $this->_get_rule_text('title', T_('Name'), $t_podcast_episodes);
        $rule_type[]        = $this->_get_rule_text('podcast', T_('Podcast'), $t_podcast_episodes);
        $episode_states     = [
            0 => T_('skipped'),
            1 => T_('pending'),
            2 => T_('completed'),
        ];
        $rule_type[] = $this->_get_rule_select('state', T_('Status'), 'boolean_numeric', $episode_states, $t_podcast_episodes);
        $rule_type[] = $this->_get_rule_numeric('time', T_('Length (in minutes)'), 'numeric', $t_podcast_episodes);
        $rule_type[] = $this->_get_rule_numeric('id', T_('Database ID'), 'numeric', $t_podcast_episodes);

        if (AmpConfig::get('ratings')) {
            $t_ratings   = T_('Ratings');
            $rule_type[] = $this->_get_rule_select('myrating', T_('My Rating'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('rating', T_('Rating (Average)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('podcastrating', T_('My Rating (Podcast)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('podcast_episoderating', T_('My Rating (Podcast Episode)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_podcast', T_('My Favorite Podcasts'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_podcast_episode', T_('My Favorite Podcast Episodes'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_podcast', T_('Podcast popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_podcast_episode', T_('Podcast Episode popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_text('favorite', T_('Favorites'), $t_ratings);
            $users       = $this->getUserRepository()->getValidArray();
            $rule_type[] = $this->_get_rule_select('other_user', T_('Another User'), 'user_numeric', $users, $t_ratings);
        }

        $t_play_data = T_('Play History');
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('played_times', T_('# Played'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('skipped_times', T_('# Skipped'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('played_or_skipped_times', T_('# Played or Skipped'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play', T_('My Last Play'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip', T_('My Last Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip', T_('My Last Play or Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('played', T_('Played'), 'boolean', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('myplayed', T_('Played by Me'), 'boolean', $t_play_data);
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('myplayed_times', T_('# Played by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('myskipped_times', T_('# Skipped by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('myplayed_or_skipped_times', T_('# Played or Skipped by Me'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('recent_played', T_('Recently Played'), 'recent_played', $t_play_data);

        $t_file_data = T_('File Data');
        $rule_type[] = $this->_get_rule_text('file', T_('Filename'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('pubdate', T_('Publication Date'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('added', T_('Date Added'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('updated', T_('Date Updated'), $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_added', T_('Added'), 'days', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_updated', T_('Updated'), 'days', $t_file_data);

        return $rule_type;
    }

    /**
     * _get_types_song
     *
     * this is where all the available rules for songs are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_song(): array
    {
        $rule_type = [];

        $rule_type[] = $this->_get_rule_text('anywhere', T_('Any searchable text'));

        $rule_type[] = $this->_get_rule_boolean('none', T_('None'), 'is_true');

        $t_song_data = T_('Song Data');
        $rule_type[] = $this->_get_rule_text('title', T_('Title'), $t_song_data);
        $rule_type[] = $this->_get_rule_text('album', T_('Album Title'), $t_song_data);
        $rule_type[] = $this->_get_rule_text('song_artist', T_('Song Artist'), $t_song_data);
        $rule_type[] = $this->_get_rule_text('album_artist', T_('Album Artist'), $t_song_data);
        $rule_type[] = $this->_get_rule_text('composer', T_('Composer'), $t_song_data);
        $rule_type[] = $this->_get_rule_numeric('track', T_('Track'), 'numeric', $t_song_data);
        $rule_type[] = $this->_get_rule_numeric('year', T_('Year'), 'numeric', $t_song_data);
        $rule_type[] = $this->_get_rule_numeric('time', T_('Length (in minutes)'), 'numeric', $t_song_data);
        $rule_type[] = $this->_get_rule_numeric('bpm', T_('BPM'), 'numeric', $t_song_data);
        $rule_type[] = $this->_get_rule_text('label', T_('Label'), $t_song_data);
        $rule_type[] = $this->_get_rule_text('comment', T_('Comment'), $t_song_data);
        $rule_type[] = $this->_get_rule_text('lyrics', T_('Lyrics'), $t_song_data);
        $rule_type[] = $this->_get_rule_numeric('id', T_('Database ID'), 'numeric', $t_song_data);

        if (AmpConfig::get('ratings')) {
            $t_ratings   = T_('Ratings');
            $rule_type[] = $this->_get_rule_select('myrating', T_('My Rating'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('rating', T_('Rating (Average)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('albumrating', T_('My Rating (Album)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_select('artistrating', T_('My Rating (Artist)'), 'numeric', $this->stars, $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_song', T_('My Favorite Songs'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_album', T_('My Favorite Albums'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_boolean('my_flagged_artist', T_('My Favorite Artists'), 'boolean', $t_ratings);
            $rule_type[] = $this->_get_rule_text('favorite', T_('Favorites'), $t_ratings);
            $rule_type[] = $this->_get_rule_text('favorite_album', T_('Favorites (Album)'), $t_ratings);
            $rule_type[] = $this->_get_rule_text('favorite_artist', T_('Favorites (Artist)'), $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_song', T_('Song popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_album', T_('Album popularity score'), 'numeric', $t_ratings);
            $rule_type[] = $this->_get_rule_numeric('weight_artist', T_('Artist popularity score'), 'numeric', $t_ratings);
            $users       = $this->getUserRepository()->getValidArray();
            $rule_type[] = $this->_get_rule_select('other_user', T_('Another User'), 'user_numeric', $users, $t_ratings);
            $rule_type[] = $this->_get_rule_select('other_user_album', T_('Another User (Album)'), 'user_numeric', $users, $t_ratings);
            $rule_type[] = $this->_get_rule_select('other_user_artist', T_('Another User (Artist)'), 'user_numeric', $users, $t_ratings);
        }

        $t_play_data = T_('Play History');
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('played_times', T_('# Played'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('skipped_times', T_('# Skipped'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('played_or_skipped_times', T_('# Played or Skipped'), 'numeric', $t_play_data);
        /* HINT: Percentage of (Times Played / Times skipped) * 100 */
        $rule_type[] = $this->_get_rule_numeric('play_skip_ratio', T_('Played/Skipped ratio'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play', T_('My Last Play'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip', T_('My Last Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip', T_('My Last Play or Skip'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_album', T_('My Last Play (Album)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip_album', T_('My Last Skip (Album)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip_album', T_('My Last Play or Skip (Album)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_artist', T_('My Last Play (Artist)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_skip_artist', T_('My Last Skip (Artist)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('last_play_or_skip_artist', T_('My Last Play or Skip (Artist)'), 'days', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('played', T_('Played'), 'boolean', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('myplayed', T_('Played by Me'), 'boolean', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('myplayedalbum', T_('Played by Me (Album)'), 'boolean', $t_play_data);
        $rule_type[] = $this->_get_rule_boolean('myplayedartist', T_('Played by Me (Artist)'), 'boolean', $t_play_data);
        /* HINT: Number of times object has been played */
        $rule_type[] = $this->_get_rule_numeric('myplayed_times', T_('# Played by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been skipped */
        $rule_type[] = $this->_get_rule_numeric('myskipped_times', T_('# Skipped by Me'), 'numeric', $t_play_data);
        /* HINT: Number of times object has been played OR skipped */
        $rule_type[] = $this->_get_rule_numeric('myplayed_or_skipped_times', T_('# Played or Skipped by Me'), 'numeric', $t_play_data);
        $rule_type[] = $this->_get_rule_numeric('recent_played', T_('Recently Played'), 'recent_played', $t_play_data);

        $t_genre     = T_('Genre');
        $rule_type[] = $this->_get_rule_text('genre', $t_genre, $t_genre);
        $rule_type[] = $this->_get_rule_text('mood', T_('Mood'), $t_genre);
        $rule_type[] = $this->_get_rule_text('album_genre', T_('Album Genre'), $t_genre);
        $rule_type[] = $this->_get_rule_text('artist_genre', T_('Artist Genre'), $t_genre);
        $rule_type[] = $this->_get_rule_boolean('no_genre', T_('No Genre'), 'is_true', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_song', T_('Song Count (Genre)'), 'numeric', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_album', T_('Album Count (Genre)'), 'numeric', $t_genre);
        $rule_type[] = $this->_get_rule_numeric('genre_count_artist', T_('Artist Count (Genre)'), 'numeric', $t_genre);

        $t_playlists = T_('Playlists');
        $playlists   = Playlist::get_playlist_array($this->user);
        if ($playlists !== []) {
            $rule_type[] = $this->_get_rule_select('playlist', T_('Playlist'), 'boolean_subsearch', $playlists, $t_playlists);
        }

        $playlists = self::get_search_array($this->user);
        if ($playlists !== []) {
            $rule_type[] = $this->_get_rule_select('smartplaylist', T_('Smart Playlist'), 'boolean_subsearch', $playlists, $t_playlists);
        }

        $rule_type[] = $this->_get_rule_text('playlist_name', T_('Playlist Name'), $t_playlists);

        $t_file_data = T_('File Data');
        $rule_type[] = $this->_get_rule_text('file', T_('Filename'), $t_file_data);

        $bitrate_array = [
            '32' => '32',
            '40' => '40',
            '48' => '48',
            '56' => '56',
            '64' => '64',
            '80' => '80',
            '96' => '96',
            '112' => '112',
            '128' => '128',
            '160' => '160',
            '192' => '192',
            '224' => '224',
            '256' => '256',
            '320' => '320',
            '640' => '640',
            '1280' => '1280',
        ];
        $rule_type[] = $this->_get_rule_select('bitrate', T_('Bitrate'), 'numeric', $bitrate_array, $t_file_data);
        $rule_type[] = $this->_get_rule_date('added', T_('Date Added'), $t_file_data);
        $rule_type[] = $this->_get_rule_date('updated', T_('Date Updated'), $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('enabled', T_('Enabled'), 'boolean', $t_file_data);
        if (AmpConfig::get('licensing')) {
            $licenses = iterator_to_array(
                $this->getLicenseRepository()->getList(false)
            );
            $rule_type[] = $this->_get_rule_select('license', T_('Music License'), 'boolean_numeric', $licenses, $t_file_data);
            $rule_type[] = $this->_get_rule_boolean('no_license', T_('No Music License'), 'is_true', $t_file_data);
        }

        $rule_type[] = $this->_get_rule_numeric('recent_added', T_('Recently Added'), 'recent_added', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('recent_updated', T_('Recently Updated'), 'recent_updated', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_added', T_('Added'), 'days', $t_file_data);
        $rule_type[] = $this->_get_rule_numeric('days_updated', T_('Updated'), 'days', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('possible_duplicate', T_('Possible Duplicate'), 'is_true', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('duplicate_tracks', T_('Duplicate Album Tracks'), 'is_true', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('possible_duplicate_album', T_('Possible Duplicate Albums'), 'is_true', $t_file_data);
        $rule_type[] = $this->_get_rule_boolean('orphaned_album', T_('Orphaned Album'), 'is_true', $t_file_data);

        $catalogs = [];
        foreach (Catalog::get_catalogs('music', $this->user) as $catid) {
            $catalog = Catalog::create_from_id($catid);
            if (!$catalog instanceof Catalog || !$catalog->name) {
                break;
            }

            $catalogs[$catid] = $catalog->name;
        }

        if ($catalogs !== []) {
            $rule_type[] = $this->_get_rule_select('catalog', T_('Catalog'), 'boolean_numeric', $catalogs, $t_file_data);
        }

        // can't read the file from the db if it's stored on the disk
        if (!AmpConfig::get('album_art_store_disk')) {
            $rule_type[] = $this->_get_rule_boolean('waveform', T_('Waveform'), 'boolean', $t_file_data);
        }

        $t_musicbrainz = T_('MusicBrainz');
        $rule_type[]   = $this->_get_rule_text('mbid', T_('MusicBrainz ID'), $t_musicbrainz);
        $rule_type[]   = $this->_get_rule_text('mbid_album', T_('MusicBrainz ID (Album)'), $t_musicbrainz);
        $rule_type[]   = $this->_get_rule_text('mbid_artist', T_('MusicBrainz ID (Artist)'), $t_musicbrainz);

        if (AmpConfig::get('enable_custom_metadata')) {
            $rule_type[] = [
                'name' => 'metadata',
                'label' => 'Metadata',
                'type' => 'multiple',
                // what the song edit form shows: a disabled or private field is not offered either
                'subtypes' => array_diff(
                    iterator_to_array($this->getMetadataFieldRepository()->getPropertyList(true)),
                    $this->getMetadataManager()->getDisabledMetadataFields()
                ),
                'widget' => [
                    'subtypes',
                    [
                        'input',
                        'text',
                    ],
                ],
                'title' => 'Metadata'];
        }

        return $rule_type;
    }

    /**
     * _get_types_tag
     *
     * this is where all the available rules for Genres are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_tag(): array
    {
        $rule_type = [];

        $rule_type[] = $this->_get_rule_text('title', T_('Genre'));
        $rule_type[] = $this->_get_rule_numeric('album_count', T_('Album Count'));
        $rule_type[] = $this->_get_rule_numeric('artist_count', T_('Artist Count'));
        $rule_type[] = $this->_get_rule_numeric('song_count', T_('Song Count'));
        if (AmpConfig::get('video')) {
            $rule_type[] = $this->_get_rule_numeric('video_count', T_('Video Count'));
        }

        return $rule_type;
    }

    /**
     * _get_types_user
     *
     * this is where all the available rules for users are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_user(): array
    {
        $rule_type = [
            $this->_get_rule_text('name', T_('Name')),
            $this->_get_rule_text('username', T_('Username')),
            $this->_get_rule_text('fullname', T_('Full Name')),
        ];
        if (UserQuery::isAdmin($this->search_user->getId())) {
            $rule_type[] = $this->_get_rule_text('email', T_('E-mail'));
        }

        return $rule_type;
    }

    /**
     * _get_types_video
     *
     * this is where all the available rules for videos are defined
     * @return array<int, array{
     *     name: string,
     *     label: string,
     *     type: string,
     *     widget: array<int, string|array<array-key, string>>,
     *     title: string
     * }>
     */
    private function _get_types_video(): array
    {
        return [$this->_get_rule_text('file', T_('Filename'))];
    }

    /**
     * Renames every rule to its canonical alias, recursing into a group wrapper's own rules so a saved
     * grouped search doesn't crash on the group wrapper's missing integer key `0`.
     */
    private function _normalizeRuleNames(): void
    {
        foreach ($this->rules as $index => $rule) {
            if (array_key_exists('rules', $rule)) {
                foreach ($rule['rules'] as $innerIndex => $innerRule) {
                    $this->rules[$index]['rules'][$innerIndex][0] = $this->_set_rule_name($innerRule[0]);
                }
            } else {
                $this->rules[$index][0] = $this->_set_rule_name($rule[0]);
            }
        }
    }

    /**
     * @see search.js SearchRow.add(ruleType, operator, input, subtype, groupId)
     * @param array<int, mixed> $rule
     */
    private function _rule_to_js(array $rule, int $groupID): string
    {
        return '<script>SearchRow.add("' . scrub_out($rule[0]) . '","' . scrub_out($rule[1]) . '","' . scrub_out($rule[2]) . '", "' . scrub_out($rule[3] ?? '') . '", ' . $groupID . '); </script>';
    }

    /**
     * _set_rule_name
     *
     * Validate the rule name
     */
    private function _set_rule_name(string $name): string
    {
        // check that the rule you sent is not an alias (needed for pulling details from the rule)
        switch ($this->objectType) {
            case 'song':
                switch ($name) {
                    case 'name':
                    case 'song':
                    case 'song_title':
                        $name = 'title';
                        break;
                    case 'album_title':
                        $name = 'album';
                        break;
                    case 'album_artist_title':
                        $name = 'album_artist';
                        break;
                    case 'artist':
                    case 'artist_title':
                    case 'song_artist_title':
                        $name = 'song_artist';
                        break;
                    case 'tag':
                    case 'song_tag':
                    case 'song_genre':
                        $name = 'genre';
                        break;
                    case 'genre_count':
                        $name = 'genre_count_song';
                        break;
                    case 'album_tag':
                        $name = 'album_genre';
                        break;
                    case 'artist_tag':
                        $name = 'artist_genre';
                        break;
                    case 'no_tag':
                        $name = 'no_genre';
                        break;
                    case 'mbid_song':
                        $name = 'mbid';
                        break;
                    case 'my_flagged':
                    case 'myflagged':
                    case 'myflagged_song':
                        $name = 'my_flagged_song';
                        break;
                    case 'myflagged_album':
                        $name = 'my_flagged_album';
                        break;
                    case 'myflagged_artist':
                        $name = 'my_flagged_artist';
                        break;
                }

                break;
            case 'album':
            case 'album_disk':
                switch ($name) {
                    case 'name':
                    case 'album':
                    case 'album_title':
                        $name = 'title';
                        break;
                    case 'song_title':
                        $name = 'song';
                        break;
                    case 'artist':
                    case 'album_artist_title':
                    case 'artist_title':
                        $name = 'album_artist';
                        break;
                    case 'tag':
                    case 'album_tag':
                    case 'album_genre':
                        $name = 'genre';
                        break;
                    case 'song_tag':
                        $name = 'song_genre';
                        break;
                    case 'genre_count':
                        $name = 'genre_count_album';
                        break;
                    case 'no_tag':
                        $name = 'no_genre';
                        break;
                    case 'mbid_album':
                        $name = 'mbid';
                        break;
                    case 'possible_duplicate_album':
                        $name = 'possible_duplicate';
                        break;
                    case 'release_comment':
                    case 'subtitle':
                        $name = 'version';
                        break;
                    case 'myflagged_song':
                        $name = 'my_flagged_song';
                        break;
                    case 'my_flagged':
                    case 'myflagged':
                    case 'myflagged_album':
                        $name = 'my_flagged_album';
                        break;
                    case 'myflagged_artist':
                        $name = 'my_flagged_artist';
                        break;
                }

                break;
            case 'artist':
                switch ($name) {
                    case 'name':
                    case 'artist':
                    case 'artist_title':
                        $name = 'title';
                        break;
                    case 'album_title':
                        $name = 'album';
                        break;
                    case 'song_title':
                        $name = 'song';
                        break;
                    case 'tag':
                    case 'artist_tag':
                    case 'artist_genre':
                        $name = 'genre';
                        break;
                    case 'song_tag':
                        $name = 'song_genre';
                        break;
                    case 'genre_count':
                        $name = 'genre_count_artist';
                        break;
                    case 'no_tag':
                        $name = 'no_genre';
                        break;
                    case 'mbid_artist':
                        $name = 'mbid';
                        break;
                    case 'myflagged_song':
                        $name = 'my_flagged_song';
                        break;
                    case 'myflagged_album':
                        $name = 'my_flagged_album';
                        break;
                    case 'my_flagged':
                    case 'myflagged':
                    case 'myflagged_artist':
                        $name = 'my_flagged_artist';
                        break;
                }

                break;
            case 'podcast':
                switch ($name) {
                    case 'name':
                        $name = 'title';
                        break;
                    case 'podcast_episode_title':
                        $name = 'podcast_episode';
                        break;
                    case 'status':
                        $name = 'state';
                        break;
                }

                break;
            case 'podcast_episode':
                switch ($name) {
                    case 'name':
                        $name = 'title';
                        break;
                    case 'podcast_title':
                        $name = 'podcast';
                        break;
                    case 'status':
                        $name = 'state';
                        break;
                }

                break;
            case 'genre':
            case 'tag':
            case 'label':
            case 'playlist':
                if ($name === 'name') {
                    $name = 'title';
                }

                break;
        }

        //debug_event(self::class, '__get_rule_name: ' . $name, 5);

        return $name;
    }

    /**
     * Names the first rule, groups included, whose operator is not one of its type's.
     */
    private function findUnknownOperator(): ?string
    {
        $basetypes = $this->get_basetypes();
        foreach ($this->rules as $rule) {
            $tuples = [$rule];
            if (array_key_exists('rules', $rule)) {
                $tuples = $rule['rules'];
            }

            foreach ($tuples as $tuple) {
                $type = $this->get_rule_type_by_name((string) $tuple[0]);
                // the SQL skips an unknown rule, so its operator is never written
                if ($type !== null && !in_array((string) $tuple[1], array_column($basetypes[$type], 'name'), true)) {
                    return sprintf('"%s" is not an operator of the %s rule', (string) $tuple[1], (string) $tuple[0]);
                }
            }
        }

        return null;
    }

    /**
     * @deprecated
     */
    private function getLicenseRepository(): LicenseRepositoryInterface
    {
        global $dic;

        return $dic->get(LicenseRepositoryInterface::class);
    }

    /**
     * @deprecated inject dependency
     */
    private function getMetadataFieldRepository(): MetadataFieldRepositoryInterface
    {
        global $dic;

        return $dic->get(MetadataFieldRepositoryInterface::class);
    }

    /**
     * @deprecated inject dependency
     */
    private function getMetadataManager(): MetadataManagerInterface
    {
        global $dic;

        return $dic->get(MetadataManagerInterface::class);
    }

    /**
     * @deprecated inject dependency
     */
    private function getSearchRepository(): SearchRepositoryInterface
    {
        global $dic;

        return $dic->get(SearchRepositoryInterface::class);
    }

    /**
     * @deprecated inject dependency
     */
    private function getUserRepository(): UserRepositoryInterface
    {
        global $dic;

        return $dic->get(UserRepositoryInterface::class);
    }

    /**
     * Whether `song.file_sort` exists, which a server without generated columns never gets.
     */
    private function hasFileSort(): bool
    {
        // @todo Ampache9 requires generated columns, so `file_sort` always exists and this check goes
        return self::$hasFileSort ??= Dba::has_column('song', 'file_sort');
    }
}
