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
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\Exception\DatabaseException;
use Ampache\Module\Playback\Stream_Playlist;
use Ampache\Module\System\Core;
use Ampache\Module\System\Session;
use Ampache\Module\Util\Ui;
use Ampache\Repository\ShareRepositoryInterface;

class Share extends database_object
{
    /** @var list<LibraryItemEnum> */
    public const array VALID_TYPES = [
        LibraryItemEnum::ALBUM,
        LibraryItemEnum::ALBUM_DISK,
        LibraryItemEnum::ARTIST,
        LibraryItemEnum::PLAYLIST,
        LibraryItemEnum::PODCAST,
        LibraryItemEnum::PODCAST_EPISODE,
        LibraryItemEnum::SEARCH,
        LibraryItemEnum::SONG,
        LibraryItemEnum::VIDEO,
    ];
    protected const string DB_TABLENAME = 'share';

    public bool $allow_download;
    public bool $allow_stream;
    public int $counter;
    public int $creation_date;
    public ?string $description = null;
    public int $expire_days;
    public int $id = 0;
    public int $lastvisit_date;
    public int $max_counter;
    public int $object_id;
    public ?string $object_type = null;
    public ?string $public_url  = null;
    public ?string $secret      = null;
    public int $user;
    private ?library_item $object = null;

    public function __construct(?int $share_id = 0)
    {
        if (!$share_id) {
            return;
        }

        $info                 = $this->get_info($share_id, static::DB_TABLENAME);
        $this->id             = (int) ($info['id'] ?? 0);
        $this->user           = (int) ($info['user'] ?? 0);
        $this->object_id      = (int) ($info['object_id'] ?? 0);
        $this->object_type    = $info['object_type'] ?? null;
        $this->creation_date  = (int) ($info['creation_date'] ?? 0);
        $this->lastvisit_date = (int) ($info['lastvisit_date'] ?? 0);
        $this->expire_days    = (int) ($info['expire_days'] ?? 0);
        $this->counter        = (int) ($info['counter'] ?? 0);
        $this->max_counter    = (int) ($info['max_counter'] ?? 0);
        $this->allow_stream   = (bool) ($info['allow_stream'] ?? false);
        $this->allow_download = (bool) ($info['allow_download'] ?? false);
        $this->public_url     = $info['public_url'] ?? null;
        $this->secret         = $info['secret'] ?? null;
        $this->description    = $info['description'] ?? null;
    }

    /**
     * Caches a set of shares in one query rather than one per object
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

        foreach (self::getShareRepository()->getRowsByIds($ids) as $row) {
            parent::add_to_cache('share', (int) $row['id'], $row);
        }

        return true;
    }

    public static function display_ui(string $object_type, int $object_id, bool $show_text = true): string
    {
        $result = sprintf(
            '<a onclick="showShareDialog(event, \'%s\', %d);">%s',
            $object_type,
            $object_id,
            Ui::get_material_symbol('share', T_('Share'))
        );

        if ($show_text) {
            $result .= sprintf('&nbsp;%s', T_('Share'));
        }

        return $result . '</a>';
    }

    /**
     * get_expiry
     * get the expiry date in days from a time()
     */
    public static function get_expiry(?int $time = null): int
    {
        if (isset($time)) {
            // 0 is a valid expiry too
            $expire_days = ($time > 0)
                ? round(($time - time()) / 86400, 0, PHP_ROUND_HALF_EVEN)
                : 0;
        } else {
            // fall back to config defaults
            $expire_days = AmpConfig::get('share_expire', 7);
        }

        return (int) $expire_days;
    }

    /**
     * get_url
     */
    public static function get_url(int $share_id, string $secret): string
    {
        $url = AmpConfig::get_web_path('/client') . '/share.php?id=' . $share_id;
        if (!empty($secret)) {
            $url .= '&secret=' . rawurlencode($secret);
        }

        return $url;
    }

    /**
     * @deprecated Inject by constructor
     */
    private static function getShareRepository(): ShareRepositoryInterface
    {
        global $dic;

        return $dic->get(ShareRepositoryInterface::class);
    }

