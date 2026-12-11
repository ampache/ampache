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
 * The search texts tried for an album, from the exact title to the plainest spelling of it
 *
 * @phpstan-type Variant array{text: string, album: string}
 */
final class SearchTerms
{
    private const int MAXIMUM = 4;

    /**
     * Lower case with every run of punctuation and spaces folded to a single space
     */
    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }

    /**
     * @return list<Variant>
     */
    public static function variants(string $artist, string $album): array
    {
        $plainArtist = self::normalize($artist);
        $plainAlbum  = self::normalize($album);
        $bare        = trim((string) preg_replace('/\s*[(\[][^)\]]*[)\]]/u', '', $album));
        $bareAlbum   = ($bare !== '') ? $bare : $album;
        $noArticle   = trim((string) preg_replace('/^the\s+/', '', $plainArtist));

        $candidates = [
            ['text' => trim($artist . ' ' . $album), 'album' => $album],
            ['text' => trim($plainArtist . ' ' . $plainAlbum), 'album' => $album],
            ['text' => trim($plainArtist . ' ' . self::normalize($bareAlbum)), 'album' => $bareAlbum],
            ['text' => trim($noArticle . ' ' . self::normalize($bareAlbum)), 'album' => $bareAlbum],
        ];

        $variants = [];
        $seen     = [];
        foreach ($candidates as $candidate) {
            $key = mb_strtolower($candidate['text']);
            if ($candidate['text'] === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $variants[] = $candidate;
        }

        return array_slice($variants, 0, self::MAXIMUM);
    }
}
