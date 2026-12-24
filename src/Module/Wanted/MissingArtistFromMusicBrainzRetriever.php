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

namespace Ampache\Module\Wanted;

use Ampache\Config\AmpConfig;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Exception;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Uses MusicBrainz to retrieve missing artist data
 *
 * @phpstan-type MissingArtistResult array{
 *  mbid: string,
 *  name: string,
 *  link: string
 * }
 */
final readonly class MissingArtistFromMusicBrainzRetriever implements MissingArtistRetrieverInterface
{
    public function __construct(
        private MusicBrainzLookupInterface $musicBrainz,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private WantedDownloadRepositoryInterface $downloads,
        private WantedRepositoryInterface $wanted,
    ) {}

    /**
     * Get missing artist data.
     *
     * @param string $musicBrainzId mbid of the artist
     * @return null|MissingArtistResult
     */
    public function retrieve(string $musicBrainzId): ?array
    {
        // prevent too early timeouts due to lagging external service
        set_time_limit(600);

        if (trim($musicBrainzId) === '') {
            return null;
        }

        $cacheKey = sprintf('wanted:artist:%s', $musicBrainzId);

        /** @var null|MissingArtistResult $item */
        $item = $this->cache->get($cacheKey);

        if ($item !== null) {
            return $item;
        }

        $artist = [
            'mbid' => $musicBrainzId,
            'name' => T_('Unknown Artist'),
            'link' => '',
        ];

        // a name stored on the wanted list never needs a lookup
        $known = $this->wanted->findArtistName($musicBrainzId);
        if ($known !== null) {
            return $this->named($artist, $known);
        }

        try {
            /** @var object{name: string, error?: string} $result */
            $result = $this->musicBrainz->lookup('artist', $musicBrainzId);
        } catch (Exception $exception) {
            $this->logger->error(
                sprintf(
                    'Error retrieving MusicBrainz info for artist `%s`: %s',
                    $musicBrainzId,
                    $exception->getMessage()
                ),
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return $this->stored($artist);
        }

        // a failed request is not cached, as a busy service answers with an error that a later request will not
        if (property_exists($result, 'error')) {
            return $this->stored($artist);
        }

        // prepare the result
        $artist = $this->named($artist, (string) $result->name);
        $this->wanted->setArtistName($musicBrainzId, $artist['name']);

        $this->cache->set($cacheKey, $artist);

        return $artist;
    }

    /**
     * @param MissingArtistResult $artist
     * @return MissingArtistResult
     */
    private function named(array $artist, string $name): array
    {
        $artist['name'] = $name;
        $artist['link'] = sprintf(
            '<a href="%s/artists.php?action=show_missing&mbid=%s" title="%s">%s</a>',
            AmpConfig::get_web_path('/client'),
            rawurlencode((string) $artist['mbid']),
            scrub_out($name),
            scrub_out($name)
        );

        return $artist;
    }

    /**
     * @param MissingArtistResult $artist
     * @return MissingArtistResult
     */
    private function stored(array $artist): array
    {
        $name = $this->downloads->findArtistName($artist['mbid']);

        return ($name !== null) ? $this->named($artist, $name) : $artist;
    }
}
