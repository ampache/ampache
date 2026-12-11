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

namespace Ampache\Repository\Model;

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Ajax;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Database\database_object;
use Ampache\Module\System\Core;
use Ampache\Module\System\Plugin\Plugin;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Module\Wanted\MissingAlbumFinderInterface;
use Ampache\Module\Wanted\MissingArtistRetrieverInterface;
use Ampache\Module\Wanted\MusicBrainzLookupInterface;
use Ampache\Plugin\PluginProcessWantedInterface;
use Ampache\Plugin\PluginSongPreviewInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Exception;

class Wanted extends database_object
{
    /** The `accepted` values of a release that is wanted and of one that is ignored */
    public const int ACCEPTED           = 1;
    public const int IGNORED            = 2;
    protected const string DB_TABLENAME = 'wanted';

    public int $accepted;
    public ?int $artist         = null;
    public ?string $artist_mbid = null;
    public ?string $artist_name = null;
    public int $date;
    public ?string $f_user       = null;
    public int $id               = 0;
    public ?string $link         = null;
    public ?string $mbid         = null;
    public ?string $name         = null;
    public ?string $release_type = null;

    /** @var Song_Preview[] $songs */
    public array $songs = [];

    public ?int $user       = null;
    public ?int $year       = null;
    private ?string $f_link = null;

    public function __construct(?int $wanted_id = 0)
    {
        if (!$wanted_id) {
            return;
        }

        $info = self::getWantedRepository()->getById($wanted_id);
        if ($info === null) {
            return;
        }

        $this->id           = (int) $info['id'];
        $this->accepted     = (int) $info['accepted'];
        $this->date         = (int) $info['date'];
        $this->mbid         = $info['mbid'] ?? null;
        $this->name         = $info['name'] ?? null;
        $this->artist       = isset($info['artist']) ? (int) $info['artist'] : null;
        $this->artist_mbid  = $info['artist_mbid'] ?? null;
        $this->artist_name  = $info['artist_name'] ?? null;
        $this->release_type = $info['release_type'] ?? null;
        $this->user         = (int) $info['user'];
        $this->year         = isset($info['year']) ? (int) $info['year'] : null;
    }

    /**
     * Caches a set of wanted releases in one query rather than one per object
     *
     * @param array<int|string> $ids
     */
    public static function build_cache(array $ids): bool
    {
        if ($ids === []) {
            return false;
        }

        // with the cache off these rows are discarded and the per-object queries still run, so this is a net loss
        if (!database_object::isCacheEnabled()) {
            return false;
        }

        foreach (self::getWantedRepository()->getRowsByIds($ids) as $row) {
            parent::add_to_cache('wanted', $row['id'], $row);
        }

        return true;
    }

    /**
     * get_missing_albums
     * Get list of library's missing albums from MusicBrainz
     * @return list<Wanted>
     */
    public static function get_missing_albums(?Artist $artist, ?string $mbid = '', bool $allTypes = false): array
    {
        $user = Core::get_global('user');

        return self::getMissingAlbumFinder()->find($artist, (string) $mbid, $allTypes, ($user instanceof User) ? $user : null);
    }

    /**
     * @deprecated Inject dependency
     */
    private static function getMissingAlbumFinder(): MissingAlbumFinderInterface
    {
        global $dic;

        return $dic->get(MissingAlbumFinderInterface::class);
    }

    /**
     * @deprecated Inject dependency
     */
    private static function getMissingArtistRetriever(): MissingArtistRetrieverInterface
    {
        global $dic;

        return $dic->get(MissingArtistRetrieverInterface::class);
    }

    /**
     * @deprecated Inject dependency
     */
    private static function getMusicBrainz(): MusicBrainzLookupInterface
    {
        global $dic;

        return $dic->get(MusicBrainzLookupInterface::class);
    }

    /**
     * @deprecated Inject dependency
     */
    private static function getWantedRepository(): WantedRepositoryInterface
    {
        global $dic;

        return $dic->get(WantedRepositoryInterface::class);
    }

    /**
     * Accept a wanted request.
     */
    public function accept(): void
    {
        if (Core::get_global('user') instanceof User && Core::get_global('user')->has_access(AccessLevelEnum::MANAGER)) {
            $this->getWantedRepository()->accept((string) $this->mbid);
            $this->accepted = 1;

            /** @var User $user */
            $user = Core::get_global('user');
            foreach (Plugin::get_plugins(PluginTypeEnum::WANTED_LOOKUP) as $plugin_name) {
                $plugin = new Plugin($plugin_name);
                if ($plugin->_plugin instanceof PluginProcessWantedInterface && $plugin->load($user)) {
                    debug_event(self::class, 'Using Wanted Process plugin: ' . $plugin_name, 5);
                    $plugin->_plugin->process_wanted($this);
                }
            }
        }
    }

