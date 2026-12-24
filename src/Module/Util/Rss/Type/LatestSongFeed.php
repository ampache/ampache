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

namespace Ampache\Module\Util\Rss\Type;

use Ampache\Module\Art\Art;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\Util\Rss\EnclosureResolver;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Generator;
use Psr\Http\Message\ServerRequestInterface;

final readonly class LatestSongFeed extends AbstractGenericRssFeed
{
    public function __construct(
        private ?User $user,
        private ServerRequestInterface $request,
        private StatsListBuilderInterface $statsListBuilder,
    ) {}

    protected function getItems(): Generator
    {
        $queryParams = $this->request->getQueryParams();
        $count       = (int) ($queryParams['count'] ?? 10);
        $offset      = (int) ($queryParams['offset'] ?? 0);
        $ids         = $this->statsListBuilder->newest('song', $count, $offset, 0, $this->user);

        foreach ($ids as $songid) {
            $song = new Song($songid);

            $url  = null;
            $mime = null;
            $size = null;
            if ($song->mime) {
                [$stream_params, $mime, $size] = EnclosureResolver::target($song);
                $url                           = EnclosureResolver::url($song, $this->user, $stream_params);
            }

            yield [
                'title' => (string) $song->get_fullname(),
                'link' => $song->get_link(),
                'description' => scrub_out($song->get_fullname() . ' - ' . $song->get_album_fullname($song->album, true) . ' - ' . $song->get_parent_fullname()),
                'comments' => '',
                'pubDate' => ($song->addition_time > 0) ? date('r', $song->addition_time) : '',
                'guid' => ($song->mbid !== null)
                    ? 'https://musicbrainz.org/recording/' . $song->mbid
                    : 'song-' . $song->id,
                'isPermaLink' => ($song->mbid !== null)
                    ? 'true'
                    : 'false',
                'image' => (string) Art::url($song->id, 'song', null, 2),
                'duration' => $song->get_f_time(),
                'season' => ($song->album > 0) ? (string) $song->album : null,
                'season_name' => ($song->album > 0) ? $song->get_album_fullname() : null,
                'episode' => (($song->track ?? 0) > 0) ? (string) $song->track : null,
                'type' => $mime,
                'size' => $size,
                'url' => $url,
            ];
        }
    }

    protected function getTitle(): string
    {
        return T_('Newest Songs');
    }
}
