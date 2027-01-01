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

namespace Ampache\Module\Art;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Api\Ajax;
use Ampache\Module\Art\Collector\MetaTagCollectorModule;
use Ampache\Module\Art\Generated\GeneratedArtServiceInterface;
use Ampache\Module\Art\Mosaic\PlaylistArtBuilderInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Database\database_object;
use Ampache\Module\System\Core;
use Ampache\Module\Util\InterfaceImplementationChecker;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\UtilityFactoryInterface;
use Ampache\Module\Util\VaInfo;
use Ampache\Module\Util\WebFetcher\Exception\FetchFailedException;
use Ampache\Module\Util\WebFetcher\WebFetcherInterface;
use Ampache\Plugin\AmpacheDiscogs;
use Ampache\Plugin\AmpacheMusicBrainz;
use Ampache\Plugin\AmpacheTheaudiodb;
use Ampache\Repository\ImageRepositoryInterface;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\SongRepositoryInterface;
use RuntimeException;

/**
 * This class handles the images / artwork in ampache
 * This was initially in the album class, but was pulled out
 * to be more general and potentially apply to albums, artists etc
 */
class Art extends database_object
{
    /** @var int[] The square sizes the interface already generates, smallest first */
    public const array CANONICAL_SIZES = [64, 128, 200, 256, 300, 400, 512, 768, 1400];
    /** @var int[] The placeholder sizes shipped in public/images, smallest first */
    public const array FALLBACK_SIZES = [128, 200, 256, 384, 768];

    public const array VALID_TYPES = [
        'bmp',
        'gif',
        'jp2',
        'jpeg',
        'jpg',
        'png',
        'webp',
    ];

    protected const string DB_TABLENAME = 'image';

    /**
     * Aspect derived output sizes are rounded up to this step. display() scales the width by each
     * image's own ratio, so without rounding one stored size is generated per distinct ratio.
     */
    private const int EXPAND_STEP = 32;

    /** @var string The placeholder every type without one of its own falls back to */
    private const string FALLBACK_IMAGE = 'blankalbum';

    /** @var array<string, string> The placeholder image name for the types that ship one of their own */
    private const array FALLBACK_IMAGES = [
        'folder' => 'blankfolder',
        'podcast' => 'blankpodcast',
        'podcast_episode' => 'blankpodcast',
    ];

    /** 4096x4096: art with more pixels is not scaled down, so it is refused as before */
    private const int FIT_MAX_PIXELS = 16777216;

    public int $height         = 0;
    public ?int $id            = 0;
    public string $kind        = 'default';
    public int $object_id      = 0;
    public string $object_type = 'album';
    public ?string $raw        = null;
    public string $raw_mime    = '';
    public ?string $thumb      = null;
    public ?string $thumb_mime = null;
    public int $width          = 0;
    private bool $fallback     = false;

    /**
     * Constructor
     * Art constructor, takes the UID of the object and the object type.
     */
    public function __construct(
        ?int $uid = 0,
        string $type = 'album',
        string $kind = 'default',
    ) {
        if (!$uid || !$type || !$kind) {
            return;
        }

        if (self::is_valid_type($type)) {
            $this->object_type = $type;
            $this->object_id   = $uid;
            $this->kind        = $kind;
        }
    }

    /**
     * build_cache
     * This attempts to reduce # of queries by asking for everything in the
     * browse all at once and storing it in the cache, this can help if the
     * db connection is the slow point
     * @param array<int|string> $object_ids
     * @param list<string> $kinds
     */
    public static function build_cache(array $object_ids, ?string $type = null, array $kinds = ['default']): bool
    {
        if ($object_ids === []) {
            return false;
        }

        // with the cache off these rows are discarded and the per-object queries still run, so this is a net loss
        if (!database_object::isCacheEnabled()) {
            return false;
        }

        $ids      = array_values($object_ids);
        $with_art = [];

        foreach (self::getImageRepository()->getRowsByObjectIds($ids, $type) as $row) {
            parent::add_to_cache('art', $row['object_type'] . $row['object_id'] . $row['size'], $row);
            $with_art[(int) $row['object_id']] = true;
        }

        // an object with no image row at all is warm too, or url() reads it back one by one
        if ($type !== null) {
            foreach ($ids as $id) {
                if (!isset($with_art[(int) $id])) {
                    parent::add_to_cache('art_none_' . $type, (int) $id, [true]);
                }
            }
        }

        // also warm has_db_meta()'s per-object cache, so row rendering stops querying once per item
        if ($type !== null) {
            $remaining = [];
            foreach ($ids as $id) {
                foreach ($kinds as $kind) {
                    $remaining[$kind][(int) $id] = true;
                }
            }

            // has_db()/has_art()'s cache only ever looks at the default-kind original image
            $has_default_art = (in_array('default', $kinds, true))
                ? array_fill_keys(array_map(intval(...), $ids), false)
                : [];

            foreach (self::getImageRepository()->getOriginalRowsByObjectIds($ids, $type, $kinds) as $row) {
                $kind      = (string) $row['kind'];
                $object_id = (int) $row['object_id'];
                parent::add_to_cache('art_meta_' . $type . '_' . $kind, $object_id, $row);
                unset($remaining[$kind][$object_id]);

                if ($kind === 'default') {
                    $has_default_art[$object_id] = true;
                }
            }

            // an object with no art of a given kind is cached as such, so it is not read again on every miss
            foreach ($remaining as $kind => $object_ids_without_art) {
                foreach (array_keys($object_ids_without_art) as $object_id) {
                    parent::add_to_cache('art_meta_' . $type . '_' . $kind, $object_id, []);
                }
            }

            // also warm has_db()'s per-object cache, read by has_art()-style checks ahead of display()
            foreach ($has_default_art as $object_id => $hasArt) {
                parent::add_to_cache('art_has_db_' . $type, $object_id, [(int) $hasArt]);
            }
        }

        return true;
    }

    /**
     * canonical_size
     *
     * Snaps a client requested square size up onto the set the interface already generates, so a client
     * picking its own pixel count reuses a thumbnail instead of storing one of its own for good.
     * Null when the request is larger than anything generated, leaving the caller to serve the original.
     */
    public static function canonical_size(int $wanted): ?int
    {
        foreach (self::CANONICAL_SIZES as $available) {
            if ($wanted <= $available) {
                return $available;
            }
        }

        return null;
    }

    /**
     * @param array{width: int, height: int} $dimensions
     */
    public static function check_dimensions(array $dimensions, string $type = 'album'): bool
    {
        $width  = $dimensions['width'];
        $height = $dimensions['height'];

        if ($width > 0 && $height > 0) {
            $minw = self::_art_bound($type, 'min_width');
            $maxw = self::_art_bound($type, 'max_width');
            $minh = self::_art_bound($type, 'min_height');
            $maxh = self::_art_bound($type, 'max_height');

            // minimum width is set and current width is too low
            if ($minw > 0 && $width < $minw) {
                debug_event(self::class, sprintf('Image width not in range (min=%s, max=%s, current=%d).', $minw, $maxw, $width), 1);

                return false;
            }

            // max width is set and current width is too high
            if ($maxw > 0 && $width > $maxw) {
                debug_event(self::class, sprintf('Image width not in range (min=%s, max=%s, current=%d).', $minw, $maxw, $width), 1);

                return false;
            }

            if ($minh > 0 && $height < $minh) {
                debug_event(self::class, sprintf('Image height not in range (min=%s, max=%s, current=%d).', $minh, $maxh, $height), 1);

                return false;
            }

            if ($maxh > 0 && $height > $maxh) {
                debug_event(self::class, sprintf('Image height not in range (min=%s, max=%s, current=%d).', $minh, $maxh, $height), 1);

                return false;
            }
        }

        return true;
    }

    /**
     * delete_from_dir
     */
    public static function delete_from_dir(string $type, int $uid, ?string $kind = '', ?string $size = '', ?string $mime = ''): void
    {
        if ($type && $uid) {
            // there are 2 paths to clear for thumbs and art.
            if (empty($size)) {
                $path = self::get_dir_on_disk($type, $uid, 'thumbnail', (string) $kind);
                if ($path !== null) {
                    self::_delete_rec_dir(rtrim($path, '/'), $size, $mime);
                }

                $size = 'original';
            }

            $path = self::get_dir_on_disk($type, $uid, $size, (string) $kind);
            if ($path !== null) {
                self::_delete_rec_dir(rtrim($path, '/'), $size, $mime);
            }
        }
    }

    /**
     * Print an item's art. Returns false when nothing was printed.
     * @param array{width: int, height: int} $size
     */
    public static function display(
        string $object_type,
        int $object_id,
        string $name,
        array $size,
        ?string $link = null,
        bool $show_default = true,
        bool $thumb_link = true,
        string $kind = 'default',
    ): bool {
        $html = self::render($object_type, $object_id, $name, $size, $link, $show_default, $thumb_link, $kind);
        echo $html;

        return $html !== '';
    }

