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
use Ampache\Gui\Browse\ListRenderer\BrowseListContext;
use Ampache\Gui\Browse\ListRenderer\BrowseListRendererInterface;
use Ampache\Gui\Browse\ListRenderer\BrowseListRendererLocatorInterface;
use Ampache\Gui\Browse\ListRenderer\SortableBrowseListRendererInterface;
use Ampache\Module\Api\Ajax;
use Ampache\Module\Art\Art;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Statistics\Rating;
use Ampache\Module\Statistics\Userflag;
use Ampache\Module\System\AmpError;
use Ampache\Module\System\Core;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\Ui;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Broadcast;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\Folder;
use Ampache\Repository\Model\Label;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\PlaylistFolder;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\PrivateMsg;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Song_Preview;
use Ampache\Repository\Model\Tag;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\Model\Wanted;
use Override;

/**
 * Browse Class
 *
 * This handles all of the sql/filtering
 * on the data before it's thrown out to the templates
 * it also handles pulling back the object_ids and then
 * calling the correct template for the object we are displaying
 *
 */
class Browse extends Query
{
    /**
     * Browse types that lay out a multi-select checkbox column. Only these screens offer the option in the
     * view menu, and only these save a cookie for it.
     */
    public const array MULTISELECT_TYPES = [
        'playlist_media',
        'song',
    ];

    private const array BROWSE_TYPES = [
        'album_disk',
        'album',
        'artist',
        'broadcast',
        'catalog',
        'collection',
        'collection_items',
        'democratic',
        'folder',
        'genre',
        'label',
        'license_hidden',
        'license',
        'live_stream',
        'mood',
        'play_history',
        'playlist_folder_hidden',
        'playlist_folder',
        'playlist_localplay',
        'playlist_media',
        'playlist_search',
        'playlist',
        'podcast_episode',
        'podcast',
        'pvmsg',
        'share',
        'shoutbox',
        'smartplaylist',
        'song_preview',
        'song',
        'tag_hidden',
        'tag',
        'user',
        'video',
        'wanted',
    ];

    /** Browse types that can be drawn as tiles, and so remember a grid view choice per browser */
    private const array GRID_TYPES = [
        'album',
        'album_disk',
        'artist',
        'live_stream',
        'playlist',
        'podcast',
        'podcast_episode',
        'smartplaylist',
        'song',
        'video',
    ];

    /** Types whose rows read a rating/userflag/art one object at a time, so those caches get warmed in bulk */
    private const array INTERACTION_CACHE_TYPES = [
        'album',
        'album_disk',
        'artist',
        'collection',
        'folder',
        'live_stream',
        'playlist',
        'playlist_folder',
        'playlist_folder_hidden',
        'podcast',
        'podcast_episode',
        'song',
        'video',
    ];

    /** The most rows an un-paged browse may render at once, chosen to stay under a 256M PHP memory limit */
    private const int RENDER_LIMIT = 5000;

    /** Browse types that list rows rather than tiles, whatever the grid view cookie says */
    private const array ROW_TYPES = [
        'collection_items',
        'democratic',
        'genre',
        'mood',
        'play_history',
        'playlist_folder',
        'playlist_folder_hidden',
        'playlist_localplay',
        'playlist_media',
    ];

    public ?int $duration = null;

    public function __construct(
        private readonly AjaxUriRetrieverInterface $ajaxUriRetriever,
        private readonly BrowseListRendererLocatorInterface $browseListRendererLocator,
        ?int $browse_id = 0,
        ?bool $cached = true,
    ) {
        parent::__construct($browse_id, $cached);

        if (!$browse_id) {
            $this->set_use_pages(true);
            $this->set_use_alpha(false);
            $this->set_grid_view(false);
        }
    }

    /**
     * get_argument_param
     * Rebuild the show_objects argument as query string, so an ajax refresh renders the same columns
     * @param bool|array<string, mixed>|string $argument
     */
    public static function get_argument_param(bool|array|string $argument): string
    {
        if (is_array($argument)) {
            $hide_columns = (array_key_exists('hide', $argument) && is_array($argument['hide']))
                ? $argument['hide']
                : [];

            return ($hide_columns === [])
                ? ''
                : '&hide=' . implode(',', array_map(static fn($column): string => (string) scrub_in((string) $column), $hide_columns));
        }

        return ($argument)
            ? '&argument=' . scrub_in((string) $argument)
            : '';
    }

