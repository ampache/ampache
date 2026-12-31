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

use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Override;

/**
 * The last notice is kept in user_data as `stream_control_notified_<limit>` so a blocked player does not repeat it
 */
final readonly class StreamLimitNotifier implements StreamLimitNotifierInterface
{
    private const string KEY_PREFIX = 'stream_control_notified_';

    public function __construct(
        private UserNotifierInterface $userNotifier,
        private UserRepositoryInterface $userRepository,
    ) {}

    #[Override]
    public function limitReached(User $user, string $limitKey, string $what, int $days): bool
    {
        if ($user->id < 1 || $user->access <= AccessLevelEnum::GUEST->value) {
            return false;
        }

        $key  = self::KEY_PREFIX . $limitKey;
        $now  = time();
        $last = (int) ($this->userRepository->getUserData($user->id, $key)[$key] ?? 0);
        if ($last > 0 && ($now - $last) < ($days * 86400)) {
            return false;
        }

        $this->userRepository->setUserData($user->id, $key, $now);
        $this->userNotifier->notify(
            $user,
            T_('Stream limit reached'),
            sprintf(
                /* HINT: name of the limit (hits, time or bandwidth), number of days */
                T_('You have reached your streaming limit for %1$s in the last %2$d days. Streaming resumes once your usage falls back under the limit.'),
                $what,
                $days
            ),
            'notify_method'
        );

        return true;
    }
}
