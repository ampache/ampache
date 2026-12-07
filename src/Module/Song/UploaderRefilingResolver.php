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

namespace Ampache\Module\Song;

use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Song;
use Psr\Log\LoggerInterface;

final readonly class UploaderRefilingResolver implements UploaderRefilingResolverInterface
{
    public function __construct(private LoggerInterface $logger) {}

    public function resolve(Song $song, int $userId, array $requested): array
    {
        $result   = [];
        $artistId = $this->resolveArtist($userId, $requested);
        if ($artistId !== null) {
            $result['artist'] = $artistId;
        }

        // a new album is filed under the artist the song will end up with, which has to be one the uploader owns
        $albumArtist = $artistId ?? $this->ownedArtistId($userId, (int) $song->artist);
        $albumId     = $this->resolveAlbum($song, $userId, $albumArtist, $requested);
        if ($albumId !== null) {
            $result['album'] = $albumId;
        }

        return $result;
    }

    private function ownedAlbumId(int $userId, int $albumId): ?int
    {
        if ($albumId <= 0) {
            return null;
        }

        if ((new Album($albumId))->get_user_owner() === $userId) {
            return $albumId;
        }

        $this->logger->warning('uploader album refused: {' . $albumId . '} is not owned by {' . $userId . '}');

        return null;
    }

    private function ownedArtistId(int $userId, int $artistId): ?int
    {
        if ($artistId <= 0) {
            return null;
        }

        if ((new Artist($artistId))->get_user_owner() === $userId) {
            return $artistId;
        }

        $this->logger->warning('uploader artist refused: {' . $artistId . '} is not owned by {' . $userId . '}');

        return null;
    }

    /**
     * @param array<array-key, mixed> $source
     */
    private function readString(array $source, string $key): string
    {
        $value = $source[$key] ?? '';

        return (is_string($value)) ? $value : '';
    }

    /**
     * @param array<array-key, mixed> $requested
     */
    private function resolveAlbum(Song $song, int $userId, ?int $albumArtist, array $requested): ?int
    {
        $name = trim($this->readString($requested, 'album_name'));
        if ($name !== '') {
            if ($albumArtist === null) {
                $this->logger->warning('uploader album refused: no owned artist to file {' . $name . '} under');

                return null;
            }

            $albumId = Album::check($song->catalog, $name, 0, null, null, $albumArtist);

            return $this->ownedAlbumId($userId, $albumId);
        }

        return $this->ownedAlbumId($userId, (int) ($requested['album'] ?? 0));
    }

    /**
     * @param array<array-key, mixed> $requested
     */
    private function resolveArtist(int $userId, array $requested): ?int
    {
        $name = trim($this->readString($requested, 'artist_name'));
        if ($name !== '') {
            $existing = (int) Artist::check($name, '', null, true);
            if ($existing === 0) {
                $created = (int) Artist::check($name, '', $userId);

                return ($created > 0) ? $created : null;
            }

            return $this->ownedArtistId($userId, $existing);
        }

        return $this->ownedArtistId($userId, (int) ($requested['artist'] ?? 0));
    }
}