    /**
     * is_valid_type
     * Validate the browse is a type of object you can actually browse
     */
    public static function is_valid_type(string $type): bool
    {
        return in_array($type, self::BROWSE_TYPES, true);
    }

    /**
     * add_supplemental_object
     * Legacy function, need to find a better way to do that
     */
    public function add_supplemental_object(string $name, Playlist|PlaylistFolder|Search|Folder|Collection $object): bool
    {
        $_SESSION['browse']['supplemental'][$this->id][$name] = $object;

        return true;
    }

    /**
     * The id of the div this browse renders into, unique per browse so two on a page do not collide.
     */
    public function get_content_div(): string
    {
        $key = 'browse_content_' . $this->get_type();
        if (!empty($this->_state['extended_key_name'])) {
            $key .= '_' . $this->_state['extended_key_name'];
        }

        return $key . ('_' . $this->id);
    }

    /**
     * get_css_class
     */
    public function get_css_class(): string
    {
        return ($this->is_grid_view())
            ? 'gridview'
            : '';
    }

    /**
     * The saved rows as medias to queue, play, save or zip: an album, disk or artist row becomes its songs.
     * @return list<array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function get_medias(): array
    {
        $browseType = LibraryItemEnum::tryFrom($this->get_type());
        $medias     = [];
        foreach ($this->get_saved() as $object) {
            // a smartlist's page saves each row with its own type, a search saves bare ids of the browse's type
            $itemType = $browseType;
            $objectId = (int) $object;
            if (is_array($object)) {
                $itemType = $object['object_type'] ?? '';
                if (!$itemType instanceof LibraryItemEnum) {
                    $itemType = LibraryItemEnum::tryFrom($itemType);
                }

                $objectId = (int) ($object['object_id'] ?? 0);
            }

            switch ($itemType) {
                case LibraryItemEnum::SONG:
                case LibraryItemEnum::VIDEO:
                    $medias[] = ['object_type' => $itemType, 'object_id' => $objectId];
                    break;
                case LibraryItemEnum::ALBUM:
                    $medias = array_merge($medias, new Album($objectId)->get_medias());
                    break;
                case LibraryItemEnum::ALBUM_DISK:
                    $medias = array_merge($medias, new AlbumDisk($objectId)->get_medias());
                    break;
                case LibraryItemEnum::ARTIST:
                    $medias = array_merge($medias, new Artist($objectId)->get_medias());
                    break;
            }
        }

        return $medias;
    }

    /**
     * @return string[]
     */
    public function get_show_columns(): array
    {
        return $this->_state['show_columns'] ?? [];
    }

    /**
     * get_supplemental_objects
     * This returns an object so we can reuse it again.
     * @return array<string, Playlist|PlaylistFolder|Search|Folder|Collection>
     */
    public function get_supplemental_objects(): array
    {
        $objects = $_SESSION['browse']['supplemental'][$this->id] ?? '';

        if (!is_array($objects)) {
            return [];
        }

        return $objects;
    }

    /**
     * get_threshold
     */
    public function get_threshold(): string
    {
        return (string) ($this->_state['threshold'] ?? '');
    }

    public function get_title(string $default): string
    {
        return (string) ($this->_state['title'] ?? $default);
    }

    public function getId(): int
    {
        return (int) $this->id;
    }

    /**
     * The sort keys grid view offers through a select, since it has no clickable column headers to carry them.
     *
     * @return list<array{label: string, sort: string}>
     */
    public function getSortableColumns(): array
    {
        $renderer = $this->browseListRendererLocator->find($this->get_type());
        if (!$renderer instanceof SortableBrowseListRendererInterface) {
            return [];
        }

        $columns = [];
        $seen    = [];
        foreach ($renderer->getColumns() as $column) {
            if ($column['sort'] !== null && !in_array($column['sort'], $seen, true)) {
                $seen[]    = $column['sort'];
                $columns[] = ['label' => $column['label'], 'sort' => $column['sort']];
            }
        }

        return $columns;
    }

    /**
     * is_album_artist
     */
    public function is_album_artist(): bool
    {
        return make_bool($this->_state['album_artist'] ?? false);
    }