    /**
     * Get item f_link.
     */
    public function get_f_link(?string $title = null): string
    {
        // don't do anything if it's formatted
        if ($this->f_link === null) {
            $this->f_link = sprintf(
                '<a href="%s/albums.php?action=show_missing&mbid=%s&artist=%s&artist_mbid=%s" title="%s">%s</a>',
                AmpConfig::get_web_path('/client'),
                scrub_out($this->mbid),
                $this->artist,
                scrub_out($this->artist_mbid),
                scrub_out($this->name),
                scrub_out($title ?? $this->name)
            );
        }

        return $this->f_link;
    }

    /**
     * Return a formatted link to the parent object (if appliccable)
     */
    public function get_f_parent_link(): ?string
    {
        $artistId = $this->libraryArtistId();
        if ($artistId !== null) {
            $artist = new Artist($artistId);

            return $artist->get_f_link();
        } elseif ($this->artist_mbid !== null) {
            if ($this->artist_name !== null && $this->artist_name !== '') {
                return sprintf(
                    '<a href="%s/artists.php?action=show_missing&mbid=%s" title="%s">%s</a>',
                    AmpConfig::get_web_path('/client'),
                    scrub_out($this->artist_mbid),
                    scrub_out($this->artist_name),
                    scrub_out($this->artist_name)
                );
            }

            $wartist = self::getMissingArtistRetriever()->retrieve($this->artist_mbid);

            return $wartist['link'] ?? '';
        }

        return '';
    }

    /**
     * The label of where the release stands in the wanted list
     */
    public function get_f_status(): string
    {
        if ($this->isNew()) {
            return '-';
        }

        return match ($this->accepted) {
            self::IGNORED => T_('ignored'),
            self::ACCEPTED => T_('accepted'),
            default => T_('pending'),
        };
    }

    /**
     * Get item f_time or f_time_h.
     */
    public function get_f_time(): string
    {
        return '';
    }

    public function get_f_user(): string
    {
        if ($this->f_user === null && $this->user !== null) {
            $this->f_user = scrub_out((new User($this->user))->get_fullname());
        }

        return $this->f_user ?? '';
    }

