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

namespace Ampache\Module\Wanted;

use MusicBrainz\Entities\Artist;
use MusicBrainz\Exception;
use MusicBrainz\Filters\FilterInterface;
use MusicBrainz\MusicBrainz;

final readonly class MissingArtistFinder implements MissingArtistFinderInterface
{
    public function __construct(private MusicBrainz $musicBrainz) {}

    /**
     * @return list<array{mbid: string, name: string, disambiguation: string}>
     */
    public function find(string $artistName): array
    {
        try {
            $this->musicBrainz->setFilterByString(
                'artist',
                ['artist' => $artistName]
            );
            $filter = $this->musicBrainz->getFilter();
            if (!$filter instanceof FilterInterface) {
                return [];
            }

            return array_values(
                array_map(
                    static fn(Artist $result): array => [
                        'mbid' => $result->getId(),
                        'name' => $result->getName(),
                        // MusicBrainz's note, like "Swedish metal band", tells apart artists sharing a name
                        'disambiguation' => (string) ($result->getData()['disambiguation'] ?? ''),
                    ],
                    (array) $this->musicBrainz->search($filter)
                )
            );
        } catch (Exception) {
            return [];
        }
    }
}