    public function create_fake_playlist(): Stream_Playlist
    {
        $playlist = new Stream_Playlist(-1);
        $medias   = [];

        $objectType = $this->getObjectType();

        switch ($objectType) {
            case LibraryItemEnum::ALBUM:
            case LibraryItemEnum::ALBUM_DISK:
            case LibraryItemEnum::PLAYLIST:
                /** @var Album|AlbumDisk|Playlist $object */
                $object = $this->getLibraryItemLoader()->load(
                    $objectType,
                    $this->object_id,
                    [Album::class, AlbumDisk::class, Playlist::class]
                );

                $medias = $object->get_medias('song');
                break;
            default:
                $medias[] = [
                    'object_type' => $objectType,
                    'object_id' => $this->object_id,
                ];
                break;
        }

        if (!empty($medias)) {
            // bind the session to this share, rather than leaving it anonymous, so a captured ssid can only ever replay this share
            $shareSession = Session::create([
                'type' => 'stream',
                'value' => 'share:' . $this->id,
            ]);
            $shareUser = clone(new User(User::INTERNAL_SYSTEM_USER_ID), [
                'streamtoken' => $shareSession,
            ]);

            $playlist->add(
                $medias,
                '&share_id=' . $this->id . '&share_secret=' . rawurlencode((string) $this->secret),
                $shareUser
            );
        }

        return $playlist;
    }

    public function get_user_owner(): ?int
    {
        return $this->user;
    }

