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

use Ampache\Module\User\Notification\UserNotifierInterface;
use Ampache\Repository\Model\User;
use Override;

/**
 * Tells a user what a scan added
 */
final readonly class WantedScanNotifier implements WantedScanNotifierInterface
{
    private const int LISTED = 25;

    public function __construct(
        private UserNotifierInterface $userNotifier,
    ) {}

    #[Override]
    public function scanned(User $user, array $titles): void
    {
        $shown = array_slice($titles, 0, self::LISTED);
        $lines = [
            sprintf(
                /* HINT: count of albums */
                nT_('The scan of your favorite artists added %d missing album to the wanted list.', 'The scan of your favorite artists added %d missing albums to the wanted list.', count($titles)),
                count($titles)
            ),
            implode("\n", array_map(static fn(string $title): string => '- ' . $title, $shown)),
        ];

        if (count($titles) > count($shown)) {
            $lines[] = sprintf(
                /* HINT: count of albums */
                T_('And %d more.'),
                count($titles) - count($shown)
            );
        }

        $this->userNotifier->notify($user, T_('Missing albums found for your favorite artists'), implode("\n\n", $lines), 'wanted_notify');
    }
}