    /**
     * Duplicate an object associate images to a new object
     */
    public static function duplicate(string $object_type, int $old_object_id, int $new_object_id, ?string $new_object_type = null): void
    {
        $write_type = ($new_object_type !== null && self::is_valid_type($new_object_type))
            ? $new_object_type
            : $object_type;

        if (
            !$new_object_id
            || self::has_db($new_object_id, $write_type)
            || $old_object_id === $new_object_id
        ) {
            return;
        }

        if (AmpConfig::get('album_art_store_disk')) {
            foreach (self::getImageRepository()->findSizes($object_type, $old_object_id) as $row) {
                $image = self::_read_from_dir($row['size'], $object_type, $old_object_id, $row['kind'], $row['mime']);
                if ($image !== null) {
                    self::_write_to_dir($image, $row['size'], $write_type, $new_object_id, $row['kind'], $row['mime']);
                }
            }
        }

        self::getImageRepository()->duplicate($object_type, $old_object_id, $write_type, $new_object_id);
        debug_event(self::class, 'duplicate... type:' . $object_type . ' old_id:' . $old_object_id . ' new_type:' . $write_type . ' new_id:' . $new_object_id, 5);
    }

    /**
     * extension
     * This returns the file extension for the currently loaded art
     */
    public static function extension(?string $mime): string
    {
        if (empty($mime)) {
            return '';
        }

        $data      = explode('/', $mime);
        $extension = $data[1] ?? '';

        if ($extension === 'jpeg') {
            return 'jpg';
        }

        return $extension;
    }

    /**
     * fallback_edge
     *
     * The longest side a size string asks for, or 0 when it asks for none. Callers that draw rather than
     * resize need the number, not the nearest shipped file.
     */
    public static function fallback_edge(?string $size): int
    {
        if ($size !== null && preg_match('/^(\\d+)x(\\d+)$/', $size, $matches)) {
            return max((int) $matches[1], (int) $matches[2]);
        }

        return 0;
    }

    /**
     * fallback_image_name
     *
     * The placeholder file a type falls back to, so a caller cannot name one that was never shipped.
     */
    public static function fallback_image_name(string $type): string
    {
        return self::FALLBACK_IMAGES[$type] ?? self::FALLBACK_IMAGE;
    }

    /**
     * fallback_size
     *
     * Snaps a requested size onto a shipped placeholder. Anything else fell through to the full size image,
     * which is 660KB for a folder, so an unrecognised size took the largest file rather than the closest one.
     */
    public static function fallback_size(?string $size): string
    {
        // the full size image, for 'original' and anything bigger than the largest thumbnail
        if ($size === 'original') {
            return '';
        }

        $wanted = self::fallback_edge($size);
        foreach (self::FALLBACK_SIZES as $available) {
            if ($wanted <= $available) {
                return '_' . $available . 'x' . $available;
            }
        }

        return '';
    }

    /**
     * Gather metadata from plugin.
     * @param array<string, mixed> $options
     * @return array<int, array{
     *     url: string,
     *     mime: string,
     *     title: string
     * }>
     */
    public static function gather_metadata_plugin(
        AmpacheMusicBrainz|AmpacheTheaudiodb|AmpacheDiscogs $plugin,
        string $type,
        array $options,
    ): array {
        $gtypes     = [];
        $media_info = [];
        switch ($type) {
            case 'song':
                $media_info['mb_trackid'] = $options['mb_trackid'] ?? null;
                $media_info['title']      = $options['title'] ?? null;
                $media_info['artist']     = $options['artist'] ?? null;
                $media_info['album']      = $options['album'] ?? null;
                $gtypes[]                 = 'song';
                break;
            case 'album':
                $media_info['mb_albumid']       = $options['mb_albumid'] ?? null;
                $media_info['mb_albumid_group'] = $options['mb_albumid_group'] ?? null;
                $media_info['artist']           = $options['artist'] ?? null;
                $media_info['title']            = $options['album'] ?? null;
                $gtypes[]                       = 'music';
                $gtypes[]                       = 'album';
                break;
            case 'artist':
                $media_info['mb_artistid'] = $options['mb_artistid'] ?? null;
                $media_info['title']       = $options['artist'] ?? null;
                $gtypes[]                  = 'music';
                $gtypes[]                  = 'artist';
                break;
            case 'label':
                $media_info['mb_artistid'] = $options['mb_labelid'] ?? null;
                $media_info['title']       = $options['label'] ?? null;
                $gtypes[]                  = 'music';
                $gtypes[]                  = 'label';
                break;
        }

        $meta   = $plugin->get_metadata($gtypes, $media_info);
        $images = [];

        if (array_key_exists('art', $meta)) {
            $url      = $meta['art'];
            $ures     = pathinfo((string) $url);
            $images[] = [
                'url' => $url,
                'mime' => 'image/' . ($ures['extension'] ?? 'jpg'),
                'title' => $plugin->name
            ];
        }

        return $images;
    }

    /**
     * get_dir_on_disk
     */
    public static function get_dir_on_disk(string $type, int $uid, string $size, string $kind = '', bool $autocreate = false): ?string
    {
        if (!self::isSafePathSegment($type) || !self::isSafePathSegment($size) || ($kind !== '' && !self::isSafePathSegment($kind))) {
            debug_event(self::class, sprintf('get_dir_on_disk: refusing unsafe path segment (type=%s, size=%s, kind=%s)', $type, $size, $kind), 1);

            return null;
        }

        $path = AmpConfig::get('local_metadata_dir');
        if (!$path) {
            debug_event(self::class, 'local_metadata_dir setting is required to store art on disk.', 1);

            return null;
        }

        // Correctly detect the slash we need to use here
        $slash_type = (str_contains((string) $path, '/')) ? '/' : '\\';

        if ($size !== 'original') {
            $path .= $slash_type . 'thumbnail';
            if ($autocreate && !is_dir($path)) {
                mkdir($path, 0775);
            }
        }

        $path .= $slash_type . $type;
        if ($autocreate && !is_dir($path)) {
            mkdir($path, 0775);
        }

        $path .= $slash_type . $uid;
        if ($autocreate && !is_dir($path)) {
            mkdir($path, 0775);
        }

        if (!empty($kind)) {
            $path .= $slash_type . $kind;
            if ($autocreate && !is_dir($path)) {
                mkdir($path, 0775);
            }
        }

        return $path . $slash_type;
    }

    /**
     * get_fallback_url
     *
     * The placeholder shown when an object has no art. Every object of a type shares one url so the browser
     * caches a single copy instead of one per item, and it is a static file so the request never reaches php.
     */
    public static function get_fallback_url(string $type, ?string $size = null): string
    {
        $name = self::fallback_image_name($type);

        // a custom blank album is already a url of its own, and a type with its own placeholder keeps it
        if ($name === self::FALLBACK_IMAGE) {
            $custom = (string) AmpConfig::get('custom_blankalbum', '');
            if (str_starts_with($custom, 'http://') || str_starts_with($custom, 'https://')) {
                return $custom;
            }
        }

        $suffix = self::fallback_size($size);

        return AmpConfig::get_web_path() . '/images/' . $name . $suffix . '.png';
    }

