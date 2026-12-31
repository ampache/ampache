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

namespace Ampache\Module\Api\Method\Api4;

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Api4;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Playback\Stream_Url;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Returns the song a play url points at.
 */
final class UrlToSong4Method implements MethodInterface
{
    public const string ACTION = 'url_to_song';

    public function __construct(
        private StreamFactoryInterface $streamFactory,
        private ModelFactoryInterface $modelFactory,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @param 4 $apiVersion
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        if (!Api4::check_parameter($input, ['url'], self::ACTION)) {
            return $response;
        }

        $song_url = html_entity_decode(
            (string) ($input['url'] ?? ''),
            ENT_QUOTES,
            AmpConfig::get('site_charset', 'UTF-8')
        );
        $url_data = Stream_Url::parse($song_url);
        $results  = $this->visibleIds($url_data, $user);

        return $response->withBody(
            $this->streamFactory->createStream(
                $output->songs($apiVersion, $results, $user, $input['auth'])
            )
        );
    }

    /**
     * A disabled or catalog-filtered song is left out, so nothing says it exists.
     *
     * @param array<string, mixed> $urlData
     * @return list<int>
     */
    private function visibleIds(array $urlData, User $user): array
    {
        $songId = (int) ($urlData['id'] ?? 0);
        $song   = $this->modelFactory->createSong($songId);

        return ($songId > 0 && !$song->isNew() && $song->isVisible($user) && Catalog::has_access($song->getCatalogId(), $user->getId()))
            ? [$songId]
            : [];
    }
}