    /**
     * is_grid_view
     */
    public function is_grid_view(): bool
    {
        return make_bool($this->_state['grid_view'] ?? false);
    }

    /**
     * is_mashup
     */
    public function is_mashup(): bool
    {
        return make_bool($this->_state['mashup'] ?? false);
    }

    /**
     * is_show_header
     */
    public function is_show_header(): bool
    {
        return make_bool($this->_state['show_header'] ?? true);
    }

    /**
     * is_song_artist
     */
    public function is_song_artist(): bool
    {
        return make_bool($this->_state['song_artist'] ?? false);
    }

    /**
     * is_update_session
     */
    public function is_update_session(): bool
    {
        return make_bool($this->_state['update_session'] ?? false);
    }

    /**
     * is_use_alpha
     */
    public function is_use_alpha(): bool
    {
        return (
            $this->is_use_filters()
             && make_bool($this->_state['use_alpha'] ?? false)
        );
    }

    /**
     * is_use_filters
     */
    public function is_use_filters(): bool
    {
        return make_bool($this->_state['use_filters'] ?? true);
    }

    /**
     * is_use_pages
     */
    public function is_use_pages(): bool
    {
        return make_bool($this->_state['use_pages'] ?? false);
    }

    /**
     * is_use_select
     *
     * Whether the checkboxes and the action bar of a multi-select browse are shown. Off unless the user asked
     * for them in the view menu; batch actions are not something everyone wants in the way of a track list.
     */
    public function is_use_select(): bool
    {
        return make_bool($this->_state['use_select'] ?? false);
    }

    /**
     * set_album_artist
     */
    public function set_album_artist(bool $album_artist): void
    {
        $this->_state['album_artist'] = $album_artist;
    }

    /**
     * Set an additional content div key.
     * This is used to keep div names unique in the html
     */
    public function set_content_div_ak(int|string $key): void
    {
        $this->_state['extended_key_name'] = str_replace(", ", "_", (string) $key);
    }

    /**
     * set_grid_view
     */
    public function set_grid_view(bool $grid_view, bool $savecookie = true): void
    {
        if ($savecookie && in_array($this->get_type(), ['song', 'album', 'album_disk', 'artist', 'live_stream', 'playlist', 'smartplaylist', 'video', 'podcast', 'podcast_episode'], true)) {
            $this->save_cookie_params('grid_view', ($grid_view) ? 'true' : 'false');
        }

        $this->_state['grid_view'] = $grid_view;
    }

    /**
     * set_mashup
     */
    public function set_mashup(bool $mashup): void
    {
        $this->_state['mashup'] = $mashup;
    }

    /**
     * Columns a page opts into. They ride the browse state, so an ajax page or sort keeps them.
     *
     * @param string[] $columns
     */
    public function set_show_columns(array $columns): void
    {
        $this->_state['show_columns'] = $columns;
    }

    /**
     * set_show_header
     */
    public function set_show_header(bool $show_header): void
    {
        $this->_state['show_header'] = $show_header;
    }

    /**
     * set_song_artist
     */
    public function set_song_artist(bool $song_artist): void
    {
        $this->_state['song_artist'] = $song_artist;
    }

    /**
     * set_threshold
     */
    public function set_threshold(string $threshold): void
    {
        $this->_state['threshold'] = $threshold;
    }

    /**
     * set_title
     */
    public function set_title(string $title): void
    {
        $this->_state['title'] = $title;
    }

