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

use Ampache\Module\System\LegacyLogger;
use Ampache\Module\System\Plugin\PluginRetrieverInterface;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Module\Util\MailerInterface;
use Ampache\Plugin\PluginNotifyInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PrivateMessageRepositoryInterface;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Private messages go from the user to themselves, the one sender every install has
 */
final readonly class UserNotifier implements UserNotifierInterface
{
    public function __construct(
        private PrivateMessageRepositoryInterface $privateMessageRepository,
        private MailerInterface $mailer,
        private PluginRetrieverInterface $pluginRetriever,
        private LoggerInterface $logger,
    ) {}

    #[Override]
    public function notify(User $user, string $subject, string $body, string $modePreference = ''): void
    {
        $user->set_preferences();
        $mode = ($modePreference !== '') ? (string) ($user->prefs[$modePreference] ?? 'message') : 'message';

        $emailed = false;
        if ($mode === 'email' || $mode === 'both') {
            $emailed = $this->email($user, $subject, $body);
        }

        // an email that cannot be sent falls back to the private message
        if ($mode !== 'email' || !$emailed) {
            try {
                $this->privateMessageRepository->create($user, $user, $subject, $body);
            } catch (Throwable $error) {
                $this->logger->error(
                    'Could not store the private message for user ' . $user->getId() . ': ' . $error->getMessage(),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
            }
        }

        foreach ($this->pluginRetriever->retrieveByType(PluginTypeEnum::NOTIFIER, $user) as $plugin) {
            if ($plugin->_plugin instanceof PluginNotifyInterface) {
                $plugin->_plugin->notify($user, $subject, $body);
            }
        }
    }

    private function email(User $user, string $subject, string $body): bool
    {
        if (!$this->mailer->isMailEnabled() || $user->email === null || $user->email === '') {
            return false;
        }

        try {
            return $this->mailer->set_default_sender()
                ->setRecipient($user->email, (string) $user->fullname)
                ->setSubject($subject)
                ->setMessage($body)
                ->send();
        } catch (Throwable) {
            return false;
        }
    }
}
