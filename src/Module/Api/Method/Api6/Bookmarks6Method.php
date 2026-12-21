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

namespace Ampache\Module\Api\Method\Api6;

use Ampache\Module\Api\Api6;
use Ampache\Module\Api\Json6_Data;
use Ampache\Module\Api\Xml6_Data;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\Model\User;

/**
 * Class Bookmarks6Method
 * @package Lib\Api6Methods
 */
final class Bookmarks6Method
{
    public const ACTION = 'bookmarks';

    /**
     * bookmarks
     * MINIMUM_API_VERSION=5.0.0
     *
     * Get information about bookmarked media this user is allowed to manage.
     *
     * client = (string) Filter results to a specific comment/client name //optional
     * include = (integer) 0,1, if true include the object in the bookmark //optional
     * offset = (integer) //optional
     * limit = (integer) //optional
     *
     * @param array{
     *     client?: string,
     *     include?: int,
     *     offset?: int,
     *     limit?: int,
     *     api_format: string,
     *     auth: string,
     * } $input
     */
    public static function bookmarks(array $input, User $user): bool
    {
        $include = make_bool($input['include'] ?? false);
        // don't treat a falsy but valid client name (e.g. '0') as "no filter"
        $client  = (isset($input['client']) && (string) $input['client'] !== '')
            ? scrub_in((string) $input['client'])
            : null;
        $results = ($client !== null)
            ? self::getBookmarkRepository()->getByUserAndComment($user, $client)
            : self::getBookmarkRepository()->getByUser($user);
        if (empty($results)) {
            Api6::empty('bookmark', $input['api_format']);

            return false;
        }

        ob_end_clean();
        switch ($input['api_format']) {
            case 'json':
                Json6_Data::set_offset((int) ($input['offset'] ?? 0));
                Json6_Data::set_limit($input['limit'] ?? 0);
                echo Json6_Data::bookmarks($results, $input['auth'], $include);
                break;
            default:
                Xml6_Data::set_offset((int) ($input['offset'] ?? 0));
                Xml6_Data::set_limit($input['limit'] ?? 0);
                echo Xml6_Data::bookmarks($results, $input['auth'], $include);
        }

        return true;
    }

    private static function getBookmarkRepository(): BookmarkRepositoryInterface
    {
        global $dic;

        return $dic->get(BookmarkRepositoryInterface::class);
    }
}
