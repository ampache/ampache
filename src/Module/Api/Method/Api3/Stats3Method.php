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

namespace Ampache\Module\Api\Method\Api3;

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\System\Preference;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class Stats3Method implements MethodInterface
{
    public const string ACTION = 'stats';

    public function __construct(
        private AlbumRepositoryInterface $albumRepository,
        private StreamFactoryInterface $streamFactory,
        private StatsListBuilderInterface $statsListBuilder,
    ) {}

    /**
     * This get library stats.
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
     * @param 3 $apiVersion
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        $type     = $input['type'];
        $offset   = (int) ($input['offset'] ?? 0);
        $limit    = (int) ($input['limit'] ?? 0);
        $username = $input['username'] ?? '';
        $viewer   = $user;
        // override your user if you're looking at others
        if (array_key_exists('username', $input) && User::get_from_username($input['username'])) {
            $user = User::get_from_username($input['username']);
        }

        // a user who keeps their recent activity private is not exposed through someone else's request
        if (
            $user->getId() !== $viewer->getId()
            && !Preference::get_by_user($user->getId(), 'allow_personal_info_recent')
        ) {
            return $response;
        }

        // the output below embeds $user->streamtoken in every item's play url; when browsing someone
        // else's stats that must stay the caller's own token, or the response hands back a credential
        // that streams as the browsed user
        if ($user->getId() !== $viewer->getId()) {
            $user              = clone($user, [
                "streamtoken" => $viewer->streamtoken
            ]);
        }

        $results = [];
        if ($type == "newest") {
            $results = $this->statsListBuilder->newest("album", $limit, $offset, 0, $user);
        } elseif ($type == "highest") {
            $results = $this->statsListBuilder->highest("album", $limit, $offset, $user->getId());
        } elseif ($type == "frequent") {
            $results = $this->statsListBuilder->top("album", $limit, 0, $offset, $user);
        } elseif ($type == "recent") {
            if (!empty($username)) {
                if ($user->isNew()) {
                    debug_event(self::class, 'User `' . $username . '` cannot be found.', 1);
                } else {
                    $results = $user->get_recently_played('album', $limit);
                }
            } else {
                $results = $this->statsListBuilder->recent('album', $limit, $offset);
            }
        } elseif ($type == "flagged") {
            $results = $this->statsListBuilder->flagged('album');
        } else {
            if (!$limit) {
                $limit = AmpConfig::get_int('popular_threshold', 10);
            }
            $results = $this->albumRepository->getRandom($user->id, $limit);
        }

        // built for someone else or for no one, these lists would name what the caller's catalogs refuse
        $results = $this->statsListBuilder->shownTo('album', $results, $viewer);

        if (!empty($results)) {
            ob_end_clean();

            return $response->withBody(
                $this->streamFactory->createStream(
                    $output->albums($apiVersion, $results, [], $user, $input['auth'])
                )
            );
        }

        return $response;
    }
}
