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

namespace Ampache\Module\User\Notification;

use Ampache\MockeryTestCase;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Mockery\MockInterface;

class StreamLimitNotifierTest extends MockeryTestCase
{
    private StreamLimitNotifier $subject;
    private User&MockInterface $user;
    private UserNotifierInterface&MockInterface $userNotifier;
    private UserRepositoryInterface&MockInterface $userRepository;

    public function testAGuestAccountIsNeverNotified(): void
    {
        $this->user->access = 5;
        $this->userRepository->shouldNotReceive('getUserData');
        $this->userNotifier->shouldNotReceive('notify');

        static::assertFalse($this->subject->limitReached($this->user, 'hits', 'hits', 30));
    }

    public function testAHitAfterTheWindowHasPassedSendsTheNoticeAgain(): void
    {
        $this->userRepository->expects('getUserData')->andReturn(['stream_control_notified_hits' => (string) (time() - 2 * 86400)]);
        $this->userRepository->expects('setUserData');
        $this->userNotifier->expects('notify')->once();

        static::assertTrue($this->subject->limitReached($this->user, 'hits', 'hits', 1));
    }

    public function testASecondHitInsideTheWindowSendsNothing(): void
    {
        $this->userRepository->expects('getUserData')->andReturn(['stream_control_notified_hits' => (string) (time() - 3600)]);
        $this->userNotifier->shouldNotReceive('notify');
        $this->userRepository->shouldNotReceive('setUserData');

        static::assertFalse($this->subject->limitReached($this->user, 'hits', 'hits', 1));
    }

    public function testTheFirstHitOfTheWindowSendsTheNoticeAndRemembersIt(): void
    {
        $this->userRepository->expects('getUserData')->with(7, 'stream_control_notified_hits')->andReturn([]);
        $this->userRepository->expects('setUserData')->with(7, 'stream_control_notified_hits', \Mockery::type('int'));
        $this->userNotifier->expects('notify')->with($this->user, \Mockery::type('string'), \Mockery::type('string'), 'notify_method')->once();

        static::assertTrue($this->subject->limitReached($this->user, 'hits', 'hits', 30));
    }

    protected function setUp(): void
    {
        $this->userNotifier   = $this->mock(UserNotifierInterface::class);
        $this->userRepository = $this->mock(UserRepositoryInterface::class);
        $this->user           = $this->mock(User::class);
        $this->user->id       = 7;
        $this->user->access   = 25;

        $this->subject = new StreamLimitNotifier($this->userNotifier, $this->userRepository);
    }
}