    /**
     * This sets the type of object that we want to browse by
     * @param array<int|string, mixed>|null $parameters
     */
    #[Override]
    public function set_type(string $type, ?string $custom_base = '', ?array $parameters = []): void
    {
        if (empty($type)) {
            return;
        }

        if ($type === 'album_artist') {
            $this->set_type('artist', $custom_base, $parameters);
            $this->set_album_artist(true);
            $this->set_filter('album_artist', true);

            return;
        }

        // a follower browse is a user browse
        if ($type === 'follower') {
            $this->set_type('user', $custom_base, $parameters);

            return;
        }

        if ($type === 'song_artist') {
            $this->set_type('artist', $custom_base, $parameters);
            $this->set_song_artist(true);
            $this->set_filter('song_artist', true);

            return;
        }

        if (self::is_valid_type($type)) {
            // an ajax refresh renders with skip_cookies, so the options it reads before that are restored here
            $use_pages = $this->_readViewCookie($type, 'pages');
            if ($use_pages !== null) {
                $this->set_use_pages($use_pages, false);
            }

            $use_alpha = $this->_readViewCookie($type, 'alpha');
            if ($use_alpha !== null) {
                $this->set_use_alpha($use_alpha, false);
            } else {
                $default_alpha = (AmpConfig::get('libitem_browse_alpha')) ? explode(
                    ",",
                    (string) AmpConfig::get('libitem_browse_alpha')
                ) : [];
                if (in_array($type, $default_alpha, true)) {
                    $this->set_use_alpha(true, false);
                }
            }

            $use_select = $this->_readViewCookie($type, 'select');
            if ($use_select !== null) {
                $this->set_use_select($use_select, false);
            }

            parent::set_type($type, $custom_base, $parameters);
        } else {
            debug_event(self::class, 'set_type invalid type: ' . $type, 3);
        }
    }

    /**
     * Allow the current page to be saved into the current session
     */
    public function set_update_session(bool $update_session): void
    {
        $this->_state['update_session'] = $update_session;
    }

    /**
     * set_use_alpha
     */
    public function set_use_alpha(bool $use_alpha, bool $savecookie = true): void
    {
        if ($savecookie) {
            $this->save_cookie_params('alpha', ($use_alpha) ? 'true' : 'false');
        }

        $this->_state['use_alpha'] = $use_alpha;

        if (!$use_alpha) {
            $this->set_filter('regex_not_match', '');
        }
    }

    /**
     * set_use_filters
     */
    public function set_use_filters(bool $use_filters): void
    {
        $this->_state['use_filters'] = $use_filters;
    }

    /**
     * set_use_pages
     */
    public function set_use_pages(bool $use_pages, bool $savecookie = true): void
    {
        if ($savecookie) {
            $this->save_cookie_params('pages', ($use_pages) ? 'true' : 'false');
        }

        $this->_state['use_pages'] = $use_pages;
    }

    /**
     * set_use_select
     */
    public function set_use_select(bool $use_select, bool $savecookie = true): void
    {
        if ($savecookie && in_array($this->get_type(), self::MULTISELECT_TYPES, true)) {
            $this->save_cookie_params('select', ($use_select) ? 'true' : 'false');
        }

        $this->_state['use_select'] = $use_select;
    }

    /**
     * show_next_link
     */
    public function show_next_link(string $argument_param = ''): void
    {
        $limit       = $this->get_offset();
        $start       = $this->get_start();
        $total       = $this->get_total();
        $next_offset = $start + $limit;
        // an offset of 0 already shows everything, it would only reload the same list again and again
        if ($limit > 0 && $next_offset < $total) {
            echo '<a class="jscroll-next" href="' . $this->ajaxUriRetriever->getAjaxUri() . '?page=browse&action=page&browse_id=' . $this->id . '&start=' . $next_offset . '&xoutput=raw&xoutputnode=' . $this->get_content_div() . '&show_header=false' . $argument_param . '">' . T_('More') . '</a>';
        }
    }