    /**
     * get_from_source
     * This gets an image for the album art from a source as
     * defined in the passed array. Because we don't know where
     * it's coming from we are a passed an array that can look like
     * ['url'] = URL *** OPTIONAL ***
     * ['file'] = FILENAME *** OPTIONAL ***
     * ['raw'] = Actual Image data, already captured
     * ['raw_base64'] = The same, encoded so it can be held in the session
     * ['mosaic'] = The list whose covers are stitched together on demand
     * @param array{
     *     url?: string,
     *     file?: string,
     *     raw?: string,
     *     raw_base64?: string,
     *     mosaic?: array{object_id: int, limit: int},
     *     title?: string,
     *     db?: int,
     *     song?: string,
     * } $data
     */
    public static function get_from_source(array $data, string $type): string
    {
        if ($data === []) {
            return '';
        }

        // Already have the data, this often comes from id3tags
        if (isset($data['raw'])) {
            return $data['raw'];
        }

        // The session is a text column, so image bytes can only be held there encoded
        if (isset($data['raw_base64'])) {
            return (string) base64_decode($data['raw_base64'], true);
        }

        // Stitched from the list's own covers each time it's asked for, so nothing has to carry the bytes
        if (isset($data['mosaic']) && in_array($type, ['playlist', 'search', 'collection'], true)) {
            $className = ObjectTypeToClassNameMapper::map($type);
            $libitem   = new $className($data['mosaic']['object_id']);

            return ($libitem instanceof playlist_object)
                ? (string) $libitem->get_mosaic_art($data['mosaic']['limit'])
                : '';
        }

        // If it came from the database
        if (isset($data['db'])) {
            $row = self::getImageRepository()->getRowById((int) $data['db']);
            if ($row !== []) {
                if (AmpConfig::get('album_art_store_disk')) {
                    return (string) self::_read_from_dir(
                        'original',
                        (string) $row['object_type'],
                        (int) $row['object_id'],
                        (empty($row['kind'])) ? 'default' : (string) $row['kind'],
                        (string) ($row['mime'] ?? '')
                    );
                }

                return $row['image'];
            }
        } // came from the db

        // Check to see if it's a URL
        if (array_key_exists('url', $data) && filter_var($data['url'], FILTER_VALIDATE_URL)) {
            debug_event(self::class, 'CHECKING URL ' . $data['url'], 2);

            try {
                // Validates every redirect hop, not just the url as given, before following it
                return self::getWebFetcher()->fetch((string) $data['url']);
            } catch (FetchFailedException $error) {
                debug_event(self::class, 'Error getting art: ' . $error->getMessage(), 2);

                return '';
            }
        }

        // Check to see if it's a FILE
        if (isset($data['file'])) {
            $image_data = (Core::is_readable($data['file']))
                ? file_get_contents($data['file'])
                : false;
            if ($image_data === false || $image_data === '') {
                debug_event(self::class, 'Cannot read art file ' . $data['file'], 2);
            } else {
                return $image_data;
            }
        }

        // Check to see if it is embedded in id3 of a song
        if (isset($data['song'])) {
            $images = MetaTagCollectorModule::gatherFileArt($data['song']);
            foreach ($images as $image) {
                if (isset($data['title']) && $data['title'] == $image['title']) {
                    return $image['raw'];
                }
            }
        } // if data song

        return '';
    }

    /**
     * Get thumb size from thumb type.
     * @return array{width: int, height: int}
     * @deprecated use size parameter for art display
     */
    public static function get_thumb_size(int $thumb): array
    {
        $size = [];

        switch ($thumb) {
            case 1:
                // This is used by the now_playing / browse stuff
                $size['height'] = 100;
                $size['width']  = 100;
                break;
            case 2:
                // live stream, artist pages
                $size['height'] = 128;
                $size['width']  = 128;
                break;
            case 22:
                $size['height'] = 256;
                $size['width']  = 256;
                break;
            case 32:
                // Single Album & Podcast pages
                $size['height'] = 384;
                $size['width']  = 384;
                break;
            case 3:
                // This is used by the embedded web player
                $size['height'] = 80;
                $size['width']  = 80;
                break;
            case 5:
                // Web Player size
                $size['height'] = 32;
                $size['width']  = 32;
                break;
            case 6:
                // Video browsing size
                $size['height'] = 150;
                $size['width']  = 100;
                break;
            case 34:
                // small 34x34
                $size['height'] = 34;
                $size['width']  = 34;
                break;
            case 64:
                // medium 64x64
                $size['height'] = 64;
                $size['width']  = 64;
                break;
            case 174:
                // large 174x174
                $size['height'] = 174;
                $size['width']  = 174;
                break;
            case 700:
                // podcast/rss cover art: doubled to 1400x1400, the minimum size directories accept
                $size['height'] = 700;
                $size['width']  = 700;
                break;
            case 300:
                // extralarge, mega 300x300
            case 7:
                // Video page size
                $size['height'] = 300;
                $size['width']  = 200;
                break;
            case 8:
                // Video preview size
                $size['height'] = 200;
                $size['width']  = 470;
                break;
            case 9:
                // Video preview size
                $size['height'] = 84;
                $size['width']  = 150; // cel_cover max-width is 150px
                break;
            case 10:
                // Search preview size
                $size['height'] = 24;
                $size['width']  = 24;
                break;
            case 4:
                // Popup Web Player size
            case 11:
                // Large view browse size
            case 12:
                // Search preview size
                $size['height'] = 150;
                $size['width']  = 150;
                break;
            default:
                $size['height'] = 200;
                $size['width']  = 200;
                break;
        }

        // For @2x output
        $size['height'] *= 2;
        $size['width'] *= 2;

        return $size;
    }

    /**
     * The file size an upload form may enforce, 0 when art of this type is scaled down before its size is checked.
     */
    public static function getUploadLimit(string $type): int
    {
        $limit = AmpConfig::get_int('max_upload_size');
        if (function_exists('imagecreatefromstring') && (self::_art_bound($type, 'max_width') > 0 || self::_art_bound($type, 'max_height') > 0)) {
            $limit = 0;
        }

        return $limit;
    }

    /**
     * This check if an object has an associated image in db.
     */
    public static function has_db(int $object_id, string $object_type, ?string $kind = 'default', ?string $size = 'original'): bool
    {
        if (database_object::is_cached('art_has_db_' . $object_type, $object_id)) {
            $nb_img = database_object::get_from_cache('art_has_db_' . $object_type, $object_id)[0];

            return ($nb_img > 0);
        }

        $nb_img = self::getImageRepository()->countByObject($object_type, $object_id, (string) $size, (string) $kind);
        database_object::add_to_cache('art_has_db_' . $object_type, $object_id, [$nb_img]);

        return ($nb_img > 0);
    }

    /**
     * The message to show for an insert() that did not return true
     */
    public static function insertError(bool|string $insert): string
    {
        $text = T_('Art could not be located at this time. This may be due to write access error, or the file was not received correctly');
        if ($insert === 'check_dimensions') {
            $text = T_('Art file failed to insert, check the dimensions are correct.');
        }

        if ($insert === 'max_upload_size') {
            $text = T_('Art file failed to insert, check the size does not exceed the limit.');
        }

        return $text;
    }

    public static function is_valid_type(?string $type = null): bool
    {
        if (!$type) {
            return false;
        }

        return (
            InterfaceImplementationChecker::is_library_item($type)
            || $type === 'folder'
            || $type === 'user'
            // a wanted album is not in the library, but its gathered art is stored so it is not fetched every time
            || $type === 'wanted'
        );
    }

    /**
     * isPublic
     * Whether image.php will serve art to a caller that has no session, which decides both if an art url needs an
     * `auth` token and if a sessionless caller may link art at all. It reads the three keys through the same
     * ConfigContainer the check in AbstractShowAction uses, because a generator that disagreed with the enforcer
     * would hand out urls that are then refused: these are ini strings, so a raw `"false"` reads as true.
     */
    public static function isPublic(): bool
    {
        $config = self::getConfigContainer();

        return (
            $config->isFeatureEnabled(ConfigurationKeyEnum::PUBLIC_IMAGES)
            || !$config->isFeatureEnabled(ConfigurationKeyEnum::USE_AUTH)
            || !$config->isFeatureEnabled(ConfigurationKeyEnum::REQUIRE_SESSION)
        );
    }

