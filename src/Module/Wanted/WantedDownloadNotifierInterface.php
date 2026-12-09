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

use Ampache\Repository\Model\User;
use Ampache\Repository\WantedDownloadRepositoryInterface;

/**
 * Tells the user who wanted a release how its download ended, with a link to add it again
 *
 * @phpstan-import-type DownloadRow from WantedDownloadRepositoryInterface
 */
interface WantedDownloadNotifierInterface
{
    /**
     * @param string $source the name of where the album was fetched from
     * @param DownloadRow $download
     * @param list<string> $extensions the audio formats the folder holds
     * @param bool $inLibrary whether the library already holds the album
     */
    public function downloaded(User $user, string $source, array $download, array $extensions, bool $clean, bool $inLibrary): void;

    /**
     * @param DownloadRow $download
     */
    public function failed(User $user, string $source, array $download, string $reason): void;

    /**
     * @param DownloadRow $download
     */
    public function notFound(User $user, string $source, array $download): void;
}