    /**
     * show_objects
     * This takes an array of objects
     * and requires the correct template based on the
     * type that we are currently browsing
     * Pass null (the default) to reload whatever this browse last saved/cached. Pass an array -- including an
     * empty one -- to render exactly those ids; an empty array means "the caller already searched and found
     * nothing", not "go look up something else instead."
     * @param array<int|string>|array<int, array{object_type: LibraryItemEnum, object_id: int, track_id: int, track: int}>|array<Song_Preview>|array<int, array{name?: string|null, id: int, track: int, raw?: string, link?: string|null, track: int, oid?: int, vlid?: int}>|null $object_ids
     * @param bool|array<string, mixed>|string $argument
     */
    public function show_objects(?array $object_ids = null, bool|array|string $argument = false, ?bool $skip_cookies = false): void
    {
        $type            = $this->get_type();
        $limit_threshold = $this->get_threshold();

        // a song_preview browse is handed rows it built itself, so it is neither saved nor prefetched
        $prefetchable = ($type !== 'song_preview');
        // a simple folder browse hands over encoded ids already handled by is_simple() below, not here
        $persistable = ($prefetchable && $type !== 'playlist_folder' && $type !== 'playlist_folder_hidden');
        if ($this->is_simple() || $object_ids === null) {
            $object_ids = $this->get_saved();
        } elseif ($persistable) {
            /** @var array<int|string>|array<int, array{object_type: LibraryItemEnum, object_id: int, track_id: int, track: int}> $object_ids */
            $this->save_objects($object_ids);
        }

        $object_ids = $this->_pageObjectIds($object_ids, $type);
        if ($object_ids === null) {
            return;
        }

        // prefetch page objects for any path that yields real ids (incl. custom browses)
        if ($prefetchable && $object_ids !== []) {
            $this->_prefetchPage($type, $object_ids, $limit_threshold);
        }

        // tell the row templates the prefetch is already done
        $browse_cached = ($prefetchable && $object_ids !== []);

        // Load any additional object we need for this
        $extra_objects = $this->get_supplemental_objects();
        $browse        = $this;

        $match = $this->_getMatchName();

        // Update the session value only if it's allowed on the current browser
        if ($this->is_update_session()) {
            $_SESSION['browse_current_' . $type]['start'] = $browse->get_start();
        }

        // Set the correct classes based on type
        $class = "box browse_" . $type . '_' . $this->id;
        debug_event(self::class, 'show_objects called. browse {' . $this->id . '} type {' . $type . '}', 5);

        // hide some of the useless columns in a browse
        $hide_columns = (is_array($argument) && array_key_exists('hide', $argument) && is_array($argument['hide']))
            ? $argument['hide']
            : [];
        $argument_param = self::get_argument_param($argument);

        if (!empty($type) && !$skip_cookies) {
            $this->_applyCookieState($type);
        }

        if (in_array($type, self::ROW_TYPES, true)) {
            $browse->set_grid_view(false);
        }

        // every browse type renders through its own renderer, which brings the services it needs with it
        $renderer  = $this->browseListRendererLocator->find($type);
        $box_title = $this->_getBoxTitle($type, $match);
        if (!$renderer instanceof BrowseListRendererInterface) {
            if ($type === '') {
                // An unknown browse id leaves the type empty, which is what a crawler replaying an expired
                // url looks like. Reporting that as a missing renderer filled the log with level 1 lines
                // for something entirely routine.
                debug_event(self::class, 'show_objects: browse {' . $this->id . '} not found or expired', 3);
            } else {
                // a type that is set but has no renderer is a real gap, and worth the severity
                debug_event(self::class, 'show_objects: no renderer for browse type {' . $type . '}', 1);
            }
        }

        // an album list may be titled and grouped by whatever asked for it
        $group_release = false;
        if (is_array($argument) && ($type === 'album' || $type === 'album_disk')) {
            $box_title     = (string) ($argument['title'] ?? $box_title);
            $group_release = (bool) ($argument['group_disks'] ?? false);
        }

        Ajax::start_container($this->get_content_div(), 'browse_content');
        $hasBody = $renderer instanceof BrowseListRendererInterface;
        if ($this->is_show_header() && $hasBody && $box_title !== '') {
            $this->set_title($box_title);
            Ui::show_box_top($box_title, $class);
        }

        if ($renderer instanceof BrowseListRendererInterface) {
            echo $renderer->renderList(
                new BrowseListContext(
                    $this,
                    $object_ids,
                    $hide_columns,
                    $argument_param,
                    $limit_threshold,
                    $browse_cached,
                    $group_release,
                    $argument,
                    $extra_objects
                )
            );
        }

        if ($this->is_show_header()) {
            if ($hasBody) {
                Ui::show_box_bottom();
            }

            if ($this->is_use_filters()) {
                echo '<script>';
                echo Ajax::action('?page=browse&action=get_filters&browse_id=' . $this->id . $argument_param, '');
                echo ';</script>';
            }
        } elseif (!$this->is_use_pages()) {
            $this->show_next_link($argument_param);
        }

        // hide the filter box on some pages
        if (!$this->is_use_filters()) {
            echo '<script>';
            echo Ajax::action('?page=browse&action=hide_filters', '');
            echo ';</script>';
        }

        Ajax::end_container();
    }

