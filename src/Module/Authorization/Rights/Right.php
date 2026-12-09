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

/**
 * One action on one entry point, and who may do it
 *
 * A cell is `true`, `false`, or the conditions that must all hold, written like the ones of
 * `PreferencePrerequisiteCatalog`: [setting, operator, value], a `config:` setting reading the config file. The only
 * operators are `PreferencePrerequisite::IS_ON`, `LEVEL_AT_MOST` and `LEVEL_AT_MOST_OR_ZERO`.
 */
final readonly class Right
{
    public const string API = 'api';

    public const string DAAP = 'daap';

    public const string JELLYFIN = 'jellyfin';

    /** The level setting lets the role's level through: a number, or a name such as `user` in the config file */
    public const string LEVEL_AT_MOST = 'level-at-most';

    /** As LEVEL_AT_MOST, but a level of 0 lets every account through, where LEVEL_AT_MOST lets none */
    public const string LEVEL_AT_MOST_OR_ZERO = 'level-at-most-or-zero';

    public const string SUBSONIC = 'subsonic';
    public const string UPNP     = 'upnp';
    public const string WEB      = 'web';

    /**
     * @param string $id the action, shared by its entry points
     * @param array<string, bool|list<array{0: string, 1: string, 2?: string}>> $cells by RightRoleEnum value
     * @param list<string> $guards the `Class::method` checking it, for whoever has to check or change the rule
     * @param string $help only when the label alone would not tell a newcomer what is meant
     * @param string $untested what no test checks on this row and why, empty while the tests run its guard in full
     * @param list<string> $interface the `Class::method` showing or hiding what leads to it, which follows the same cells
     */
    public function __construct(
        public string $id,
        public RightCategoryEnum $category,
        public string $entry,
        public string $label,
        public array $cells,
        public array $guards,
        public string $help = '',
        public string $untested = '',
        public array $interface = [],
    ) {}

    /**
     * Whether the condition compares the role with a level setting rather than reading a switch
     *
     * @param array{0: string, 1: string, 2?: string} $condition
     */
    public static function isLevel(array $condition): bool
    {
        return in_array($condition[1], [self::LEVEL_AT_MOST, self::LEVEL_AT_MOST_OR_ZERO], true);
    }

    /**
     * @return bool|list<array{0: string, 1: string, 2?: string}>
     */
    public function cell(RightRoleEnum $role): bool|array
    {
        return $this->cells[$role->value];
    }

    /**
     * The conditions of every cell in column order, repeats included; a plain yes or no cell has none
     *
     * @return list<array{0: string, 1: string, 2?: string}>
     */
    public function conditions(): array
    {
        $conditions = [];
        foreach ($this->cells as $cell) {
            if (is_array($cell)) {
                $conditions = [...$conditions, ...$cell];
            }
        }

        return $conditions;
    }

    /**
     * The entry point, as it is named on a page
     */
    public function entryLabel(): string
    {
        return match ($this->entry) {
            self::API => T_('API'),
            self::SUBSONIC => T_('Subsonic'),
            self::JELLYFIN => T_('Jellyfin'),
            self::DAAP => T_('DAAP'),
            self::UPNP => T_('UPnP'),
            default => T_('Web'),
        };
    }

    /**
     * The id of the action on this entry point, unique in the matrix
     */
    public function key(): string
    {
        return $this->id . '@' . $this->entry;
    }
}
