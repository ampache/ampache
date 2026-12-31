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
 */

namespace Ampache\Module\Share;

use Ampache\Module\Catalog\Catalog;
use Ampache\Module\System\Dba;
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\System\Plugin\PluginRetrieverInterface;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Plugin\PluginShortenerInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Exception;
use Psr\Log\LoggerInterface;

/**
 * Creates new sharing items
 */
final readonly class ShareCreator implements ShareCreatorInterface
{
    public function __construct(
        private PluginRetrieverInterface $pluginRetriever,
        private LoggerInterface $logger,
        private ModelFactoryInterface $modelFactory,
    ) {}

    public function create(
        User $user,
        LibraryItemEnum $object_type,
        int $object_id,
        bool $allow_stream = true,
        bool $allow_download = true,
        int $expire_days = 0,
        string $secret = '',
        int $max_counter = 0,
        ?string $description = '',
    ): ?int {
        if (!in_array($object_type, Share::VALID_TYPES, true)) {
            $this->logger->error(
                'create_share: Bad object_type ' . $object_type->value,
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return null;
        }

        if (
            !$allow_stream
            && !$allow_download
        ) {
            $this->logger->error(
                'create_share: must allow stream OR allow download',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return null;
        }

        if ($secret !== '' && !ctype_alnum($secret)) {
            $this->logger->error(
                'create_share: the secret must be letters and numbers',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return null;
        }

        // a private list the sharer neither owns nor collaborates on is not theirs to publish via a share
        if ($object_type === LibraryItemEnum::PLAYLIST || $object_type === LibraryItemEnum::SEARCH) {
            $list = ($object_type === LibraryItemEnum::SEARCH)
                ? $this->modelFactory->createSmartlist($object_id)
                : $this->modelFactory->createPlaylist($object_id);
            if (!$list->isVisible($user)) {
                $this->logger->error(
                    'create_share: not allowed to share a private list you do not own',
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );

                return null;
            }
        }

        // a catalog-filtered object is not the sharer's to publish, whether or not they can already see its metadata
        $catalogAccess = match ($object_type) {
            LibraryItemEnum::ALBUM => Catalog::has_access($this->modelFactory->createAlbum($object_id)->getCatalogId(), $user->getId()),
            LibraryItemEnum::ALBUM_DISK => Catalog::has_access($this->modelFactory->createAlbumDisk($object_id)->getCatalogId(), $user->getId()),
            LibraryItemEnum::ARTIST => Catalog::has_access_to_artist($object_id, $user->getId()),
            LibraryItemEnum::PODCAST => Catalog::has_access($this->modelFactory->createPodcast($object_id)->getCatalogId(), $user->getId()),
            LibraryItemEnum::PODCAST_EPISODE => Catalog::has_access($this->modelFactory->createPodcastEpisode($object_id)->getCatalogId(), $user->getId()),
            LibraryItemEnum::SONG => Catalog::has_access($this->modelFactory->createSong($object_id)->getCatalogId(), $user->getId()),
            LibraryItemEnum::VIDEO => Catalog::has_access($this->modelFactory->createVideo($object_id)->getCatalogId(), $user->getId()),
            default => true,
        };
        $media = match ($object_type) {
            LibraryItemEnum::SONG => $this->modelFactory->createSong($object_id),
            LibraryItemEnum::VIDEO => $this->modelFactory->createVideo($object_id),
            LibraryItemEnum::PODCAST_EPISODE => $this->modelFactory->createPodcastEpisode($object_id),
            default => null,
        };
        if (!$catalogAccess || ($media !== null && !$media->isShownTo($user))) {
            $this->logger->error(
                'create_share: not allowed to share a hidden object or one outside your catalog filter',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return null;
        }

        if ($description === '') {
            if ($object_type === LibraryItemEnum::SONG) {
                $song        = new Song($object_id);
                $description = $song->title;
            } elseif ($object_type === LibraryItemEnum::PLAYLIST) {
                $playlist    = new Playlist($object_id);
                $description = 'Playlist - ' . $playlist->name;
            } elseif ($object_type === LibraryItemEnum::ALBUM) {
                $album       = new Album($object_id);
                $description = $album->get_fullname() . ' (' . $album->get_parent_fullname() . ')';
            } elseif ($object_type === LibraryItemEnum::ALBUM_DISK) {
                $albumdisk   = new AlbumDisk($object_id);
                $description = $albumdisk->get_fullname() . ' (' . $albumdisk->get_parent_fullname() . ')';
            }
        }

        $sql    = "INSERT INTO `share` (`user`, `object_type`, `object_id`, `creation_date`, `allow_stream`, `allow_download`, `expire_days`, `secret`, `counter`, `max_counter`, `description`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $params = [
            $user->getId(),
            $object_type->value,
            $object_id,
            time(),
            (int) $allow_stream,
            (int) $allow_download,
            $expire_days,
            $secret,
            0,
            $max_counter,
            $description,
        ];
        Dba::write($sql, $params);

        $share_id = (int) Dba::insert_id();

        $url = Share::get_url($share_id, $secret);
        // Get a shortener url if any available
        foreach ($this->pluginRetriever->retrieveByType(PluginTypeEnum::URL_SHORTENER, $user) as $plugin) {
            try {
                $short_url = ($plugin->_plugin instanceof PluginShortenerInterface)
                    ? $plugin->_plugin->shortener($url)
                    : null;
                if (!in_array($short_url, [null, '', '0'], true)) {
                    $url = $short_url;
                    break;
                }
            } catch (Exception $error) {
                $this->logger->critical(
                    'Share plugin error: ' . $error->getMessage(),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
            }
        }

        $sql = "UPDATE `share` SET `public_url` = ? WHERE `id` = ?";
        Dba::write($sql, [$url, $share_id]);

        return $share_id;
    }
}
