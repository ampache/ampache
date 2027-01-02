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

namespace Ampache\Module\Authorization;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\System\Core;
use Ampache\Repository\Model\User;
use Override;

/**
 * Routes access checks and other authorization related calls to its static versions
 */
final readonly class GuiGatekeeper implements GuiGatekeeperInterface
{
    public function __construct(
        private PrivilegeCheckerInterface $privilegeChecker,
        private ConfigContainerInterface $configContainer,
    ) {}

    public function getUser(): ?User
    {
        $globalUser = Core::get_global('user');

        return ($globalUser instanceof User)
            ? $globalUser
            : null;
    }

    public function getUserId(): int
    {
        $user = $this->getUser();

        return ($user instanceof User)
            ? $user->getId()
            : 0;
    }

    #[Override]
    public function isDemoMode(): bool
    {
        return $this->configContainer->isDemoMode();
    }

    public function mayAccess(
        AccessTypeEnum $type,
        AccessLevelEnum $level,
    ): bool {
        return $this->privilegeChecker->check($type, $level);
    }

    #[Override]
    public function mayAdminister(): bool
    {
        // demo mode answers every privilege check with true, so it never reaches the level test
        return $this->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN)
            && !$this->isDemoMode();
    }

    #[Override]
    public function mayEditUpload(?int $ownerId): bool
    {
        if ($this->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER)) {
            return true;
        }

        // an upload made with no account has owner 0, which nobody signed in would otherwise match as theirs
        return $ownerId > 0
            && $ownerId === $this->getUserId()
            && $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::UPLOAD_ALLOW_EDIT);
    }

    #[Override]
    public function mayUpload(): bool
    {
        $level = AccessLevelEnum::tryFrom(
            $this->configContainer->getInt(ConfigurationKeyEnum::UPLOAD_ACCESS_LEVEL)
        ) ?? AccessLevelEnum::USER;

        return $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::ALLOW_UPLOAD)
            && $level !== AccessLevelEnum::DEFAULT
            && $this->mayAccess(AccessTypeEnum::INTERFACE, $level);
    }
}
