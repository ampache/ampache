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

namespace Ampache\Module\Authorization\Rights;

/**
 * The domains the rights matrix is split into, one tab each
 */
enum RightCategoryEnum: string
{
    case ACCOUNT    = 'account';
    case ADMIN      = 'admin';
    case BROADCAST  = 'broadcast';
    case COLLECTION = 'collection';
    case LABEL      = 'label';
    case LIBRARY    = 'library';
    case PLAYBACK   = 'playback';
    case PLAYLIST   = 'playlist';
    case PODCAST    = 'podcast';
    case SHARE      = 'share';
    case SOCIAL     = 'social';
    case UPLOAD     = 'upload';
    case VIDEO      = 'video';

    /**
     * The tab title
     */
    public function label(): string
    {
        return match ($this) {
            self::LIBRARY => T_('Library'),
            self::LABEL => T_('Labels'),
            self::UPLOAD => T_('Uploads'),
            self::PLAYBACK => T_('Playback & Download'),
            self::BROADCAST => T_('Broadcasts'),
            self::PLAYLIST => T_('Playlists'),
            self::COLLECTION => T_('Collections'),
            self::PODCAST => T_('Podcasts & Radio'),
            self::VIDEO => T_('Videos'),
            self::SHARE => T_('Shares'),
            self::SOCIAL => T_('Social'),
            self::ACCOUNT => T_('Account'),
            self::ADMIN => T_('Administration'),
        };
    }
}
