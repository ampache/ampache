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
use Ampache\Module\System\Plugin\PluginRetrieverInterface;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Module\Util\MailerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PrivateMessageRepositoryInterface;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

class UserNotifierTest extends MockeryTestCase
{
    private LoggerInterface&MockInterface $logger;
    private MailerInterface&MockInterface $mailer;
    private PrivateMessageRepositoryInterface&MockInterface $messages;
    private UserNotifier $subject;
    private User&MockInterface $user;

    public function testAMessageThatCannotBeStoredIsLoggedAndDoesNotStopTheCaller(): void
    {
        $this->user->allows('getId')->andReturn(7);
        $this->messages->expects('create')->andThrow(new RuntimeException('Data too long for column'));
        $this->logger->expects('error')->once();

        $this->subject->notify($this->user, 'A subject', 'A body');
    }

    public function testBothModeSendsTheEmailAndThePrivateMessage(): void
    {
        $this->expectEmail(true);
        $this->messages->expects('create')->andReturn(1);

        $this->user->prefs = ['mode' => 'both'];
        $this->subject->notify($this->user, 'A subject', 'A body', 'mode');
    }

    public function testEmailModeFallsBackToAPrivateMessageWhenMailIsOff(): void
    {
        $this->user->email = 'a@example.org';
        $this->mailer->allows('isMailEnabled')->andReturn(false);
        $this->messages->expects('create')->andReturn(1);

        $this->user->prefs = ['mode' => 'email'];
        $this->subject->notify($this->user, 'A subject', 'A body', 'mode');
    }

    public function testEmailModeFallsBackToAPrivateMessageWhenTheEmailFails(): void
    {
        $this->expectEmail(false);
        $this->messages->expects('create')->andReturn(1);

        $this->user->prefs = ['mode' => 'email'];
        $this->subject->notify($this->user, 'A subject', 'A body', 'mode');
    }

    public function testEmailModeSendsAnEmailAndNoPrivateMessage(): void
    {
        $this->expectEmail(true);
        $this->messages->shouldNotReceive('create');

        $this->user->prefs = ['mode' => 'email'];
        $this->subject->notify($this->user, 'A subject', 'A body', 'mode');
    }

    public function testTheDefaultIsAPrivateMessageToTheUser(): void
    {
        $this->messages->expects('create')->with($this->user, $this->user, 'A subject', 'A body')->andReturn(1);
        $this->mailer->shouldNotReceive('send');

        $this->subject->notify($this->user, 'A subject', 'A body');
    }

    protected function setUp(): void
    {
        $this->messages = $this->mock(PrivateMessageRepositoryInterface::class);
        $this->logger   = $this->mock(LoggerInterface::class);
        $this->mailer   = $this->mock(MailerInterface::class);
        $this->user     = $this->mock(User::class);
        $this->user->allows('set_preferences');
        $this->user->prefs = [];

        $plugins = $this->mock(PluginRetrieverInterface::class);
        $plugins->allows('retrieveByType')->with(PluginTypeEnum::NOTIFIER, $this->user)->andReturn((static fn(): \Generator => yield from [])());

        $this->subject = new UserNotifier($this->messages, $this->mailer, $plugins, $this->logger);
    }

    private function expectEmail(bool $sent): void
    {
        $this->user->email    = 'a@example.org';
        $this->user->fullname = 'A User';
        $this->mailer->allows('isMailEnabled')->andReturn(true);
        $this->mailer->expects('set_default_sender')->andReturnSelf();
        $this->mailer->expects('setRecipient')->with('a@example.org', 'A User')->andReturnSelf();
        $this->mailer->expects('setSubject')->with('A subject')->andReturnSelf();
        $this->mailer->expects('setMessage')->with('A body')->andReturnSelf();
        $this->mailer->expects('send')->andReturn($sent);
    }
}
