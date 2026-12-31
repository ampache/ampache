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

namespace Ampache\Module\Cli;

use Ampache\Module\Wanted\WantedScannerInterface;
use Ampache\Repository\UserRepositoryInterface;

final class WantedScanCommand extends AbstractWantedCommand
{
    public function __construct(
        private readonly WantedScannerInterface $scanner,
        private readonly UserRepositoryInterface $userRepository,
    ) {
        parent::__construct('wanted:scan', T_('Add and accept the missing albums of favorite artists; nothing is searched or downloaded'));

        $this->option('-u|--user', T_('Limit the scan to this username'), 'strval', '');

        $this->usage(
            '<bold>  wanted:scan</end> <comment> ## ' . T_('Scan the favorite artists of every user') . '</end><eol/>'
            . '<bold>  wanted:scan -u username</end> <comment> ## ' . T_('Scan the favorite artists of one user') . '</end><eol/>'
        );
    }

    public function execute(): int
    {
        if (!$this->scanFavorites($this->scanner, $this->userRepository, (string) $this->values()['user'])) {
            return 1;
        }

        return 0;
    }
}
