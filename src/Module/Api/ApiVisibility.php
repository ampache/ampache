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

namespace Ampache\Module\Api;

use Ampache\Config\AmpConfig;
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\System\Dba;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Catalog;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Search;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;

/**
 * Whether an api caller may be told about an object; a missing one passes so each method answers as it always has
 */
final class ApiVisibility
{
    /** @var array<string, bool> */
    private static array $catalogAccess = [];

    /**
     * A disabled song is only visible to a manager
     */
    public static function isSongVisible(Song $song, User $user): bool
    {
        if ($song->isNew()) {
            return true;
        }

        if (!$song->enabled && !Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER, $user->getId())) {
            return false;
        }

        return self::hasCatalogAccess($song->getCatalogId(), $user);
    }

    public static function isMediaVisible(Song|Podcast_Episode|Album|Video $media, User $user): bool
    {
        if ($media instanceof Song) {
            return self::isSongVisible($media, $user);
        }

        return $media->isNew() || self::hasCatalogAccess($media->getCatalogId(), $user);
    }

    /**
     * An artist has no catalog of its own, so it is visible through any catalog it is mapped to
     */
    public static function isArtistVisible(int $artistId, User $user): bool
    {
        if (!AmpConfig::get('catalog_filter')) {
            return true;
        }

        $catalogs  = implode(',', array_map('intval', Catalog::get_catalogs('', $user->getId())));
        $dbResults = Dba::read(
            "SELECT 1 FROM `catalog_map` WHERE `object_type` = 'artist' AND `object_id` = ? AND `catalog_id` IN (" . ($catalogs ?: '-1') . ") LIMIT 1;",
            [$artistId]
        );

        return (bool) Dba::num_rows($dbResults);
    }

    public static function isArtVisible(string $type, int $objectId, User $user): bool
    {
        switch (strtolower($type)) {
            case 'song':
                return self::isSongVisible(new Song($objectId), $user);
            case 'album':
                return self::isMediaVisible(new Album($objectId), $user);
            case 'video':
                return self::isMediaVisible(new Video($objectId), $user);
            case 'playlist':
                $list = new Playlist($objectId);
                break;
            case 'search':
            case 'smartlist':
                $list = new Search($objectId, 'song', $user);
                break;
            default:
                return true;
        }

        return $list->isNew() || $list->type === 'public' || $list->has_collaborate($user);
    }

    private static function hasCatalogAccess(int $catalogId, User $user): bool
    {
        if (!AmpConfig::get('catalog_filter')) {
            return true;
        }

        return self::$catalogAccess[$user->getId() . ':' . $catalogId] ??= Catalog::has_access($catalogId, $user->getId());
    }
}
