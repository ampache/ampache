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

use Ampache\MockeryTestCase;
use Ampache\Module\User\Notification\UserNotifierInterface;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;

class WantedScanNotifierTest extends MockeryTestCase
{
    private WantedScanNotifier $subject;
    private User&MockInterface $user;
    private UserNotifierInterface&MockInterface $userNotifier;

    public function testAScanSendsOneMessageListingTheTitles(): void
    {
        $this->userNotifier->expects('notify')->once()->withArgs(
            fn(User $to, string $subject, string $body, string $preference): bool => $to === $this->user
                && $preference === 'wanted_notify'
                && str_contains($body, '- A - One')
                && str_contains($body, 'And 5 more')
        );

        $titles = array_map(static fn(int $i): string => 'A - ' . ($i === 0 ? 'One' : 'Other ' . $i), range(0, 29));
        $this->subject->scanned($this->user, $titles);
    }

    protected function setUp(): void
    {
        $this->userNotifier = $this->mock(UserNotifierInterface::class);
        $this->user         = $this->mock(User::class);
        $this->subject      = new WantedScanNotifier($this->userNotifier);
    }
}
