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
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\database_object;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Playback\Stream_Url;
use Ampache\Module\Podcast\PodcastDeleterInterface;
use Ampache\Module\Podcast\PodcastEpisodeStateEnum;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Module\Util\Ui;
use Ampache\Repository\PodcastEpisodeRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use DateTime;
use DateTimeInterface;

class Podcast_Episode extends database_object implements
    ShownItemInterface,
    VisibleItemInterface,
    WithdrawableInterface,
    Media,
    displayable_item,
    container_item,
    CatalogItemInterface
{
    use WithdrawableTrait;

    protected const string DB_TABLENAME = 'podcast_episode';

    public int $addition_time;
    public ?string $author = null;
    public int $bitrate;
    public int $catalog;
    public ?string $category    = null;
    public ?int $channels       = null;
    public ?string $description = null;
    public bool $enabled        = true;
    public ?string $file        = null;
    public ?string $guid        = null;
    public int $id              = 0;
    public ?int $last_played    = null; // When this was last streamed, as a unix timestamp; null until it has been played.
    public ?string $mime        = null;
    public ?string $mode        = null;
    public bool $played;
    public int $podcast;
    public int $pubdate;
    public int $rate;
    public int $size;
    public ?string $source = null;
    public ?string $state  = null;
    public int $time;
    public ?string $title   = null;
    public int $total_count = 0;
    public int $total_skip  = 0;
    public string $type;
    public int $update_time;
    public ?string $waveform        = null;
    public ?string $website         = null;
    private ?bool $has_art          = null;
    private ?string $link           = null;
    private ?string $link_formatted = null;
    private ?string $podcast_link   = null;
    private ?string $podcast_name   = null;

    /**
     * Constructor
     *
     * Podcast Episode class
     */
    public function __construct(?int $episode_id = 0)
    {
        if (!$episode_id) {
            return;
        }

        $info = $this->get_info($episode_id, static::DB_TABLENAME);
        if ($info === []) {
            return;
        }

        $this->addition_time = (int) ($info['addition_time'] ?? 0);
        $this->author        = $info['author'] ?? null;
        $this->bitrate       = (int) ($info['bitrate'] ?? 0);
        $this->catalog       = (int) ($info['catalog'] ?? 0);
        $this->category      = $info['category'] ?? null;
        $this->channels      = isset($info['channels']) ? (int) $info['channels'] : null;
        $this->description   = $info['description'] ?? null;
        $this->enabled       = (bool) ($info['enabled'] ?? true);
        $this->file          = $info['file'] ?? null;
        $this->guid          = $info['guid'] ?? null;
        $this->id            = (int) ($info['id'] ?? 0);
        $this->mime          = $info['mime'] ?? null;
        $this->mode          = $info['mode'] ?? null;
        $this->played        = (bool) ($info['played'] ?? false);
        $this->podcast       = (int) ($info['podcast'] ?? 0);
        $this->pubdate       = (int) ($info['pubdate'] ?? 0);
        $this->rate          = (int) ($info['rate'] ?? 0);
        $this->size          = (int) ($info['size'] ?? 0);
        $this->source        = $info['source'] ?? null;
        $this->state         = $info['state'] ?? null;
        $this->time          = (int) ($info['time'] ?? 0);
        $this->title         = $info['title'] ?? null;
        $this->last_played   = isset($info['last_played']) ? (int) $info['last_played'] : null;
        $this->total_count   = (int) ($info['total_count'] ?? 0);
        $this->total_skip    = (int) ($info['total_skip'] ?? 0);
        $this->type          = $info['type'] ?? '';
        $this->update_time   = (int) ($info['update_time'] ?? 0);
        $this->waveform      = $info['waveform'] ?? null;
        $this->website       = $info['website'] ?? null;

        if (
            $this->file !== null
            && $this->file !== ''
            && $this->file !== '0'
        ) {
            $this->type    = strtolower(pathinfo($this->file, PATHINFO_EXTENSION));
            $this->mime    = Song::type_to_mime($this->type);
            $this->enabled = true;
        }
    }

    /**
     * build_cache
     * This attempts to reduce # of queries by asking for everything in the
     * browse all at once and storing it in the cache
     * @param array<int|string> $ids
     */
    public static function build_cache(array $ids): bool
    {
        if (empty($ids)) {
            return false;
        }

        // with the cache off these rows are discarded and the per-object queries still run, so this is a net loss
        if (!database_object::isCacheEnabled()) {
            return false;
        }

        $podcast_ids = [];
        foreach (self::getPodcastEpisodeRepository()->getRowsByIds($ids) as $row) {
            parent::add_to_cache('podcast_episode', (int) $row['id'], $row);
            if (!empty($row['podcast'])) {
                $podcast_ids[(int) $row['podcast']] = (int) $row['podcast'];
            }
        }

        // warm parent podcasts so getPodcastLink()/getPodcastName() hit cache instead of one query per row
        if ($podcast_ids !== []) {
            Podcast::build_cache(array_values($podcast_ids));
        }

        Art::build_cache($ids, 'podcast_episode');
        // one tag read for the page instead of one per episode
        Tag::build_object_tag_cache('podcast_episode', array_map(intval(...), $ids));

        return true;
    }

    /**
     * update_file
     * sets the file path
     */
    public static function update_file(string $path, int $id): void
    {
        // a blank path would clear the stored file, so a failed move leaves the old value in place
        if (!Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER) || trim($path) === '') {
            return;
        }

        self::getPodcastEpisodeRepository()->setFile($id, $path);
    }

    /**
     * update_utime
     * sets a new update time
     */
    public static function update_utime(int $episode_id, int $time = 0): void
    {
        if (!$time) {
            $time = time();
        }

        self::getPodcastEpisodeRepository()->setUpdateTime($episode_id, $time);
    }

    /**
     * @deprecated Inject by constructor
     */
    private static function getPodcastEpisodeRepository(): PodcastEpisodeRepositoryInterface
    {
        global $dic;

        return $dic->get(PodcastEpisodeRepositoryInterface::class);
    }

    /**
     * @deprecated inject dependency
     */
    private static function getStats(): Stats
    {
        global $dic;

        return $dic->get(Stats::class);
    }

    /**
     * Updates the state of an episode
     */
    public function change_state(PodcastEpisodeStateEnum $state): void
    {
        $this->getPodcastEpisodeRepository()->updateState($this, $state);
    }

    public function check_play_history(int $user, string $agent, int $date): bool
    {
        return self::getStats()->has_played_history('podcast_episode', $this, $user, $agent, $date);
    }

    /**
     * display_art
     * @param array{width: int, height: int} $size
     */
    public function display_art(array $size, bool $force = false): void
    {
        if (Art::has_db($this->id, 'podcast_episode')) {
            Art::display('podcast_episode', $this->id, (string) $this->get_fullname(), $size, $this->get_link());
        } elseif (Art::has_db($this->podcast, 'podcast') || $force) {
            Art::display('podcast', $this->podcast, (string) $this->get_fullname(), $size, $this->get_link());
        }
    }

    /**
     * get_default_art_kind
     */
    public function get_default_art_kind(): string
    {
        return 'default';
    }

    /**
     * get_description
     */
    public function get_description(): string
    {
        return scrub_out((string) $this->description);
    }

    /**
     * Get item get_f_album_disk_link.
     */
    public function get_f_album_disk_link(): string
    {
        return '';
    }

    /**
     * Get item get_f_album_link.
     */
    public function get_f_album_link(): string
    {
        return '';
    }

    /**
     * Get item f_link.
     */
    public function get_f_link(?string $title = null): string
    {
        // don't do anything if it's formatted
        if ($this->link_formatted === null) {
            $this->link_formatted = '<a href="' . $this->get_link() . '" title="' . scrub_out($this->get_fullname()) . '">' . scrub_out($title ?? $this->get_fullname()) . '</a>';
        }

        return $this->link_formatted;
    }

    /**
     * Return a formatted link to the parent object (if appliccable)
     */
    public function get_f_parent_link(): ?string
    {
        return $this->getPodcastLink();
    }

    /**
     * Get item f_time or f_time_h.
     */
    public function get_f_time(?bool $hours = false): string
    {
        $min = floor($this->time / 60);
        $sec = sprintf("%02d", ($this->time % 60));
        if (!$hours) {
            return $min . ":" . $sec;
        }

        $hour  = sprintf("%02d", floor($min / 60));
        $min_h = sprintf("%02d", ($min % 60));

        return $hour . ":" . $min_h . ":" . $sec;
    }

    /**
     * get_fullname
     */
    public function get_fullname(): ?string
    {
        return $this->title;
    }

    /**
     * Get item keywords for metadata searches.
     * @return array<string, array{important: bool, label: string, value: string}>
     */
    public function get_keywords(): array
    {
        return [
            'podcast' => [
                'important' => true,
                'label' => T_('Podcast'),
                'value' => $this->getPodcastName()
            ],
            'title' => [
                'important' => true,
                'label' => T_('Title'),
                'value' => (string) $this->get_fullname()
            ]
        ];
    }

    /**
     * Get item link.
     */
    public function get_link(): string
    {
        // don't do anything if it's formatted
        if ($this->link === null) {
            $web_path = AmpConfig::get_web_path('/client');

            $this->link = $web_path . '/podcast_episode.php?action=show&podcast_episode=' . $this->id;
        }

        return $this->link ?? '';
    }

    /**
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function get_medias(?string $filter_type = null): array
    {
        $medias = [];
        if ($filter_type === null || $filter_type === 'podcast_episode') {
            $medias[] = ['object_type' => LibraryItemEnum::PODCAST_EPISODE, 'object_id' => $this->id];
        }

        return $medias;
    }

    /**
     * @return array{object_type: LibraryItemEnum, object_id: int}
     */
    public function get_parent(): array
    {
        return [
            'object_type' => LibraryItemEnum::PODCAST,
            'object_id' => $this->podcast,
        ];
    }

    public function get_parent_fullname(): string
    {
        return $this->getAuthor();
    }

    /**
     * Get stream name.
     */
    public function get_stream_name(): string
    {
        return $this->getPodcastName() . " - " . $this->get_fullname();
    }

    /**
     * Get stream types.
     * @return list<string>
     */
    public function get_stream_types(?string $player = null): array
    {
        return Stream::get_stream_types_for_type($this->type, $player);
    }

    /**
     * Get transcode settings.
     * @param array{bitrate?: float|int, maxbitrate?: int, subtitle?: string, resolution?: string, quality?: int, frame?: float, duration?: float} $options
     * @return array{format?: string, command?: string}
     */
    public function get_transcode_settings(?string $target = null, ?string $player = null, array $options = []): array
    {
        return Stream::get_transcode_settings_for_media($this->type, $target, $player, 'song', $options);
    }

    public function get_user_owner(): ?int
    {
        return null;
    }

    public function getAuthor(): string
    {
        return scrub_out($this->author);
    }

    public function getBitrateFormatted(): string
    {
        return sprintf('%d-%s', (int) ($this->bitrate / 1000), strtoupper((string) $this->mode));
    }

    /**
     * Returns the id of the catalog the item is associated to
     */
    public function getCatalogId(): int
    {
        return $this->catalog;
    }

    public function getCategory(): string
    {
        return scrub_out($this->category);
    }

    public function getFile(): string
    {
        return (string) $this->file;
    }

    /**
     * Returns the filename of the media-item
     */
    public function getFileName(): string
    {
        return (isset($this->type))
            ? sprintf('%s - %s.%s', $this->getPodcastName(), $this->get_fullname(), $this->type)
            : '';
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getMediaType(): LibraryItemEnum
    {
        return LibraryItemEnum::PODCAST_EPISODE;
    }

    public function getPodcastId(): int
    {
        return $this->podcast;
    }

    public function getPodcastLink(): string
    {
        if ($this->podcast_link === null) {
            $podcast            = $this->getPodcastRepository()->findById($this->podcast);
            $this->podcast_link = (string) $podcast?->get_f_link();
        }

        return $this->podcast_link;
    }

    public function getPodcastName(): string
    {
        if ($this->podcast_name === null) {
            $podcast            = $this->getPodcastRepository()->findById($this->podcast);
            $this->podcast_name = (string) $podcast?->get_fullname();
        }

        return $this->podcast_name;
    }

    public function getPubDate(): DateTimeInterface
    {
        return new DateTime('@' . $this->pubdate);
    }

    public function getSizeFormatted(): string
    {
        return Ui::format_bytes($this->size);
    }

    public function getSource(): string
    {
        return (string) $this->source;
    }

    public function getState(): PodcastEpisodeStateEnum
    {
        return PodcastEpisodeStateEnum::tryFrom((string) $this->state) ?? PodcastEpisodeStateEnum::PENDING;
    }

    public function getWebsite(): string
    {
        return scrub_out($this->website);
    }

    /**
     * getYear
     */
    public function getYear(): string
    {
        return date("Y", $this->pubdate) ?: '';
    }

    /**
     * does the item have art?
     */
    public function has_art(): bool
    {
        if ($this->has_art === null) {
            $this->has_art = Art::has_db($this->podcast, 'podcast');
        }

        return $this->has_art ?? false;
    }

    public function isNew(): bool
    {
        return $this->getId() === 0;
    }

    public function isShownTo(?User $user): bool
    {
        return $this->isVisible($user) && Catalog::has_access($this->getCatalogId(), $user?->getId() ?? User::INTERNAL_SYSTEM_USER_ID);
    }

    /**
     * play_url
     * This function takes all the song information and correctly formats a
     * stream URL taking into account the downsmapling mojo and everything
     * else, this is the true function
     */
    public function play_url(string $additional_params = '', string $player = '', bool $local = false, int|string|null $uid = null, ?string $streamToken = null): string
    {
        if ($this->isNew() || !isset($this->type)) {
            return '';
        }

        if (!$uid) {
            // No user in the case of upnp. Set to 0 instead. required to fix database insertion errors
            $uid = Core::get_global('user')?->getId() ?? 0;
        }

        // set no use when using auth
        if (!AmpConfig::get('use_auth') && !AmpConfig::get('require_session')) {
            $uid = -1;
        }

        $media_name = $this->get_stream_name() . "." . $this->type;
        $media_name = preg_replace("/[^a-zA-Z0-9\. ]+/", "-", $media_name);
        // rawurlencode: a beautiful url puts the name in a path segment, where a '+' is a literal plus
        $media_name = rawurlencode((string) $media_name);

        $url = Stream::get_base_url($local, $streamToken) . "type=podcast_episode&oid=" . $this->id . "&uid=" . $uid . '&format=raw' . $additional_params;
        if ($player !== '') {
            $url .= "&player=" . $player;
        }

        $url .= "&name=" . $media_name;

        return Stream_Url::format($url);
    }

    /**
     * remove
     * Delete the object from disk and/or database where applicable.
     */
    public function remove(): bool
    {
        $this->getPodcastDeleter()->deleteEpisode([$this]);

        return true;
    }

    /**
     * set_played
     * this checks to see if the current object has been played
     * if not then it sets it to played. In any case it updates stats.
     * @param array{
     *     latitude?: float,
     *     longitude?: float,
     *     name?: string
     * } $location
     */
    public function set_played(int $user_id, string $agent, array $location, int $date): bool
    {
        // ignore duplicates or skip the last track
        if (!$this->check_play_history($user_id, $agent, $date)) {
            return false;
        }

        if (self::getStats()->insert('podcast_episode', $this->id, $user_id, $agent, $location, 'stream', $date)) {
            self::getStats()->insert('podcast', $this->podcast, $user_id, $agent, $location, 'stream', $date);
        }

        if (!$this->played && Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER)) {
            self::getPodcastEpisodeRepository()->setPlayed($this->id);
        }

        return true;
    }

    /**
     * update
     * This takes a key'd array of data and updates the current podcast episode
     * @param array{
     *     title?: string,
     *     website?: string,
     *     category: ?string,
     *     description?: ?string,
     *     author?: ?string,
     * } $data
     */
    public function update(array $data): int
    {
        $title   = $data['title'] ?? $this->title;
        $website = (isset($data['website']))
            ? filter_var(urldecode($data['website']), FILTER_VALIDATE_URL) ?: null
            : null;
        $category    = $data['category'] ?? null;
        $description = (isset($data['description'])) ? scrub_in(Dba::check_length((string) $data['description'], 4096)) : null;
        $author      = (isset($data['author'])) ? scrub_in(Dba::check_length((string) $data['author'], 64)) : null;

        $this->title       = $title;
        $this->website     = $website;
        $this->description = $description;
        $this->author      = $author;
        $this->category    = $category;

        $this->getPodcastEpisodeRepository()->update($this);

        return $this->id;
    }

    /**
     * @deprecated Inject dependency
     */
    private function getPodcastDeleter(): PodcastDeleterInterface
    {
        global $dic;

        return $dic->get(PodcastDeleterInterface::class);
    }

    /**
     * @deprecated Inject by constructor
     */
    private function getPodcastRepository(): PodcastRepositoryInterface
    {
        global $dic;

        return $dic->get(PodcastRepositoryInterface::class);
    }
}
