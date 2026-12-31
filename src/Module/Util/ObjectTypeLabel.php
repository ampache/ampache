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

namespace Ampache\Module\Util;

/**
 * Translated display names for object type strings such as `album_disk`; the raw string stays the form value.
 */
final class ObjectTypeLabel
{
    /**
     * Gettext only extracts literals, so every label is spelled out here; an unlisted type falls back to its readable raw name.
     */
    public static function get(string $objectType): string
    {
        return match ($objectType) {
            'album' => T_('Album'),
            'album_disk' => T_('Album Disk'),
            'art' => T_('Art'),
            'artist' => T_('Artist'),
            'broadcast' => T_('Broadcast'),
            'democratic' => T_('Democratic'),
            'folder' => T_('Folder'),
            'genre', 'tag' => T_('Genre'),
            'label' => T_('Label'),
            'live_stream' => T_('Radio Station'),
            'playlist' => T_('Playlist'),
            'podcast' => T_('Podcast'),
            'podcast_episode' => T_('Podcast Episode'),
            'search' => T_('Search'),
            'smartlist' => T_('Smart Playlist'),
            'song' => T_('Song'),
            'video' => T_('Video'),
            'music' => T_('Music'),
            default => ucwords(str_replace('_', ' ', $objectType)),
        };
    }
}