    /**
     * Build the markup for an item's art, or an empty string when there is nothing to show.
     * @param array{width: int, height: int} $size
     */
    public static function render(
        string $object_type,
        int $object_id,
        string $name,
        array $size,
        ?string $link = null,
        bool $show_default = true,
        bool $thumb_link = true,
        string $kind = 'default',
    ): string {
        if (!self::is_valid_type($object_type)) {
            return '';
        }

        if ($object_type === 'video' && $kind !== 'default') {
            Video::generate_preview($object_id);
        }

        $art    = new Art($object_id, $object_type, $kind);
        $has_db = $art->has_db_meta();
        // Don't show any image if not available
        if (!$show_default && !$has_db) {
            return '';
        }

        // Expand wide art slightly if it's larger than the desired thumbnail size
        $expanded = false;
        if (!$thumb_link && $art->width && $art->height) {
            $src_ratio  = $art->width / $art->height;
            $dst_ratio  = $size['width'] / $size['height'];
            $difference = $src_ratio - $dst_ratio;
            if ($difference > 0.3) {
                // keep original height and widen a bit
                $size['width'] = (int) ($size['height'] * (min($src_ratio, 1.5)));
                $expanded      = true;
            }

            if ($difference < -0.1) {
                // extend the height a little bit and thin it out
                $size['height'] = (int) ($size['height'] * (min(($art->height / $art->width), 1.1)));
                $size['width']  = (int) ($size['height'] * (min($src_ratio, 0.8)));
                $expanded       = true;
            }
        }

        // double the image output size for display scaling
        $scale  = (AmpConfig::get('upscale_images', true)) ? 2 : 1;
        $out_w  = $size['width'] * $scale;
        $out_h  = $size['height'] * $scale;
        // the size above came from this image's own ratio, so asking for it verbatim stores a derivative
        // per ratio. Only the file we request is rounded, the markup below keeps the exact size.
        $out_size = ($expanded)
            ? self::_snap_expanded($out_w) . 'x' . self::_snap_expanded($out_h)
            : $out_w . 'x' . $out_h;

        $web_path = AmpConfig::get_web_path();
        $use_auth = !self::isPublic();

        $lightbox = ($link === null);
        if ($link === null) {
            $link = $web_path . "/image.php?object_id=" . $object_id . "&object_type=" . $object_type;
            if ($thumb_link) {
                $link .= "&size=" . $out_size;
            }

            if ($use_auth) {
                $link .= "&auth=" . session_id();
            }

            if ($kind !== 'default') {
                $link .= '&kind=' . $kind;
            }

            if ($has_db) {
                $link .= '&id=' . $art->id;
            }

            // the full size view of a drawn tile has to be the same drawing as the thumbnail
            $link .= self::generated_art_query();
        }

        $html = '<div class="item_art">';
        // A drawn tile is not the cover, and nothing on screen says so. The hover text does, while the
        // alt text stays the plain name so a listing is not read out as a paragraph per row.
        // $name is the object's plain-text title, so it is escaped here rather than at 40 call sites
        $name  = scrub_out($name);
        $hover = self::drawn_hover_title($name, !$has_db);
        $html .= '<a href="' . $link . '" title="' . $hover . '"';
        if ($lightbox) {
            $html .= ' data-lightbox';
        }

        $html .= ">";
        if ($has_db) {
            $imgurl = $web_path . "/image.php?object_id=" . $object_id . "&object_type=" . $object_type . "&size=" . $out_size;
            if ($use_auth) {
                $imgurl .= "&auth=" . session_id();
            }

            if ($kind !== 'default') {
                $imgurl .= '&kind=' . $kind;
            }

            // the thumbnail's row once build_cache() holds it, kept a year; else the original's, new on every replace
            $thumb = parent::get_from_cache('art', $object_type . $object_id . $out_size);
            $imgurl .= '&id=' . ($thumb['id'] ?? $art->id);
            $imgurl .= self::generated_art_query();
        } else {
            $suffix = self::generated_art_query();
            if ($suffix !== '') {
                $imgurl = $web_path . '/image.php?object_id=' . $object_id . '&object_type=' . $object_type
                    . '&size=' . $out_size . $suffix;
                if ($use_auth) {
                    $imgurl .= '&auth=' . session_id();
                }
            } else {
                // one shared url for every item with no art, so the browser fetches and caches the placeholder once
                $imgurl = self::get_fallback_url($object_type, $out_size);
            }
        }

        $html .= '<img src="' . $imgurl . '" alt="' . $name . '" height="' . $size['height'] . '" width="' . $size['width'] . '" loading="lazy" decoding="async" />';

        // don't put the play icon on really large images.
        if ($size['width'] == 150 && $size['height'] == 150) {
            $html .= '<div class="item_art_play_150">';
            $html .= Ajax::text(
                '?page=stream&action=directplay&object_type=' . $object_type . '&object_id=' . $object_id,
                '<span class="item_art_play_icon" title="' . T_('Play') . '"></span>',
                'directplay_art_' . $object_type . '_' . $object_id
            );
            $html .= "</div>";
        }

        if ($lightbox) {
            $user      = Core::get_global('user');
            $className = ObjectTypeToClassNameMapper::map($object_type);
            /** @var class-string<library_item> $className */
            $libitem = new $className($object_id);
            $html .= '<div class="item_art_actions">';
            if (
                $user instanceof User
                && (
                    $user->has_access(AccessLevelEnum::CONTENT_MANAGER)
                    || (
                        $user->has_access(AccessLevelEnum::USER)
                        && $user->id == $libitem->get_user_owner()
                    )
                )
            ) {
                $html .= "<a href=\"javascript:NavigateTo('" . $web_path . "/arts.php?action=show_art_dlg&object_type=" . $object_type . "&object_id=" . $object_id . "&burl=' + getCurrentPage());\">";
                $html .= Ui::get_material_symbol('edit', T_('Edit/Find Art'));
                $html .= "</a>";
                if ($has_db) {
                    $html .= "<a href=\"javascript:NavigateTo('" . $web_path . "/arts.php?action=clear_art&object_type=" . $object_type . "&object_id=" . $object_id . '&kind=' . $kind . "&burl=' + getCurrentPage());\" data-confirm=\"" . T_('Do you really want to reset art?') . '">';
                    $html .= Ui::get_material_symbol('close', T_('Reset Art'));
                    $html .= "</a>";
                }
            }

            $html .= "</div>";
        }

        $html .= "</a>\n";
        $html .= "</div>";

        return $html;
    }

    /**
     * url
     * This returns the constructed URL for the art in question
     */
    public static function url(int $uid, string $type, ?string $sid = null, ?int $thumb = null): ?string
    {
        if (!self::is_valid_type($type)) {
            return null;
        }

        // a private list's art is checked even when images are public, so a caller's token stays on list urls
        if (self::isPublic() && ($sid === null || !in_array($type, ['playlist', 'search'], true))) {
            $sid = 'none';
        } else {
            // Falls back to `none` (so no token is appended) when the caller has no session of its own; callers that
            // cannot supply one must check isPublic() and skip the art entirely rather than emit a url image.php denies.
            $sid = ($sid)
                ? scrub_out($sid)
                : scrub_out(session_id() ?: 'none');
        }

        $has_gd = self::_hasGD();
        $mime   = null;
        $art_id = null;

        $size = 'original';
        if ($has_gd && $thumb !== null) {
            $size_array = self::get_thumb_size($thumb);
            $size       = $size_array['width'] . 'x' . $size_array['height'];
        }

        if (parent::is_cached('art_none_' . $type, $uid)) {
            return self::get_fallback_url($type, $size);
        }

        $key = $type . $uid . $size;
        if (parent::is_cached('art', $key)) {
            $row    = parent::get_from_cache('art', $key);
            $mime   = $row['mime'];
            $art_id = $row['id'] ?? null;
        }

        if (empty($mime)) {
            $repository = self::getImageRepository();
            $row        = $repository->findByObjectAndSize($type, $uid, $size);

            if ($row !== []) {
                parent::add_to_cache('art', $key, $row);
                $mime   = $row['mime'];
                $art_id = $row['id'];
            } elseif ($size === 'original') {
                // the fallback read below asks the very same question
                return self::get_fallback_url($type, $size);
            } else {
                $row = $repository->findByObjectAndSize($type, $uid, 'original');

                if ($row !== []) {
                    parent::add_to_cache('art', $key, $row);
                    $mime = $row['mime'];
                } else {
                    // no row of any size, so image.php would answer with the placeholder; point straight at it
                    return self::get_fallback_url($type, $size);
                }
            }
        }

        $extension = self::extension($mime);
        if (
            $extension === ''
            || $extension === '0'
        ) {
            $extension = 'jpg';
        }

        if (
            $type !== 'user'
            && AmpConfig::get('stream_beautiful_url')
            && $size !== 'original'
        ) {
            // e.g. https://demo.ampache.dev/play/art/{sessionid}/artist/1240/{imageid}/size400x400.png
            // the image id is a path segment so the url still ends in its extension, which podcast feeds require
            $url = AmpConfig::get_web_path() . '/play/art/' . $sid . '/' . scrub_out($type) . '/' . $uid . '/'
                . (($art_id !== null) ? $art_id . '/' : '')
                . 'size' . $size . '.' . $extension;
        } else {
            $actionStr = ($type === 'user')
                    ? 'action=show_user_avatar&'
                    : '';
            $url = AmpConfig::get_web_path() . '/image.php?' . $actionStr . 'object_id=' . $uid . '&object_type=' . scrub_out($type);
            if ($sid !== 'none') {
                $url .= '&auth=' . $sid;
            }

            if ($size !== 'original') {
                $url .= '&size=' . $size;
            }

            if ($art_id !== null) {
                $url .= '&id=' . $art_id;
            }

            $url .= '&name=' . 'art.' . $extension;
        }

        return $url;
    }

    /**
     * Reads `<type>_art_<bound>` when set, falling back to `art_<bound>`, then the legacy `album_art_<bound>`.
     */
    private static function _art_bound(string $type, string $bound): int
    {
        // @todo drop the `album_art_*` fallback in Ampache9, once `art_*` has had a full release to replace it
        return (int) (AmpConfig::get($type . '_art_' . $bound) ?? AmpConfig::get('art_' . $bound) ?? AmpConfig::get('album_art_' . $bound, 0));
    }

