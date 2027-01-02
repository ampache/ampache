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

use Ampache\Repository\Model\User;

interface GuiGatekeeperInterface
{
    /**
     * Returns the currently logged-in user
     */
    public function getUser(): ?User;

    /**
     * Returns the id of the currently logged-in user
     */
    public function getUserId(): int;

    /**
     * Whether this install is a demo, the one flag several unrelated write paths all have to refuse on
     */
    public function isDemoMode(): bool;

    /**
     * Checks if the user may access the requested resource
     */
    public function mayAccess(
        AccessTypeEnum $type,
        AccessLevelEnum $level,
    ): bool;

    /**
     * Whether the user may administer, which demo mode never grants however high their level reads
     */
    public function mayAdminister(): bool;

    /**
     * Whether the user may edit an upload: a content manager always, the owner while upload_allow_edit is on
     */
    public function mayEditUpload(?int $ownerId): bool;

    /**
     * Whether the user may upload: uploads allowed and the user at the upload access level or above
     */
    public function mayUpload(): bool;
}