    /**
     * update_browse_from_session
     * Restore the previous start index from something saved into the current session.
     */
    public function update_browse_from_session(): void
    {
        // an infinite scroll list reopens from the top, not from the last batch it loaded
        if ($this->is_simple() && $this->is_use_pages() && $this->get_start() === 0) {
            $name = 'browse_current_' . $this->get_type();
            if (array_key_exists($name, $_SESSION) && array_key_exists('start', $_SESSION[$name]) && $_SESSION[$name]['start'] > 0) {
                // Checking if value is suitable
                $start = (int) $_SESSION[$name]['start'];
                if ($this->get_offset() > 0) {
                    $set_page    = floor($start / $this->get_offset());
                    $total_pages = ($this->get_total() > $this->get_offset())
                        ? ceil($this->get_total() / $this->get_offset())
                        : 0;

                    if ($set_page >= 0 && $set_page <= $total_pages) {
                        $this->set_start($start);
                    }
                }
            }
        }
    }

    /**
     * Restore the view options this browser last chose for this type.
     */
    private function _applyCookieState(string $type): void
    {
        $use_pages = $this->_readViewCookie($type, 'pages');
        if (!$this->is_mashup() && $use_pages !== null) {
            $this->set_use_pages($use_pages, false);
        }

        $grid_view = $this->_readViewCookie($type, 'grid_view');
        if (in_array($type, self::GRID_TYPES, true)) {
            if (!$this->is_mashup() && $grid_view !== null) {
                $this->set_grid_view($grid_view, false);
            }
        } else {
            $this->set_grid_view(false);
        }

        $use_alpha = $this->_readViewCookie($type, 'alpha');
        if ($this->is_use_filters() && $use_alpha !== null) {
            $this->set_use_alpha($use_alpha, false);
        }

        $use_select = $this->_readViewCookie($type, 'select');
        if (in_array($type, self::MULTISELECT_TYPES, true) && $use_select !== null) {
            $this->set_use_select($use_select, false);
        }
    }

    /**
     * The translated box title for this type, carrying the filter name where the list is filtered by one.
     */
    private function _getBoxTitle(string $type, string $match): string
    {
        $title = match ($type) {
            'album', 'album_disk' => T_('Albums') . $match,
            'artist' => match (true) {
                $this->is_album_artist() => T_('Album Artist') . $match,
                $this->is_song_artist() => T_('Song Artist') . $match,
                default => T_('Artist') . $match,
            },
            'broadcast' => T_('Broadcasts'),
            'catalog' => T_('Catalogs'),
            'collection' => T_('Collections') . $match,
            'collection_items' => T_('Collection Items') . $match,
            'democratic' => T_('Democratic Playlist'),
            'folder' => T_('Folders'),
            'user' => T_('Browse Users') . $match,
            'genre' => T_('Genres') . $match,
            'label' => T_('Labels'),
            'license', 'license_hidden' => T_('Media Licenses'),
            'live_stream' => T_('Radio Stations') . $match,
            'playlist' => T_('Playlists') . $match,
            'playlist_folder', 'playlist_folder_hidden' => T_('Playlist Folders'),
            'playlist_localplay' => T_('Current Playlist'),
            'playlist_media' => T_('Playlist Items') . $match,
            'playlist_search', 'smartplaylist' => T_('Smart Playlists') . $match,
            'podcast' => T_('Podcasts'),
            'podcast_episode' => T_('Podcast Episodes'),
            'play_history' => T_('Recently Played'),
            'pvmsg' => T_('Private Messages'),
            'share' => T_('Shares'),
            'shoutbox' => T_('Shoutbox Records'),
            'song' => T_('Songs') . $match,
            'song_preview' => T_('Songs'),
            'tag', 'tag_hidden' => T_('Genres'),
            'video' => T_('Videos'),
            default => '',
        };

        return $this->get_title($title);
    }

    /**
     * The name of whatever the list is filtered by, ready to append to the box title.
     */
    private function _getMatchName(): string
    {
        if ($filter_value = $this->get_filter('alpha_match')) {
            return ' (' . scrub_out((string) $filter_value) . ')';
        }

        if ($filter_value = $this->get_filter('starts_with')) {
            return ' (' . scrub_out((string) $filter_value) . ')';
        }

        if ($filter_value = $this->get_filter('catalog')) {
            $catalog = Catalog::create_from_id((int) $filter_value);
            if ($catalog instanceof Catalog) {
                return ' (' . scrub_out($catalog->name) . ')';
            }
        }

        return '';
    }