    /**
     * _delete_rec_dir
     */
    private static function _delete_rec_dir(string $path, ?string $size = '', ?string $mime = ''): void
    {
        $has_size = $size && $mime && preg_match('/^[0-9]+x[0-9]+$/', $size);

        if ($has_size) {
            debug_event(self::class, 'Deleting ' . $path . ' by file size... ' . $size, 5);
        } else {
            debug_event(self::class, 'Deleting ' . $path . ' directory...', 5);
        }

        if (Core::is_readable($path)) {
            $scandir = scandir($path) ?: [];
            foreach ($scandir as $file) {
                if ('.' === $file || '..' === $file) {
                    continue;
                }

                if (is_dir($path . '/' . $file)) {
                    self::_delete_rec_dir(rtrim($path, '/') . '/' . $file, $size);
                } elseif ($has_size) {
                    // If we are deleting a specific size, check the file name
                    if (!str_ends_with($file, '-' . $size . '.' . self::extension($mime))) {
                        continue;
                    }

                    debug_event(self::class, 'Found ' . $file, 5);
                }

                if (is_file($path . '/' . $file)) {
                    unlink($path . '/' . $file);
                }
            }

            // Don't delete the whole directory if you're keeping the original image
            if (!$has_size) {
                rmdir($path);
            }
        }
    }

    private static function _hasGD(): bool
    {
        return (
            AmpConfig::get('resize_images')
            && ((extension_loaded('gd') || extension_loaded('gd2')) && function_exists('gd_info'))
        );
    }

