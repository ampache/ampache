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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Repository\Model\User;

/**
 * The columns of the rights matrix: the access levels, plus nobody signed in and a user acting on their own upload
 */
enum RightRoleEnum: string
{
    case ADMIN           = 'admin';
    case ANONYMOUS       = 'anonymous';
    case CONTENT_MANAGER = 'content_manager';
    case GUEST           = 'guest';
    case MANAGER         = 'manager';
    case OWNER           = 'owner';
    case USER            = 'user';

    /**
     * The columns in the order a table shows them, lowest level first; `cases()` is alphabetical
     *
     * @return list<self>
     */
    public static function columns(): array
    {
        return [self::ANONYMOUS, self::GUEST, self::USER, self::OWNER, self::CONTENT_MANAGER, self::MANAGER, self::ADMIN];
    }

    /**
     * The column an account falls in by its access level, ignoring what it owns
     */
    public static function fromUser(?User $user): self
    {
        $access = $user->access ?? 0;
        foreach ([self::ADMIN, self::MANAGER, self::CONTENT_MANAGER, self::USER, self::GUEST] as $role) {
            if ($access >= $role->level()->value) {
                return $role;
            }
        }

        return self::ANONYMOUS;
    }

    /**
     * Whether the role is signed in and stands at `$lowest` or above; nobody signed in reaches no level, not even 0
     */
    public function isAtLeast(self $lowest): bool
    {
        return $this !== self::ANONYMOUS && $this->level()->value >= $lowest->level()->value;
    }

    /**
     * The column header
     */
    public function label(): string
    {
        return match ($this) {
            self::ANONYMOUS => T_('Not signed in'),
            self::OWNER => T_('Owner'),
            default => $this->level()->toDescription(),
        };
    }

    /**
     * The access level the column stands for; an owner is a user acting on what they uploaded or created
     */
    public function level(): AccessLevelEnum
    {
        return match ($this) {
            self::ANONYMOUS => AccessLevelEnum::DEFAULT,
            self::GUEST => AccessLevelEnum::GUEST,
            self::USER, self::OWNER => AccessLevelEnum::USER,
            self::CONTENT_MANAGER => AccessLevelEnum::CONTENT_MANAGER,
            self::MANAGER => AccessLevelEnum::MANAGER,
            self::ADMIN => AccessLevelEnum::ADMIN,
        };
    }
}
