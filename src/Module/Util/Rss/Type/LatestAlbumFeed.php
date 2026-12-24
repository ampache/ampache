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

use Ampache\Config\AmpConfig;
use Ampache\Module\Art\Art;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\Util\Rss\PodcastGuid;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\User;
use Generator;
use Override;
use Psr\Http\Message\ServerRequestInterface;

final readonly class LatestAlbumFeed extends AbstractGenericRssFeed
{
    public function __construct(
        private ?User $user,
        private ServerRequestInterface $request,
        private StatsListBuilderInterface $statsListBuilder,
    ) {}

    /**
     * The objects that can hold an album's art, most specific first
     *
     * has_db() answers for the album itself; an album with no cover of its own borrows the album
     * artist's, the way the album page does, instead of serving the placeholder.
     *
     * @return list<array{string, int}>
     */
    public static function artSources(Album $album): array
    {
        $sources = [['album', $album->id], ['artist', (int) $album->album_artist]];

        return array_values(array_filter($sources, static fn(array $source): bool => $source[1] > 0));
    }

    protected function getItems(): Generator
    {
        $queryParams = $this->request->getQueryParams();
        $count       = (int) ($queryParams['count'] ?? 10);
        $offset      = (int) ($queryParams['offset'] ?? 0);
        $ids         = $this->statsListBuilder->newest('album', $count, $offset, 0, $this->user);

        foreach ($ids as $albumid) {
            $album = new Album($albumid);

            yield [
                'title' => $album->get_fullname(),
                'link' => $album->get_link(),
                'description' => scrub_out($album->get_parent_fullname() . ' - ' . $album->get_fullname(true)),
                'comments' => '',
                'pubDate' => date(DATE_RFC2822, $album->addition_time),
                'guid' => ($album->mbid !== null) ? 'https://musicbrainz.org/release/' . $album->mbid : ($album->mbid_group !== null ? 'https://musicbrainz.org/release-group/' . $album->mbid_group : 'album-' . $album->id),
                'isPermaLink' => ($album->mbid !== null || $album->mbid_group !== null)
                    ? 'true'
                    : 'false',
                'image' => $this->getAlbumImageUrl($album),
            ];
        }
    }

    #[Override]
    protected function getMedium(): string
    {
        return 'playlist';
    }

    /**
     * Point Podcasting 2.0 apps at each album's own library_item feed
     *
     * @return list<array{feedUrl: string, feedGuid: string}>
     */
    #[Override]
    protected function getRemoteItems(): array
    {
        $queryParams = $this->request->getQueryParams();
        $count       = (int) ($queryParams['count'] ?? 10);
        $offset      = (int) ($queryParams['offset'] ?? 0);
        $ids         = $this->statsListBuilder->newest('album', $count, $offset, 0, $this->user);

        $items = [];
        foreach ($ids as $albumid) {
            $canonical = AmpConfig::get_web_path('/client') . '/rss.php?type=library_item&object_type=album&object_id=' . $albumid;
            $items[]   = [
                'feedUrl' => ($this->user instanceof User && AmpConfig::get('use_auth'))
                    ? $canonical . '&rsstoken=' . $this->user->getRssToken()
                    : $canonical,
                'feedGuid' => PodcastGuid::fromFeedUrl($canonical),
            ];
        }

        return $items;
    }

    protected function getTitle(): string
    {
        return T_('Newest Albums');
    }

    /**
     * Art of the album, its own if it has any, the album artist's next, the placeholder otherwise
     */
    private function getAlbumImageUrl(Album $album): string
    {
        foreach (self::artSources($album) as [$type, $id]) {
            if (Art::has_db($id, $type)) {
                return (string) Art::url($id, $type, null, 2);
            }
        }

        return (string) Art::url($album->id, 'album', null, 2);
    }
}
