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

namespace Ampache\Module\Api\Method\Api8;

use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Database\database_object;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\SearchRepositoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Saves a set of song search rules as a smartlist
 *
 * Only api version 8 can save a smartlist. A smartlist is always a song search.
 */
final class SmartlistCreate8Method implements MethodInterface
{
    public const string ACTION = 'smartlist_create';

    public const string REST_ACTION = 'smartlists_create';

    public function __construct(
        private readonly ModelFactoryInterface $modelFactory,
        private readonly SearchRepositoryInterface $searchRepository,
    ) {}

    /**
     * smartlist_create
     * MINIMUM_API_VERSION=800000
     *
     * Save song search rules as a smartlist and return it. Nothing is saved when any rule is invalid.
     *
     * name              = (string) smartlist name, unique among your smartlists of the same type
     * type              = (string) 'private', 'public' (default: private) //optional, this is the visibility and not the object type
     * operator          = (string) 'and', 'or' (default: and) //optional
     * random            = (integer) 0, 1 (default: 0) //optional, pick the songs at random
     * limit             = (integer) maximum number of songs (default: 0, all) //optional
     * rule_1            = (string) rule name, as for advanced_search
     * rule_1_operator   = (integer) operator number for that rule, as for advanced_search
     * rule_1_input      = (string) the value to match; a | separates alternatives
     * rule_1_group      = (integer) group number for the rule //optional
     * group_1_operator  = (string) 'and', 'or' for rule group 1 //optional
     *
     * @param array{
     *     name?: string,
     *     type?: string,
     *     operator?: string,
     *     random?: int,
     *     limit?: int,
     *     rule_1?: string,
     *     rule_1_operator?: int,
     *     rule_1_input?: string,
     *     rule_1_group?: int,
     *     group_1_operator?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     *
     * @throws AccessFailedException|RequestParamMissingException
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        // a guest cannot create a list, as in the web interface
        if ($user->access < AccessLevelEnum::USER->value) {
            throw new AccessFailedException(sprintf('Require: %s', AccessLevelEnum::USER->value));
        }

        if (!array_key_exists('name', $input)) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'name')
            );
        }

        $name = trim((string) $input['name']);
        $type = (string) ($input['type'] ?? 'private');
        if ($name === '' || !in_array($type, ['private', 'public'], true)) {
            return $this->badRequest(
                $response,
                $output,
                $apiVersion,
                ($name === '') ? 'name' : 'type',
                ($name === '') ? 'Bad Request: name' : sprintf('Bad Request: type must be private or public, not %s', $type)
            );
        }

        $search  = $this->modelFactory->createSearch(0, 'song', $user);
        $problem = $search->validateRequest($input);
        if ($problem !== null) {
            return $this->badRequest($response, $output, $apiVersion, 'rule', 'Bad Request: ' . $problem);
        }

        if ($this->searchRepository->nameExists($name, $user->getId(), $type)) {
            return $this->badRequest($response, $output, $apiVersion, 'name', sprintf('Bad Request: you already have a %s smartlist named %s', $type, $name));
        }

        $search->set_rules($input);
        $search->name = $name;
        $search->type = $type;

        $smartlistId = $this->searchRepository->insert($search, $user, time());
        if ($smartlistId === null) {
            return $this->badRequest($response, $output, $apiVersion, 'input', 'Bad Request');
        }

        // running it once stores the song count and duration the output reports
        $this->modelFactory->createSmartlist($smartlistId, $user)->get_items();
        database_object::remove_from_cache('search', $smartlistId);

        $response->getBody()->write(
            $output->playlists($apiVersion, ['smart_' . $smartlistId], $user, $input['auth'], false, false)
        );

        return $response;
    }

    private function badRequest(ResponseInterface $response, ApiOutputInterface $output, int $apiVersion, string $field, string $message): ResponseInterface
    {
        $response->getBody()->write(
            $output->error($apiVersion, ErrorCodeEnum::BAD_REQUEST, $message, self::ACTION, $field)
        );

        return $response;
    }
}
