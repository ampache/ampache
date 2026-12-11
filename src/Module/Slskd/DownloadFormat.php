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

namespace Ampache\Module\Slskd;

/**
 * Reads the audio formats out of a list of remote file names; only a folder of all flac or all mp3 is clean
 */
final class DownloadFormat
{
    public const string MIXED = 'mixed';

    private const array AUDIO = ['flac', 'mp3', 'm4a', 'aac', 'ogg', 'opus', 'wma', 'wav', 'ape', 'wv', 'aiff', 'alac'];

    private const array CLEAN = ['flac', 'mp3'];

    /**
     * The audio extensions found, lowercased and sorted; other files such as covers and logs are not counted
     *
     * @param list<string> $filenames
     * @return list<string>
     */
    public static function extensions(array $filenames): array
    {
        $found = [];
        foreach ($filenames as $filename) {
            $extension = strtolower(pathinfo(str_replace('\\', '/', $filename), PATHINFO_EXTENSION));
            if (in_array($extension, self::AUDIO, true)) {
                $found[$extension] = $extension;
            }
        }

        $found = array_values($found);
        sort($found);

        return $found;
    }

    /**
     * The single format of the folder, or `mixed` when there is more than one; empty when it has no audio
     *
     * @param list<string> $filenames
     */
    public static function format(array $filenames): string
    {
        $extensions = self::extensions($filenames);

        return match (count($extensions)) {
            0 => '',
            1 => $extensions[0],
            default => self::MIXED,
        };
    }

    /**
     * A folder is clean when every audio file is flac or every audio file is mp3
     *
     * @param list<string> $filenames
     */
    public static function isClean(array $filenames): bool
    {
        return in_array(self::format($filenames), self::CLEAN, true);
    }
}