    /**
     * Cut the id list down to the page being rendered. An un-paged list too large to hold in memory renders an
     * error instead of failing silently, which is signaled back by a null return.
     *
     * @param int[]|string[]|array<array{object_id: int, object_type: LibraryItemEnum|string, track_id: int, track: int}>|array<int, array{name?: string|null, id: int, track: int, raw?: string, link?: string|null, track: int, oid?: int, vlid?: int}>|array<Song_Preview> $object_ids
     * @return int[]|string[]|array<array{object_id: int, object_type: LibraryItemEnum|string, track_id: int, track: int}>|array<int, array{name?: string|null, id: int, track: int, raw?: string, link?: string|null, track: int, oid?: int, vlid?: int}>|array<Song_Preview>|null
     */
    private function _pageObjectIds(array $object_ids, string $type): ?array
    {
        if ($this->get_offset() > 0 && $this->get_start() >= 0 && !$this->is_simple()) {
            return array_slice($object_ids, $this->get_start(), $this->get_offset(), true);
        }

        if ($object_ids === []) {
            $this->set_total(0);

            return $object_ids;
        }

        // an un-paged browse builds every row at once, so a hard ceiling keeps it under PHP's memory limit (#4276)
        $count = count($object_ids);
        if (!$this->is_simple() && $this->get_offset() === 0 && $count > self::RENDER_LIMIT) {
            debug_event(self::class, sprintf('show_objects refused: un-paged %s browse of %d objects exceeds the %d render limit', $type, $count, self::RENDER_LIMIT), 1);
            $message = sprintf(nT_('This view has %d item and is too large to show all at once (limit %d). Enable paging or narrow your filters.', 'This view has %d items and is too large to show all at once (limit %d). Enable paging or narrow your filters.', $count), $count, self::RENDER_LIMIT);
            AmpError::add('browse', $message);

            echo '<div class="error browse-too-large">' . scrub_out($message) . '</div>';

            return null;
        }

        return $object_ids;
    }

    /**
     * @param array<int|string> $ids
     */
    private function _prefetchInteractionCaches(string $type, array $ids): void
    {
        Rating::build_cache($type, $ids);
        Userflag::build_cache($type, $ids);
        Art::build_cache($ids, $type);
    }

    /**
     * Warms the cache for a page whose rows are not a uniform list of one type's ids — a folder browse's entries
     * are each either a bare numeric folder id or an encoded "type-id" string, a playlist_folder browse's
     * entries are always an encoded "type-id" string, and a collection_items browse's entries are each a shaped
     * {object_type, object_id} record. Group by the embedded type, then reuse each type's own build_cache().
     *
     * @param array<int|string>|array<int, array{object_type: LibraryItemEnum|string, object_id: int, track_id?: int, track?: int}> $object_ids
     */
    private function _prefetchMixedTypes(array $object_ids): void
    {
        $grouped = [];
        foreach ($object_ids as $entry) {
            if (is_array($entry)) {
                $entryType = ($entry['object_type'] instanceof LibraryItemEnum)
                    ? $entry['object_type']->value
                    : (string) $entry['object_type'];
                $grouped[$entryType][] = (int) $entry['object_id'];

                continue;
            }

            $entry = (string) $entry;
            if (preg_match('/^[0-9]+$/', $entry) === 1) {
                $grouped['folder'][] = (int) $entry;
            } elseif (preg_match('/^([a-z_]+)-([0-9]+)$/', $entry, $matches) === 1) {
                $grouped[$matches[1]][] = (int) $matches[2];
            }
        }

        foreach ($grouped as $entryType => $ids) {
            match ($entryType) {
                'folder' => Folder::build_cache($ids),
                'song' => Song::build_cache($ids),
                'album' => Album::build_cache($ids),
                'artist' => Artist::build_cache($ids),
                'album_disk' => AlbumDisk::build_cache($ids),
                'video' => Video::build_cache($ids),
                'playlist' => Playlist::build_cache($ids),
                'search' => Search::build_cache($ids),
                'podcast_episode' => Podcast_Episode::build_cache($ids),
                default => null,
            };

            if (in_array($entryType, self::INTERACTION_CACHE_TYPES, true)) {
                $this->_prefetchInteractionCaches($entryType, $ids);
            }
        }
    }