    public function getCreationDateFormatted(): string
    {
        return get_datetime($this->creation_date);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getLastVisitDateFormatted(): string
    {
        return ($this->lastvisit_date > 0)
            ? get_datetime($this->lastvisit_date)
            : '';
    }

    public function getObjectName(): string
    {
        return ($this->getObject())
            ? (string) $this->getObject()->get_fullname()
            : '';
    }

    public function getObjectType(): LibraryItemEnum
    {
        return LibraryItemEnum::from((string) $this->object_type);
    }

    public function getObjectUrl(): string
    {
        return ($this->getObject() instanceof displayable_item)
            ? $this->getObject()->get_f_link()
            : '';
    }

    /**
     * The stored public url may be empty on rows created before it was recorded, or when a url shortener plugin failed.
     * Fall back to the canonical share url so the link is never blank.
     */
    public function getPublicUrl(): string
    {
        if (!empty($this->public_url)) {
            return $this->public_url;
        }

        return ($this->isNew())
            ? ''
            : self::get_url($this->id, (string) $this->secret);
    }

    public function getUserName(): string
    {
        return User::get_username($this->user);
    }

    public function hasObject(): bool
    {
        return $this->getObject() !== null;
    }

    /**
     * Has this media object come from a shared object?
     *
     * $requestedType must match what the share actually points to; an id is only unambiguous within its own type
     */
    public function is_shared_media(int $media_id, string $requestedType): bool
    {
        $objectType = $this->getObjectType();

        switch ($objectType) {
            case LibraryItemEnum::ALBUM:
            case LibraryItemEnum::ALBUM_DISK:
            case LibraryItemEnum::PLAYLIST:
                // get_songs() only ever returns song ids, whatever media types the album/playlist itself holds
                if ($requestedType !== 'song') {
                    return false;
                }

                /** @var Album|AlbumDisk|Playlist $object */
                $object = $this->getLibraryItemLoader()->load(
                    LibraryItemEnum::from((string) $this->object_type),
                    $this->object_id,
                    [Album::class, AlbumDisk::class, Playlist::class]
                );

                return in_array(
                    $media_id,
                    $object->get_songs(),
                    true
                );
            default:
                return $this->object_type === $requestedType
                    && ($this->object_type == 'song' || $this->object_type == 'video')
                    && $this->object_id === $media_id;
        }
    }

    /**
     * is_valid
     */
    public function is_valid(string $secret, string $action): bool
    {
        if ($this->isNew()) {
            debug_event(self::class, 'Access Denied: Invalid share.', 3);

            return false;
        }

        if (!AmpConfig::get('share')) {
            debug_event(self::class, 'Access Denied: share feature disabled.', 3);

            return false;
        }

        if ($this->expire_days > 0 && ($this->creation_date + ($this->expire_days * 86400)) < time()) {
            debug_event(self::class, 'Access Denied: share expired.', 3);

            return false;
        }

        if ($this->max_counter > 0 && $this->counter >= $this->max_counter) {
            debug_event(self::class, 'Access Denied: max counter reached.', 3);

            return false;
        }

        if (
            $this->secret !== null
            && $this->secret !== ''
            && $this->secret !== '0'
            && !hash_equals($this->secret, $secret)
        ) {
            debug_event(self::class, 'Access Denied: secret requires to access share ' . $this->id . '.', 3);

            return false;
        }

        if (in_array($action, ['download', 'all']) && (!AmpConfig::get('download') || !$this->allow_download)) {
            debug_event(self::class, 'Access Denied: download unauthorized.', 3);

            return false;
        }

        if (in_array($action, ['stream', 'all']) && !$this->allow_stream) {
            debug_event(self::class, 'Access Denied: stream unauthorized.', 3);

            return false;
        }

        // a link handed out before a takedown must stop working with it, and the visitor has no account to
        // hold a level, so the withdrawal is read here rather than by asking who is on the other end
        $object = $this->getLibraryItemLoader()->load($this->getObjectType(), $this->object_id);
        if ($object instanceof WithdrawableInterface && !$object->isEnabled()) {
            debug_event(self::class, 'Access Denied: shared object withdrawn ' . $this->id . '.', 3);

            return false;
        }

        return true;
    }

    /**
     * Returns `true` if the user may access the share item
     */
    public function isAccessible(User $user): bool
    {
        return $user->has_access(AccessLevelEnum::MANAGER)
            || $this->user === $user->getId();
    }

    public function isNew(): bool
    {
        return $this->id === 0;
    }

    public function show_action_buttons(): void
    {
        if (
            $this->isNew() === false
            && (
                Core::get_global('user') instanceof User
                && (
                    Core::get_global('user')->has_access(AccessLevelEnum::MANAGER)
                    || $this->user === Core::get_global('user')->id
                )
            )
        ) {
            if ($this->allow_download) {
                echo "<a class=\"nohtml\" href=\"" . scrub_out($this->getPublicUrl()) . "&amp;action=download\" rel=\"nofollow\">" . Ui::get_material_symbol('download', T_('Download')) . "</a>";
            }

            echo "<a id=\"edit_share_" . $this->id . "\" onclick=\"showEditDialog('share_row', '" . $this->id . "', 'edit_share_" . $this->id . "', '" . T_('Share Edit') . "', 'share_')\">" . Ui::get_material_symbol('edit', T_('Edit')) . "</a>";
            echo "<a href=\"" . AmpConfig::get_web_path('/client') . "/share.php?action=show_delete&id=" . $this->id . "\">" . Ui::get_material_symbol('close', T_('Delete')) . "</a>";
        }
    }

    /**
     * update
     * @param array<string, mixed> $data
     */
    public function update(array $data, User $user): bool
    {
        if (!$this->isAccessible($user)) {
            return false;
        }

        $this->max_counter    = (int) ($data['max_counter']);
        $this->expire_days    = (int) ($data['expire']);
        $this->allow_stream   = ($data['allow_stream'] == '1');
        $this->allow_download = ($data['allow_download'] == '1');
        $this->description    = $data['description'] ?? $this->description;

        try {
            self::getShareRepository()->update($this, $user);
        } catch (DatabaseException) {
            return false;
        }

        return true;
    }

    /**
     * @deprecated Inject by constructor
     */
    private function getLibraryItemLoader(): LibraryItemLoaderInterface
    {
        global $dic;

        return $dic->get(LibraryItemLoaderInterface::class);
    }

    private function getObject(): ?library_item
    {
        if ($this->object === null) {
            /** @var Song|Artist|Album|playlist_object|null $object */
            $object = $this->getLibraryItemLoader()->load(
                LibraryItemEnum::from((string) $this->object_type),
                $this->object_id,
                [Song::class, Artist::class, Album::class, playlist_object::class]
            );
            $this->object = $object;
        }

        return $this->object ?? null;
    }
}
