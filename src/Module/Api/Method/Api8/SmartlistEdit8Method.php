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
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Database\database_object;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\SearchRepositoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Edits a smartlist's details, or replaces its rules
 *
 * Only api version 8 can edit a smartlist.
 */
final class SmartlistEdit8Method implements MethodInterface
{
    public const string ACTION = 'smartlist_edit';

    public const string REST_ACTION = 'smartlists_edit';

    public function __construct(
        private readonly ModelFactoryInterface $modelFactory,
        private readonly SearchRepositoryInterface $searchRepository,
    ) {}

    /**
     * smartlist_edit
     * MINIMUM_API_VERSION=800000
     *
     * Change a smartlist and return it. Sending any rule_N replaces every rule, so send the whole set.
     * Nothing is changed when any value is invalid.
     *
     * filter            = (string) UID of smartlist, with or without the smart_ prefix
     * name              = (string) smartlist name //optional
     * type              = (string) 'private', 'public' //optional
     * operator          = (string) 'and', 'or' //optional
     * random            = (integer) 0, 1 //optional
     * limit             = (integer) maximum number of songs, 0 for all //optional
     * rule_1            = (string) rule name, as for advanced_search //optional
     * rule_1_operator   = (integer) operator number for that rule //optional
     * rule_1_input      = (string) the value to match; a | separates alternatives //optional
     * rule_1_group      = (integer) group number for the rule //optional
     * group_1_operator  = (string) 'and', 'or' for rule group 1 //optional
     *
     * @param array{
     *     filter?: string,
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
     * @throws AccessFailedException|RequestParamMissingException|ResultEmptyException
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        if (!array_key_exists('filter', $input)) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'filter')
            );
        }

        $objectId  = (string) $input['filter'];
        $smartlist = $this->modelFactory->createSmartlist((int) str_replace('smart_', '', $objectId), $user);
        if ($smartlist->isNew()) {
            throw new ResultEmptyException($objectId);
        }

        if (!$smartlist->has_access($user)) {
            throw new AccessFailedException(
                sprintf('Require: %s', AccessLevelEnum::ADMIN->value)
            );
        }

        $name    = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $smartlist->name;
        $type    = (string) ($input['type'] ?? $smartlist->type);
        $problem = match (true) {
            $name === '' => 'name: a smartlist needs a name',
            !in_array($type, ['private', 'public'], true) => sprintf('type: must be private or public, not %s', $type),
            default => null,
        };

        $sendsRules = (bool) preg_grep('/^rule_\d+$/', array_map(strval(...), array_keys($input)));
        if ($problem === null && $sendsRules) {
            $problem = $smartlist->validateRequest($input);
        }

        if ($problem === null && ($name !== $smartlist->name || $type !== $smartlist->type) && $this->searchRepository->nameExists($name, (int) $smartlist->user, $type)) {
            $problem = sprintf('name: there is already a %s smartlist named %s', $type, $name);
        }

        if ($problem !== null) {
            $response->getBody()->write(
                $output->error($apiVersion, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: ' . $problem, self::ACTION, 'input')
            );

            return $response;
        }

        if ($sendsRules) {
            // set_rules rewrites every rule, so what was not sent has to be carried over
            $smartlist->set_rules($input + ['operator' => $smartlist->logic_operator]);
        }

        $smartlist->update([
            'name' => $name,
            'playlist_type' => $type,
            'random' => (int) ($input['random'] ?? $smartlist->random),
            'limit' => (int) ($input['limit'] ?? $smartlist->limit),
            'operator' => (string) ($input['operator'] ?? $smartlist->logic_operator),
        ]);

        // running it stores the new song count and duration, and the cache would otherwise hand back the old row
        $smartlist->get_items();
        database_object::remove_from_cache('search', $smartlist->getId());

        $response->getBody()->write(
            $output->playlists($apiVersion, ['smart_' . $smartlist->getId()], $user, $input['auth'], false, false)
        );

        return $response;
    }
}