    /**
     * Warm the object cache for the rows this page shows, so the row templates read them without a query each.
     *
     * @param int[]|string[]|array<array{object_id: int, object_type: LibraryItemEnum|string, track_id: int, track: int}>|array<int, array{name?: string|null, id: int, track: int, raw?: string, link?: string|null, track: int, oid?: int, vlid?: int}>|array<Song_Preview> $object_ids
     */
    private function _prefetchPage(string $type, array $object_ids, string $limit_threshold): void
    {
        /** @var array<int|string>|array<int, array{object_type: LibraryItemEnum, object_id: int, track_id: int, track: int}> $object_ids */
        match ($type) {
            'song' => Song::build_cache($this->_squashList($object_ids), $limit_threshold),
            'album' => Album::build_cache($this->_squashList($object_ids)),
            'album_disk' => AlbumDisk::build_cache($this->_squashList($object_ids)),
            'artist' => Artist::build_cache($this->_squashList($object_ids), true, $limit_threshold),
            'playlist' => Playlist::build_cache($this->_squashList($object_ids)),
            'genre', 'tag', 'tag_hidden' => Tag::build_cache($this->_squashList($object_ids)),
            'video' => Video::build_cache($this->_squashList($object_ids)),
            'podcast' => Podcast::build_cache($this->_squashList($object_ids)),
            'podcast_episode' => Podcast_Episode::build_cache($this->_squashList($object_ids)),
            'live_stream' => Live_Stream::build_cache($this->_squashList($object_ids)),
            'label' => Label::build_cache($this->_squashList($object_ids)),
            'catalog' => Catalog::build_cache($this->_squashList($object_ids)),
            'collection' => Collection::build_cache($this->_squashList($object_ids)),
            'folder', 'collection_items', 'playlist_folder', 'playlist_folder_hidden' => $this->_prefetchMixedTypes($object_ids),
            'user' => User::build_cache($this->_squashList($object_ids)),
            'share' => Share::build_cache($this->_squashList($object_ids)),
            'broadcast' => Broadcast::build_cache($this->_squashList($object_ids)),
            'pvmsg' => PrivateMsg::build_cache($this->_squashList($object_ids)),
            'wanted' => Wanted::build_cache($this->_squashList($object_ids)),
            default => null,
        };

        // 'folder'/'collection_items'/'playlist_folder' already warmed their own split-by-type groups above
        if (!in_array($type, ['folder', 'collection_items', 'playlist_folder', 'playlist_folder_hidden'], true) && in_array($type, self::INTERACTION_CACHE_TYPES, true)) {
            $this->_prefetchInteractionCaches($type, $this->_squashList($object_ids));
        }
    }

    /**
     * What this browser last chose for one of the browse view options, or null where it has never chosen one.
     * Reading an option never writes it back, so every caller passes false for the cookie save.
     */
    private function _readViewCookie(string $type, string $option): ?bool
    {
        $name = 'browse_' . $type . '_' . $option;

        return array_key_exists($name, $_COOKIE)
            ? Core::get_cookie($name) === 'true'
            : null;
    }

    /**
     * @param array<int|string>|array<int, array{object_type: LibraryItemEnum, object_id: int, track_id: int, track: int}> $object_ids
     * @return array<int|string>
     */
    private function _squashList(array $object_ids): array
    {
        if ($object_ids === []) {
            return [];
        }

        $results = [];
        foreach ($object_ids as $value) {
            if (is_int($value) || is_string($value)) {
                $results[] = $value;
            }

            if (is_array($value)) {
                $results[] = $value['object_id'];
            }
        }

        return $results;
    }

    /**
     * save_cookie_params
     */
    private function save_cookie_params(string $option, string $value): void
    {
        if ($this->get_type() !== '' && $this->get_type() !== '0') {
            $remember_length = time() + 31536000;
            $cookie_options  = [
                'expires' => $remember_length,
                'path' => (string) AmpConfig::get('cookie_path'),
                'domain' => (string) AmpConfig::get('cookie_domain'),
                'secure' => AmpConfig::get_bool('cookie_secure'),
                'httponly' => true,
                'samesite' => 'Strict',
            ];
            setcookie('browse_' . $this->get_type() . '_' . $option, $value, $cookie_options);
        }
    }
}
