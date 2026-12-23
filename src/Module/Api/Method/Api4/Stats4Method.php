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
use Ampache\Module\Database\Query\Random;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\System\Preference;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class Stats4Method implements MethodInterface
{
    public const string ACTION = 'stats';

    public function __construct(
        private AlbumRepositoryInterface $albumRepository,
        private ArtistRepositoryInterface $artistRepository,
        private StreamFactoryInterface $streamFactory,
        private StatsListBuilderInterface $statsListBuilder,
    ) {}

    /**
     * stats
     * MINIMUM_API_VERSION=380001
     * CHANGED_IN_API_VERSION=400001
     *
     * Get some items based on some simple search types and filters
     * This method has partial backwards compatibility with older api versions
     * but should be updated to follow the current input values
     *
     * type = (string)  'song'|'album'|'artist'
     * filter = (string)  'newest'|'highest'|'frequent'|'recent'|'forgotten'|'flagged'|'random'
     * user_id = (integer) //optional
     * username = (string)  //optional
     * offset = (integer) //optional
     * limit = (integer)Default: 10 (popular_threshold) //optional
     *
     * @param array{
     *     type: string,
     *     filter?: string,
     *     user_id?: int,
     *     username?: string,
     *     offset?: int,
     *     limit?: int,
     *     cond?: string,
     *     sort?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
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
        if (!Api4::check_parameter($input, ['type', 'filter'], self::ACTION)) {
            return $response;
        }

        $user_id = $user->id;
        $viewer  = $user;
        // override your user if you're looking at others
        if (array_key_exists('username', $input) && User::get_from_username($input['username'])) {
            $user    = User::get_from_username($input['username']);
            $user_id = $user->id;
        } elseif (array_key_exists('user_id', $input)) {
            $userTwo = new User($user_id);
            if (!$userTwo->isNew()) {
                $user_id = (int) $input['user_id'];
                $user    = new User($user_id);
            }
        }

        // a user who keeps their recent activity private is not exposed through someone else's request
        if (
            $user_id !== $viewer->id
            && !Preference::get_by_user($user_id, 'allow_personal_info_recent')
        ) {
            Api4::message('error', 'No Results', '404', $input['api_format']);

            return $response;
        }

        // the output below embeds $user->streamtoken in every item's play url; when browsing someone
        // else's stats that must stay the caller's own token, or the response hands back a credential
        // that streams as the browsed user
        if ($user_id !== $viewer->id) {
            $user              = clone($user, [
                "streamtoken" => $viewer->streamtoken
            ]);
        }

        $type   = $input['type'];
        $offset = (int) ($input['offset'] ?? 0);
        $limit  = (int) ($input['limit'] ?? 0);

        // the original method only searched albums and took the mode as the type
        if (in_array($type, ['newest', 'highest', 'frequent', 'recent', 'forgotten', 'flagged'])) {
            $type            = 'album';
            $input['filter'] = $type;
        }

        if ($limit < 1) {
            $limit = AmpConfig::get_int('popular_threshold', 10);
        }

        $results = [];
        switch ($input['filter'] ?? 'random') {
            case 'newest':
                $results = $this->statsListBuilder->newest($type, $limit, $offset, 0, $user);
                break;
            case 'highest':
                $results = $this->statsListBuilder->highest($type, $limit, $offset, $user_id);
                break;
            case 'frequent':
                $threshold = AmpConfig::get('stats_threshold', 7);
                $results   = $this->statsListBuilder->top($type, $limit, $threshold, $offset, $user);
                break;
            case 'recent':
            case 'forgotten':
                $newest  = $input['filter'] == 'recent';
                $results = ($user->isNew())
                    ? $this->statsListBuilder->recent($type, $limit, $offset, null, $newest)
                    : $user->get_recently_played($type, $limit, $offset, $newest);
                break;
            case 'flagged':
                $results = $this->statsListBuilder->flagged($type, $user, $limit, $offset, 0, 0, true);
                break;
            case 'random':
            default:
                $results = match ($type) {
                    'song' => Random::get_default($limit, $user),
                    'artist' => $this->artistRepository->getRandom($user_id, $limit),
                    'album' => $this->albumRepository->getRandom($user_id, $limit),
                    default => [],
                };
        }

        // built for someone else or for no one, these lists would name what the caller's catalogs refuse
        $results = $this->statsListBuilder->shownTo($type, $results, $viewer);

        if ($results === []) {
            Api4::message('error', 'No Results', '404', $input['api_format']);

            return $response;
        }

        // any other type prints nothing at all
        $body = match ($type) {
            'song' => $output->songs($apiVersion, $results, $user, $input['auth']),
            'artist' => $output->artists($apiVersion, $results, [], $user, $input['auth']),
            'album' => $output->albums($apiVersion, $results, [], $user, $input['auth']),
            default => null,
        };

        if ($body === null) {
            return $response;
        }

        return $response->withBody(
            $this->streamFactory->createStream($body)
        );
    }
}