    /**
     * _read_from_dir
     */
    private static function _read_from_dir(string $sizetext, string $type, int $uid, string $kind, string $mime): ?string
    {
        $path = self::get_dir_on_disk($type, $uid, $sizetext, $kind);
        if (!$path) {
            return null;
        }

        $path .= "art-" . $sizetext . '.' . self::extension($mime);

        if ($sizetext !== 'original') {
            // move old art thumbnails to the new location
            $base_path = self::get_dir_on_disk($type, $uid, 'original', $kind);
            if ($base_path && Core::is_readable($base_path)) {
                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0775, true);
                }

                $base_path .= "art-" . $sizetext . "." . self::extension($mime);
                if (Core::is_readable($base_path) && !Core::is_readable($path)) {
                    rename($base_path, $path);
                } elseif (Core::is_readable($base_path)) {
                    unlink($base_path);
                }
            }
        }

        if (!Core::is_readable($path)) {
            debug_event(self::class, 'Local image art ' . $path . ' cannot be read.', 1);

            return null;
        }

        $image = file_get_contents($path);

        return ($image === false)
            ? null
            : $image;
    }

    /**
     * _snap_expanded
     *
     * Rounds up to EXPAND_STEP. Only ever applied to a dimension the aspect expansion computed.
     */
    private static function _snap_expanded(int $value): int
    {
        return (int) (ceil($value / self::EXPAND_STEP) * self::EXPAND_STEP);
    }

    /**
     * _write_to_dir
     */
    private static function _write_to_dir(
        string $source,
        string $sizetext,
        string $type,
        int $uid,
        string $kind,
        ?string $mime,
    ): bool {
        $path = self::get_dir_on_disk($type, $uid, $sizetext, $kind, true);
        if (!$path) {
            return false;
        }

        if (!is_dir($path)) {
            debug_event(self::class, 'Local image art directory ' . $path . ' does not exist.', 1);

            return false;
        }

        if ($sizetext !== 'original') {
            // remove old art thumbnails if they still exist
            $base_path = self::get_dir_on_disk($type, $uid, 'original', $kind);
            if ($base_path && Core::is_readable($base_path)) {
                $base_path .= "art-" . $sizetext . "." . self::extension($mime);
                if (Core::is_readable($base_path)) {
                    unlink($base_path);
                }
            }
        }

        $path .= "art-" . $sizetext . "." . self::extension($mime);
        if (Core::is_readable($path)) {
            unlink($path);
        }

        // insert() drops the blob from the database when this returns true, so a failed write must say so
        if (file_put_contents($path, $source) === false) {
            debug_event(self::class, 'Local image art ' . $path . ' cannot be written.', 1);

            return false;
        }

        return true;
    }

    /**
     * The hover text, telling the listener a tile was drawn and what it was drawn from.
     *
     * Only claimed when the item holds no art row at all, which is the only case display() can be sure
     * about: finding out whether an existing row still has its data behind it means loading the image,
     * and a browse page would load fifty of them just to write its html. So this understates rather
     * than risks calling a real cover a drawing.
     */
    private static function drawn_hover_title(string $escapedName, bool $missing): string
    {
        if (!$missing || self::generated_art_query() === '') {
            return $escapedName;
        }

        /* HINT: %1$s is the item name, %2$s says what the drawing was made from */
        // the name arrives escaped, so only the translated half is escaped here
        return sprintf(T_('%1$s — %2$s'), $escapedName, scrub_out(T_('no cover yet')));
    }

    /**
     * The query string that pins a drawn tile, or an empty string when nothing would be drawn.
     *
     * It goes on every image url, not only the ones we expect to fall back. An item can hold an image
     * row whose data has gone missing, and display() only knows the row is there while image.php is the
     * one that finds out the data is not: those urls end up drawn too. Naming the template on all of
     * them also means switching template changes the url, so the browser fetches the new tile instead
     * of handing back the one it already had.
     */
    private static function generated_art_query(): string
    {
        $generated = self::getGeneratedArt();
        if (!$generated->isEnabled()) {
            return '';
        }

        return '&generate=1&template=' . rawurlencode($generated->resolveTemplate()->getId());
    }

    /**
     * @deprecated Inject dependency
     */
    private static function getConfigContainer(): ConfigContainerInterface
    {
        global $dic;

        return $dic->get(ConfigContainerInterface::class);
    }

    private static function getGeneratedArt(): GeneratedArtServiceInterface
    {
        global $dic;

        return $dic->get(GeneratedArtServiceInterface::class);
    }

    /**
     * @deprecated inject dependency
     */
    private static function getImageRepository(): ImageRepositoryInterface
    {
        global $dic;

        return $dic->get(ImageRepositoryInterface::class);
    }

    /**
     * @deprecated inject dependency
     */
    private static function getWebFetcher(): WebFetcherInterface
    {
        global $dic;

        return $dic->get(WebFetcherInterface::class);
    }

    /**
     * A path segment interpolated into an on-disk art path must name a single component, never traverse out of it.
     */
    private static function isSafePathSegment(string $segment): bool
    {
        return $segment === basename($segment) && !str_contains($segment, '..');
    }

    /**
     * generate_thumb
     * Automatically resizes the image for thumbnail viewing.
     * Only works on gif/jpg/png/bmp. Fails if PHP-GD isn't available
     * or lacks support for the requested image type.
     * @param array{width: int, height: int} $size
     * @return array{thumb?: string, thumb_mime?: string}
     */
    public function generate_thumb(string $image, array $size, string $mime): array
    {
        $test_size = $this->_test_size($image);
        if ($test_size !== true) {
            debug_event(self::class, 'Not inserting thumbnail, failed check: ' . $test_size, 1);

            return [];
        }

        if (!$this->_test_image($image)) {
            debug_event(self::class, 'Not trying to generate thumbnail, invalid data passed', 1);

            return [];
        }

        if (!self::_hasGD()) {
            debug_event(self::class, 'PHP-GD Not found - unable to resize art', 1);

            return [];
        }

        $source = imagecreatefromstring($image);
        if (!$source) {
            debug_event(self::class, 'Failed to create Image from string - Source Image is damaged / malformed', 2);

            return [];
        }

        $src_width  = imagesx($source);
        $src_height = imagesy($source);
        $dst_width  = (int) $size['width'];
        $dst_height = (int) $size['height'];

        // Calculate aspect ratios
        $src_ratio  = $src_width / $src_height;
        $dst_ratio  = $dst_width / $dst_height;
        $difference = $src_ratio - $dst_ratio;
        if ($difference > 0.3 || $difference < -0.3) {
            if ($difference > 0.3) {
                // Source is wider than destination, crop width
                $new_width  = (int) ($src_height * $dst_ratio);
                $new_height = $src_height;
                $src_x      = (int) (($src_width - $new_width) / 2);
                $src_y      = 0;
            } else {
                // Source is taller than destination, crop height, with upward bias
                $new_width     = $src_width;
                $new_height    = (int) ($src_width / $dst_ratio);
                $src_x         = 0;
                $center_offset = ($src_height - $new_height) / 2;
                $src_y         = (int) ($center_offset * 0.8);
            }
        } else {
            $new_width     = $src_width;
            $new_height    = $src_height;
            $src_x         = 0;
            $center_offset = ($src_height - $new_height) / 2;
            $src_y         = (int) ($center_offset * 0.8);
        }

        if ($dst_width < 1 || $dst_height < 1) {
            debug_event(self::class, 'Invalid thumbnail size: ' . $dst_width . 'x' . $dst_height, 1);

            return [];
        }

        $thumbnail = imagecreatetruecolor($dst_width, $dst_height);

        imagecopyresampled($thumbnail, $source, 0, 0, $src_x, $src_y, $dst_width, $dst_height, $new_width, $new_height);

        $data = explode('/', $mime);
        $type = (($data[1] ?? '') !== '') ? strtolower($data[1]) : 'jpg';

        // Start output buffer
        ob_start();

        // Generate the image to our OB
        switch ($type) {
            case 'jpg':
            case 'jpeg':
            case 'jpg?v=2':
            case '(null)':
                imagejpeg($thumbnail, null, 75);
                $mime_type = image_type_to_mime_type(IMAGETYPE_JPEG);
                break;
            case 'gif':
                imagegif($thumbnail);
                $mime_type = image_type_to_mime_type(IMAGETYPE_GIF);
                break;
            case 'bmp':
            case 'png':
                // Turn bmps into pngs
                imagepng($thumbnail);
                $mime_type = image_type_to_mime_type(IMAGETYPE_PNG);
                break;
            case 'webp':
                imagewebp($thumbnail);
                $mime_type = image_type_to_mime_type(IMAGETYPE_WEBP);
                break;
            default:
                $mime_type = null;
        }

        if ($mime_type === null) {
            debug_event(self::class, 'Error: No mime type found using: ' . $mime, 2);

            return [];
        }

        $data = (string) ob_get_contents();
        ob_end_clean();

        if ($data === '') {
            debug_event(self::class, 'Unknown Error resizing art', 1);

            return [];
        }

        return [
            'thumb' => $data,
            'thumb_mime' => $mime_type,
        ];
    }

    /**
     * get
     * This returns the art for our current object, this can
     * look in the database and will return the thumb if it
     * exists, if it doesn't depending on settings it will try
     * to create it.
     */
    public function get(string $size = 'original', bool $fallback = false): string
    {
        // Get the data either way (allow forcing to fallback image)
        if (!$this->has_db_info($size, $fallback)) {
            return '';
        }

        if ($size === 'original' || !$this->thumb) {
            return $this->raw ?? '';
        }

        return $this->thumb;
    }

    /**
     * get_image
     * fill the default image raw, mime and thumb details
     */
    public function get_image(bool $fallback = false, ?string $size = null): bool
    {
        $results = self::getImageRepository()->getOriginalRow($this->object_type, $this->object_id, $this->kind);

        if ($results !== []) {
            $raw = (AmpConfig::get('album_art_store_disk'))
                ? (string) self::_read_from_dir($results['size'], $this->object_type, $this->object_id, $this->kind, (string) ($results['mime'] ?? ''))
                : '';

            // insert() keeps the image in the database whenever the disk write fails, so the read has to look there too
            if ($raw === '') {
                $raw = (string) ($results['image'] ?? '');
            }

            if ($raw === '') {
                return false;
            }

            $this->raw      = $raw;
            $this->raw_mime = (string) ($results['mime'] ?? '');
            $this->id       = (int) $results['id'];
            $this->width    = (int) $results['width'];
            $this->height   = (int) $results['height'];
        }

        // return a default image if fallback is requested
        if (!$this->raw && $fallback) {
            // A playlist can stand in a mosaic of its own covers rather than the blank placeholder.
            // Keep it once it is built: it becomes the playlist's art, so it is served from the image
            // table from here on instead of being stitched together again on every render.
            $mosaic = $this->_get_playlist_mosaic();
            if ($mosaic !== null) {
                $this->insert($mosaic, 'image/png');
                $this->raw      = $mosaic;
                $this->raw_mime = 'image/png';
            } else {
                $this->raw      = $this->_get_blankalbum($size);
                $this->raw_mime = 'image/png';
                $this->fallback = true;
            }
        }

        // If we get nothing return false
        return ((bool) $this->raw);
    }

    /**
     * get_thumb
     * Returns the specified resized image.  If the requested size doesn't
     * already exist, create and cache it.
     * @param array{width: int, height: int} $size
     * @return array{thumb?: string, thumb_mime?: string}
     */
    public function get_thumb(array $size): array
    {
        $sizetext = $size['width'] . 'x' . $size['height'];
        $results  = self::getImageRepository()->getRowBySize($sizetext, $this->object_type, $this->object_id, $this->kind);
        if ($results !== []) {
            $image = (AmpConfig::get('album_art_store_disk'))
                ? self::_read_from_dir($sizetext, $this->object_type, $this->object_id, $this->kind, (string) ($results['mime'] ?? ''))
                : $results['image'];

            // insert() keeps the image in the database whenever the disk write fails, so the read has to look there too
            if (empty($image)) {
                $image = $results['image'];
            }

            if ($image != null) {
                return ['thumb' => $image, 'thumb_mime' => (string) ($results['mime'] ?? '')];
            }

            debug_event(self::class, 'Thumb entry found in database but associated data cannot be found.', 3);
        }

        // If we didn't get a result try again
        $results = [];
        if (!$this->raw && $this->thumb) {
            $results = $this->generate_thumb($this->thumb, $size, $this->raw_mime);
        }

        if ($this->raw) {
            $results = $this->generate_thumb($this->raw, $size, $this->raw_mime);
        }

        if ($results !== [] && isset($results['thumb']) && isset($results['thumb_mime'])) {
            $this->save_thumb($results['thumb'], $results['thumb_mime'], $size);
        }

        return $results;
    }

    public function getId(): int
    {
        return $this->id ?: 0;
    }

    /**
     * Resolve the art file for a size, without emitting it
     *
     * This is the same selection `show()` performs, but it hands the image back instead of writing
     * it straight to the output, so a caller can build a response from it.
     *
     * @return array{data: string, mime: string}|null null when there is no art to show
     */
    public function getImage(string $size, bool $fallback): ?array
    {
        if (!$this->has_db_info($size, $fallback)) {
            return null;
        }

        if (
            $size
            && preg_match('/^[0-9]+x[0-9]+$/', $size)
        ) {
            if ($this->thumb && $this->thumb_mime) {
                // found the thumb by looking up the size
                return [
                    'data' => $this->thumb,
                    'mime' => $this->thumb_mime,
                ];
            }

            if (self::_hasGD()) {
                // resize the image if requested
                $dimensions = explode('x', $size);
                $width      = (int) $dimensions[0];
                $height     = (int) $dimensions[1];
                if ($width === 0 || $height === 0) {
                    return null;
                }

                $thumb = $this->get_thumb(['width' => $width, 'height' => $height]);
                if ($thumb !== [] && isset($thumb['thumb'], $thumb['thumb_mime'])) {
                    return [
                        'data' => (string) $thumb['thumb'],
                        'mime' => (string) $thumb['thumb_mime'],
                    ];
                }

                return null;
            }
        }

        return [
            'data' => (string) $this->raw,
            'mime' => $this->raw_mime,
        ];
    }

    /**
     * has_db_info
     * This pulls the information out from the database, depending
     * on if we want to resize and if there is not a thumbnail go
     * ahead and try to resize
     */
    public function has_db_info(string $size = 'original', bool $fallback = false): bool
    {
        if (
            $size === 'original'
            || !self::_hasGD()
        ) {
            return $this->get_image($fallback, $size);
        }

        if (preg_match('/^[0-9]+x[0-9]+$/', $size)) {
            $dimensions           = explode('x', $size);
            $width                = (int) $dimensions[0];
            $height               = (int) $dimensions[1];
            $thumb_size           = [];
            $thumb_size['width']  = $width;
            $thumb_size['height'] = $height;
        } else {
            $width      = 0;
            $height     = 0;
            $thumb_size = [
                'width' => 275,
                'height' => 275
            ];
        }

        // Thumbnails might already be in the database
        $results = self::getImageRepository()->findThumbnail($this->object_type, $this->object_id, $size, $this->kind, $width, $height);
        if ($results !== []) {
            $this->id         = (int) $results['id'];
            $this->width      = (int) $results['width'];
            $this->height     = (int) $results['height'];
            $this->thumb_mime = $results['mime'];
            $this->thumb      = (AmpConfig::get('album_art_store_disk'))
                ? (string) self::_read_from_dir($results['size'], $this->object_type, $this->object_id, $this->kind, $results['mime'])
                : $results['image'];

            // insert() keeps the image in the database whenever the disk write fails, so the read has to look there too
            if (empty($this->thumb)) {
                $this->thumb = (string) ($results['image'] ?? '');
            }

            if (!empty($this->thumb)) {
                return true;
            }
        }

        // If there is no thumb in the database and we want one we have to generate it
        if ($this->get_image($fallback, $size)) {
            $data = ($this->raw)
                ? $this->generate_thumb($this->raw, $thumb_size, $this->raw_mime)
                : [];

            // thumb wasn't generated
            if ($data === [] || !isset($data['thumb']) || !isset($data['thumb_mime'])) {
                debug_event(self::class, 'Art id {' . $this->id . '} Unable to generate thumbnail for ' . $this->object_type . ': ' . $this->object_id, 1);

                return false;
            }

            if (!$this->fallback) {
                $this->save_thumb($data['thumb'], $data['thumb_mime'], $thumb_size);
            }

            $this->thumb      = $data['thumb'];
            $this->thumb_mime = $data['thumb_mime'];

            return true;
        }

        return false;
    }

    /**
     * Fills id/width/height from the database without reading the file off disk.
     */
    public function has_db_meta(): bool
    {
        $index = 'art_meta_' . $this->object_type . '_' . $this->kind;
        if (database_object::is_cached($index, $this->object_id)) {
            $row = database_object::get_from_cache($index, $this->object_id);
        } else {
            // the meta reader, not the one that carries the image itself
            $row = self::getImageRepository()->getOriginalRowsByObjectIds([$this->object_id], $this->object_type, [$this->kind])[0] ?? [];
            database_object::add_to_cache($index, $this->object_id, $row);
        }

        if ($row === []) {
            return false;
        }

        $this->id       = (int) $row['id'];
        $this->width    = (int) $row['width'];
        $this->height   = (int) $row['height'];
        $this->raw_mime = (string) ($row['mime'] ?? '');

        return true;
    }

    /**
     * Stores the image in the database; its mime is read from the image, the one passed is only a fallback.
     * With $write_tags false the image stays out of the song files even when the write_tags option is on.
     */
    public function insert(string $source, ?string $mime = '', bool $write_tags = true): bool|string
    {
        // Disabled in demo mode cause people suck and upload porn
        if (AmpConfig::get('demo_mode')) {
            return false;
        }

        $source = $this->_fit_to_max($source);

        $test_size = $this->_test_size($source);
        if ($test_size !== true) {
            debug_event(self::class, 'Not inserting image for ' . $this->object_type . ' ' . $this->object_id . ', failed check: ' . $test_size, 1);

            return $test_size;
        }

        // Check to make sure we like this image
        if (!$this->_test_image($source)) {
            debug_event(self::class, 'Not inserting image for ' . $this->object_type . ' ' . $this->object_id . ', invalid data passed', 1);

            return false;
        }

        $dimensions = Core::image_dimensions($source);
        $width      = $dimensions['width'];
        $height     = $dimensions['height'];
        $sizetext   = 'original';

        if (!self::check_dimensions($dimensions, $this->object_type)) {
            debug_event(self::class, 'Not inserting image for ' . $this->object_type . ' ' . $this->object_id . ', dimensions are wrong (' . $width . 'x' . $height . ')', 1);

            return 'check_dimensions';
        }

        // Trust the image data over the caller
        $mime = Core::image_mime($source) ?? ((empty($mime)) ? 'image/jpeg' : $mime);
        // Blow it away!
        $this->reset();
        $picturetypeid = ($this->object_type === 'album') ? 3 : 8;

        if ($write_tags && AmpConfig::get('write_tags', false)) {
            $className = ObjectTypeToClassNameMapper::map($this->object_type);
            /** @var library_item $object */
            $object = new $className($this->object_id);
            $songs  = [];
            debug_event(self::class, 'Inserting ' . $this->object_type . ' image' . $object->get_fullname() . ' for song files.', 5);
            if ($this->object_type === 'album') {
                // Use special treatment for albums
                $songs = $this->getSongRepository()->getByAlbum($object->getId());
            } elseif ($this->object_type === 'artist') {
                // Use special treatment for artists
                $songs = $this->getSongRepository()->getByArtist($object->getId());
            }

            global $dic;
            $utilityFactory = $dic->get(UtilityFactoryInterface::class);

            foreach ($songs as $song_id) {
                $song = new Song($song_id);
                // the tags of a format nothing can write back would be read and built only to be dropped again
                if ($song->file === null || !VaInfo::canWriteTags($song->file)) {
                    continue;
                }

                $description = ($this->object_type === 'artist') ? $song->get_parent_fullname() : $object->get_fullname();
                $vainfo      = $utilityFactory->createVaInfo(
                    $song->file
                );

                $ndata      = [];
                $data       = $vainfo->read_id3();
                $fileformat = $data['fileformat'] ?? '';
                $apics      = ($fileformat == 'flac' || $fileformat == 'ogg')
                    ? $data['flac']['PICTURE'] ?? null
                    : $data['id3v2']['APIC'] ?? null;

                /* is the file flac or mp3? */
                $apic_typeid = ($fileformat == 'flac' || $fileformat == 'ogg')
                    ? 'typeid'
                    : 'picturetypeid';
                $apic_mimetype = ($fileformat == 'flac' || $fileformat == 'ogg')
                    ? 'image_mime'
                    : 'mime';
                $new_pic = [
                    'data' => $source,
                    'description' => $description,
                    'mime' => $mime,
                    'picturetypeid' => $picturetypeid,
                ];

                if (is_null($apics)) {
                    $ndata['attached_picture'][] = $new_pic;
                } else {
                    switch (count($apics)) {
                        case 1:
                            $idx = $this->_check_for_duplicate($apics, $ndata, $new_pic, $apic_typeid);
                            if (is_null($idx)) {
                                $ndata['attached_picture'][] = $new_pic;
                                $ndata['attached_picture'][] = [
                                    'data' => $apics[0]['data'],
                                    'description' => $apics[0]['description'],
                                    'mime' => $apics[0][$apic_mimetype],
                                    'picturetypeid' => $apics[0][$apic_typeid],
                                ];
                            }

                            break;
                        case 2:
                            $idx = $this->_check_for_duplicate($apics, $ndata, $new_pic, $apic_typeid);
                            if (is_null($idx)) {
                                $ndata['attached_picture'][0] = $new_pic;
                            } else {
                                $apicsId                             = ($idx === 0) ? 1 : 0;
                                $ndata['attached_picture'][$apicsId] = [
                                    'data' => $apics[$apicsId]['data'],
                                    'description' => $apics[$apicsId]['description'],
                                    'mime' => $apics[$apicsId][$apic_mimetype],
                                    'picturetypeid' => $apics[$apicsId][$apic_typeid],
                                ];
                            }

                            break;
                    }
                }

                unset($apics);
                $ndata = array_merge($ndata, $vainfo->prepare_metadata_for_writing(VaInfo::existingTags($data)));
                if ($fileformat === 'mp3') {
                    VaInfo::mergeId3v2Totals($ndata, VaInfo::existingTags($data), $song->track, $song->disk);
                }

                $vainfo->write_id3($ndata);
            } // foreach song
        } // write_id3

        if (AmpConfig::get('album_art_store_disk') && self::_write_to_dir($source, $sizetext, $this->object_type, $this->object_id, $this->kind, $mime)) {
            $source = null;
        }

        // Insert it!
        self::getImageRepository()->replace(
            $source,
            $width,
            $height,
            $mime,
            $sizetext,
            $this->object_type,
            $this->object_id,
            $this->kind
        );

        // clear object cache on insert
        if (parent::is_cached('art', $this->object_type . $this->object_id . 'original')) {
            parent::clear_cache();
        }

        return true;
    }

    /**
     * Stores the image found at $url, see insert() for $write_tags.
     */
    public function insert_url(string $url, bool $write_tags = true): void
    {
        debug_event(self::class, 'Insert art from url ' . $url, 4);
        $image = self::get_from_source(['url' => $url], $this->object_type);
        $parts = parse_url($url);

        parse_str($parts['query'] ?? '', $query);
        $rurl = (isset($query['name']) && is_string($query['name']))
            ? pathinfo($query['name'])
            : pathinfo($url);

        $ext  = (isset($rurl['extension']) && !str_starts_with($rurl['extension'], 'php')) ? $rurl['extension'] : 'jpeg';
        $mime = "image/" . $ext;
        $this->insert($image, $mime, $write_tags);
    }

    /**
     * reset
     * This resets the art in the database
     */
    public function reset(): void
    {
        $this->getArtCleanup()->deleteForArt($this);

        parent::clear_cache();
    }

    /**
     * save_thumb
     * This saves the thumbnail that we're passed
     * @param array{width: int, height: int} $size
     */
    public function save_thumb(string $source, string $mime, array $size): bool
    {
        $test_size = $this->_test_size($source);
        if ($test_size !== true) {
            debug_event(self::class, 'Not inserting thumbnail, failed check: ' . $test_size, 1);

            return false;
        }

        // Quick sanity check
        if (!$this->_test_image($source)) {
            debug_event(self::class, 'Not inserting thumbnail, invalid data passed', 1);

            return false;
        }

        $width    = $size['width'];
        $height   = $size['height'];
        $sizetext = $width . 'x' . $height;

        self::getImageRepository()->deleteBySize($this->object_id, $this->object_type, $sizetext, $this->kind);

        if (AmpConfig::get('album_art_store_disk') && self::_write_to_dir($source, $sizetext, $this->object_type, $this->object_id, $this->kind, $mime)) {
            $source = null;
        }

        self::getImageRepository()->replace(
            $source,
            $width,
            $height,
            $mime,
            $sizetext,
            $this->object_type,
            $this->object_id,
            $this->kind
        );

        $this->id = self::getImageRepository()->findLastInsertedId();

        return true;
    }

    /**
     * show the art file to the browser
     * return 404 on error or missing files
     */
    public function show(string $size, bool $fallback): bool
    {
        if ($this->has_db_info($size, $fallback)) {
            header('Access-Control-Allow-Origin: *');
            if (
                $size
                && preg_match('/^[0-9]+x[0-9]+$/', $size)
            ) {
                if ($this->thumb && $this->thumb_mime) {
                    // found the thumb by looking up the size
                    $this->raw_mime = $this->thumb_mime;
                    $this->raw      = $this->thumb;
                } elseif (self::_hasGD()) {
                    // resize the image if requested
                    $dimensions     = explode('x', $size);
                    $size           = [];
                    $size['width']  = (int) $dimensions[0];
                    $size['height'] = (int) $dimensions[1];
                    if ($size['width'] === 0 || $size['height'] === 0) {
                        // art not found
                        http_response_code(404);

                        return false;
                    }

                    $thumb = $this->get_thumb($size);
                    if ($thumb !== [] && isset($thumb['thumb']) && isset($thumb['thumb_mime'])) {
                        header('Content-type: ' . $thumb['thumb_mime']);
                        header('Content-Length: ' . strlen((string) $thumb['thumb']));
                        echo $thumb['thumb'];

                        return true;
                    }

                    // art not found
                    http_response_code(404);

                    return false;
                }
            }

            header('Content-type: ' . $this->raw_mime);
            header('Content-Length: ' . strlen((string) $this->raw));
            echo $this->raw;

            return true;
        }

        // art not found
        http_response_code(404);

        return false;
    }

    /**
     * store_mosaic
     * Save the fallback mosaic as the art of a list with no art row, false when nothing was saved
     */
    public function store_mosaic(): bool
    {
        if (self::getImageRepository()->getOriginalRow($this->object_type, $this->object_id, $this->kind) !== []) {
            return false;
        }

        $mosaic = $this->_get_playlist_mosaic();

        return $mosaic !== null && $this->insert($mosaic, 'image/png', false) === true;
    }

    /**
     * _check_for_duplicate
     * @param array<int, array{data: string, description: null|string, mime: null|string, picturetypeid: int}> $apics
     * @param array<string, array<int, array{data: string, description: null|string, mime: null|string, picturetypeid: int}>> $ndata
     * @param array{data: string, description: null|string, mime: null|string, picturetypeid: int} $new_pic
     */
    private function _check_for_duplicate(array $apics, array &$ndata, array $new_pic, string $apic_typeid): ?int
    {
        $idx = null;
        $cnt = count($apics);
        for ($i = 0; $i < $cnt; ++$i) {
            if ($new_pic['picturetypeid'] == $apics[$i][$apic_typeid]) {
                $ndata['attached_picture'][$i] = [
                    'data' => $new_pic['data'],
                    'description' => $new_pic['description'] ?? null,
                    'mime' => $new_pic['mime'] ?? null,
                    'picturetypeid' => $new_pic['picturetypeid'],
                ];

                $idx = $i;
                break;
            }
        }

        return $idx;
    }

    /**
     * Scales art above the max width or height down to fit, so a large cover is stored smaller instead of refused.
     */
    private function _fit_to_max(string $source): string
    {
        if (!function_exists('imagecreatefromstring')) {
            return $source;
        }

        $info = @getimagesizefromstring($source);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return $source;
        }

        $width      = $info[0];
        $height     = $info[1];
        $maxw       = self::_art_bound($this->object_type, 'max_width');
        $maxh       = self::_art_bound($this->object_type, 'max_height');
        $new_width  = $width;
        $new_height = $height;
        if ($maxw > 0 && $new_width > $maxw) {
            $new_width  = $maxw;
            $new_height = max(1, intdiv($height * $maxw, $width));
        }

        if ($maxh > 0 && $new_height > $maxh) {
            $new_height = $maxh;
            $new_width  = max(1, intdiv($width * $maxh, $height));
        }

        // a bigger image keeps the old checks, where max_upload_size refuses a heavy file before it is decoded
        if (($new_width === $width && $new_height === $height) || $width * $height > self::FIT_MAX_PIXELS) {
            return $source;
        }

        $image = imagecreatefromstring($source);
        if ($image === false) {
            return $source;
        }

        $fitted = imagecreatetruecolor($new_width, $new_height);
        // copied without blending, or transparent pixels would turn black
        imagealphablending($fitted, false);
        imagecopyresampled($fitted, $image, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
        unset($image);
        imagesavealpha($fitted, true);

        ob_start();
        if ($info['mime'] === 'image/jpeg') {
            imagejpeg($fitted, null, 90);
        } elseif ($info['mime'] === 'image/webp') {
            imagewebp($fitted, null, 90);
        } else {
            // gif, bmp and anything else become png, which keeps the transparency of a gif
            imagepng($fitted);
        }

        $data = (string) ob_get_clean();
        debug_event(self::class, 'Scaled ' . $this->object_type . ' art from ' . $width . 'x' . $height . ' to ' . $new_width . 'x' . $new_height, 4);

        return $data;
    }

    private function _get_blankalbum(?string $size = null): string
    {
        $defaultimg = self::FALLBACK_IMAGES[$this->object_type] ?? self::FALLBACK_IMAGE;
        // fallback_size() already picks the closest pre-rendered file; the switch here knew only four of them
        // no size asked for keeps the full image, as the old switch did on its default branch
        $suffix       = ($size === null || $size === '') ? '' : self::fallback_size($size);
        $path         = __DIR__ . '/../../../public/images/' . $defaultimg . $suffix . '.png';
        $this->width  = ($suffix === '') ? 1400 : (int) ltrim($suffix, '_');
        $this->height = $this->width;

        if (!Core::is_readable($path)) {
            debug_event(self::class, 'read_from_images ' . $path . ' cannot be read.', 1);

            return '';
        }

        $image = file_get_contents($path);

        return ($image === false)
            ? ''
            : $image;
    }

    /**
     * Build a mosaic of the playlist's own covers to stand in for missing art.
     *
     * The tiles are picked with a seed taken from the playlist contents, so this returns the same
     * image every time until the playlist itself changes.
     */
    private function _get_playlist_mosaic(): ?string
    {
        if (
            !in_array($this->object_type, ['playlist', 'search', 'collection'], true)
            || !make_bool(AmpConfig::get(ConfigurationKeyEnum::PLAYLIST_ART_MOSAIC_FALLBACK, false))
        ) {
            return null;
        }

        $className = ObjectTypeToClassNameMapper::map($this->object_type);
        $playlist  = new $className($this->object_id);

        return ($playlist instanceof playlist_object)
            ? $playlist->get_mosaic_art(PlaylistArtBuilderInterface::MAX_TILES)
            : null;
    }

    /**
     * _test_image
     * Runs some sanity checks on the putative image
     * @throws RuntimeException
     */
    private function _test_image(string $source): bool
    {
        // Check to make sure PHP:GD exists. Don't test things you can't change
        if (!function_exists('imagecreatefromstring')) {
            return true;
        }

        $test = false;
        if (!empty($source)) {
            $test  = true;
            $image = imagecreatefromstring($source);
            if (!$image || imagesx($image) < 5 || imagesy($image) < 5) {
                debug_event(self::class, 'Image failed PHP-GD test', 1);
                $test = false;
            }
        }

        return $test;
    }

    /**
     * _test_size
     * Runs some sanity checks on the putative image
     * @throws RuntimeException
     */
    private function _test_size(string $source): bool|string
    {
        $source_size = strlen($source);
        if ($source_size < 10) {
            debug_event(self::class, 'Invalid image passed', 1);

            return 'invalid_image';
        }

        $max_upload_size = AmpConfig::get_int('max_upload_size');

        // Check image size doesn't exceed the limit
        if ($max_upload_size > 0 && $source_size > $max_upload_size) {
            debug_event(self::class, 'Image size (' . $source_size . ') exceed the limit (' . $max_upload_size . ').', 1);

            return 'max_upload_size';
        }

        return true;
    }

    /**
     * @deprecated Inject dependency
     */
    private function getArtCleanup(): ArtCleanupInterface
    {
        global $dic;

        return $dic->get(ArtCleanupInterface::class);
    }

    /**
     * @deprecated Inject dependency
     */
    private function getSongRepository(): SongRepositoryInterface
    {
        global $dic;

        return $dic->get(SongRepositoryInterface::class);
    }
}