    /**
     * Return the plain name of the parent object (if appliccable)
     */
    public function get_parent_fullname(): string
    {
        $artistId = $this->libraryArtistId();
        if ($artistId !== null) {
            return (string) new Artist($artistId)->get_fullname();
        }

        if ($this->artist_name !== null && $this->artist_name !== '') {
            return $this->artist_name;
        }

        if ($this->artist_mbid !== null) {
            $wartist = self::getMissingArtistRetriever()->retrieve($this->artist_mbid);

            return $wartist['name'] ?? '';
        }

        return '';
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getMusicBrainzId(): ?string
    {
        return $this->mbid;
    }

    public function isNew(): bool
    {
        return $this->getId() === 0;
    }

    /**
     * Load wanted release data.
     */
    public function load_all(): void
    {
        $this->songs = [];

        try {
            $brainz          = self::getMusicBrainz();
            $user            = Core::get_global('user');
            $preview_plugins = Plugin::get_plugins(PluginTypeEnum::SONG_PREVIEW_PROVIDER);
            if (
                $user instanceof User
                && $this->mbid !== null
            ) {
                /**
                 * https://musicbrainz.org/ws/2/release-group/3bd76d40-7f0e-36b7-9348-91a33afee20e?inc=releases&fmt=json
                 * @var object{
                 *     primary-type-id: string,
                 *     releases: array<int, object{id: string}>,
                 *     first-release-date: string,
                 *     secondary-type-ids: array<int, string>,
                 *     id: string,
                 *     secondary-types: array<int, string>,
                 *     title: string,
                 *     disambiguation: string,
                 *     primary-type: string
                 * } $group
                 */
                $group       = $brainz->lookup('release-group', $this->mbid, ['releases']);
                $releaseDate = $group->{'first-release-date'} ?? null;
                $releases    = (is_array($group->releases ?? null)) ? $group->releases : [];
                // Set fresh data
                $this->name = $group->title ?? $this->name;
                $this->year = (strtotime((string) $releaseDate))
                    ? (int) date("Y", strtotime((string) $releaseDate) ?: null)
                    : null;

                // Load from database if already cached
                $this->songs = Song_Preview::get_song_previews($this->mbid, $this->name);
                if (count($releases) > 0) {
                    // Use the first release as reference for track content
                    $release_mbid = $releases[0]->id;
                    if (count($this->songs) == 0) {
                        /**
                         * https://musicbrainz.org/ws/2/release/d8de198d-2162-4264-9cfe-926d92c4c7ad?inc=recordings&fmt=json
                         * @var object{
                         *     id: string,
                         *     media: array<int, object{
                         *         position: int|string|null,
                         *         tracks: array<int, object{number: string, title: string, id: string}>
                         *     }>,
                         *     barcode: string,
                         *     date: string,
                         *     status-id: string,
                         *     asin: ?string,
                         *     quality: string,
                         *     title: string,
                         *     cover-art-archive: object,
                         *     release-events: array<int, mixed>,
                         *     packaging: string,
                         *     disambiguation: string,
                         *     text-representation: object,
                         *     country: ?string,
                         *     status: string,
                         *     packaging-id: string,
                         * } $release
                         */
                        $release = $brainz->lookup('release', $release_mbid, ['recordings']);

                        foreach ($release->media as $media) {
                            foreach ($media->tracks as $track) {
                                $song                = [];
                                $song['disk']        = Album::sanitize_disk($media->position);
                                $song['track']       = $track->number;
                                $song['title']       = $track->title;
                                $song['mbid']        = $track->id;
                                $song['artist']      = $this->artist;
                                $song['artist_mbid'] = $this->artist_mbid;
                                $song['session']     = session_id();
                                $song['album_mbid']  = $this->mbid;

                                if ($this->artist) {
                                    $artist      = new Artist($this->artist);
                                    $artist_name = (string) $artist->name;
                                } elseif ($this->artist_mbid !== null) {
                                    $wartist     = self::getMissingArtistRetriever()->retrieve($this->artist_mbid);
                                    $artist_name = $wartist['name'] ?? '';
                                } else {
                                    $artist_name = '';
                                }

                                $song['file'] = null;
                                foreach ($preview_plugins as $plugin_name) {
                                    $plugin = new Plugin($plugin_name);
                                    if ($plugin->_plugin instanceof PluginSongPreviewInterface && $plugin->load($user)) {
                                        $song['file'] = $plugin->_plugin->get_song_preview($track->id, $artist_name, $track->title)[0]->file ?? null;
                                        if ($song['file'] !== null) {
                                            break;
                                        }
                                    }
                                }

                                $insert_id = Song_Preview::insert($song);
                                if ($insert_id) {
                                    $this->songs[] = new Song_Preview($insert_id, $this->name);
                                }
                            }
                        }
                    }
                }
            }
        } catch (Exception) {
            $this->songs = [];
        }
    }

    /**
     * Show action buttons.
     */
    public function show_action_buttons(): string
    {
        if ($this->isNew() === false) {
            $result  = '';
            $manager = Core::get_global('user') instanceof User && Core::get_global('user')->has_access(AccessLevelEnum::MANAGER);
            if ($manager) {
                $result .= ($this->accepted === self::IGNORED)
                    ? Ajax::button('?page=index&action=restore_wanted&mbid=' . $this->mbid, 'undo', T_('Restore'), 'wanted_restore_' . $this->mbid)
                    : Ajax::button('?page=index&action=ignore_wanted&mbid=' . $this->mbid, 'step_over', T_('Ignore'), 'wanted_ignore_' . $this->mbid);
            }

            if (($this->accepted === 0 || $this->accepted === self::IGNORED) && $manager) {
                $result .= ' ' . Ajax::button('?page=index&action=accept_wanted&mbid=' . $this->mbid, 'enable', T_('Accept'), 'wanted_accept_' . $this->mbid);
            }

            /** @var User|null $user */
            $user = (Core::get_global('user') instanceof User) ? Core::get_global('user') : null;
            if (
                $user instanceof User
                && (
                    $user->has_access(AccessLevelEnum::MANAGER)
                    || (
                        $this->mbid !== null
                        && self::getWantedRepository()->find($this->mbid, $user)
                        && $this->accepted !== 1
                    )
                )
            ) {
                $result .= " " . Ajax::button('?page=index&action=remove_wanted&mbid=' . $this->mbid, 'hide_source', T_('Remove'), 'wanted_remove_' . $this->mbid);
            }

            return $result;
        }

        return Ajax::button('?page=index&action=add_wanted&mbid=' . $this->mbid . (($this->artist) ? '&artist=' . $this->artist : '&artist_mbid=' . $this->artist_mbid) . '&name=' . urlencode((string) $this->name) . '&year=' . (int) $this->year . '&release_type=' . urlencode((string) $this->release_type), 'saved_search', T_('Add to wanted list'), 'wanted_add_' . $this->mbid);
    }

    /**
     * The library artist this release belongs to, found by its MusicBrainz id when no artist was stored
     */
    private function libraryArtistId(): ?int
    {
        if ($this->artist) {
            return $this->artist;
        }

        if ($this->artist_mbid === null || $this->artist_mbid === '') {
            return null;
        }

        global $dic;

        return $dic->get(ArtistRepositoryInterface::class)->findIdByMbid($this->artist_mbid);
    }
}
