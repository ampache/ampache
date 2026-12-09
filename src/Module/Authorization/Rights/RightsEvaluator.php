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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Gui\Preferences\PreferencePrerequisite;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\User;

/**
 * Reads the matrix for one role and the settings of this server: whether a right holds, and if not, what is missing
 */
final readonly class RightsEvaluator
{
    private const string CONFIG_FILE = __DIR__ . '/../../../../config/ampache.cfg.php.dist';

    public function __construct(
        private ConfigContainerInterface $configContainer,
        private RightsMatrix $rightsMatrix,
    ) {}

    /**
     * A level setting as a number, whether the server stores it as one or by its name
     */
    public static function level(string $value): int
    {
        if (is_numeric($value)) {
            return (int) $value;
        }

        return AccessLevelEnum::fromTextual($value)->value;
    }

    /**
     * A setting as its preference or the config file spells it, without the `config:` mark
     */
    public static function settingKey(string $setting): string
    {
        if (PreferencePrerequisite::isConfigKey($setting)) {
            return substr($setting, strlen(PreferencePrerequisite::CONFIG_PREFIX));
        }

        return $setting;
    }

    /**
     * The values the matrix reads, as the guards see them for that user, or for nobody signed in
     *
     * @return array<string, string>
     */
    public function collect(?User $user): array
    {
        $values = [];
        foreach ($this->rightsMatrix->settings() as $setting) {
            if (PreferencePrerequisite::isConfigKey($setting)) {
                $value = $this->configContainer->get(self::settingKey($setting));
                if (is_bool($value)) {
                    $value = (int) $value;
                }

                $values[$setting] = (string) $value;

                continue;
            }

            // a system preference has one value for everybody, kept under user -1
            $userId = -1;
            if ($user instanceof User && Preference::DEFAULTS[$setting][4] !== 'system') {
                $userId = $user->getId();
            }

            $values[$setting] = (string) Preference::get_by_user($userId, $setting);
        }

        return $values;
    }

    /**
     * The values a fresh install ships with, which is what the generated documentation describes
     *
     * @return array<string, string>
     */
    public function defaults(): array
    {
        // a setting commented out in the shipped file is off
        $config = parse_ini_file(self::CONFIG_FILE);
        if ($config === false) {
            $config = [];
        }

        $values = [];
        foreach ($this->rightsMatrix->settings() as $setting) {
            $value = Preference::DEFAULTS[$setting][0] ?? '';
            if (PreferencePrerequisite::isConfigKey($setting)) {
                $value = (string) ($config[self::settingKey($setting)] ?? '');
                // the shipped file spells its switches "true", which the server reads as on
                if ($value === 'true') {
                    $value = '1';
                }
            }

            $values[$setting] = $value;
        }

        return $values;
    }

    /**
     * The name of a setting as the preference pages show it, or as the config file spells it
     */
    public function describe(string $setting): string
    {
        if (PreferencePrerequisite::isConfigKey($setting)) {
            return sprintf(T_('%s in the server configuration file'), self::settingKey($setting));
        }

        return T_(Preference::DEFAULTS[$setting][1]);
    }

    /**
     * A setting that was not read never holds; a level setting at 0 lets nobody through, or everybody when the
     * condition says so
     *
     * @param array{0: string, 1: string, 2?: string} $condition
     * @param array<string, string> $values
     */
    public function holds(array $condition, array $values): bool
    {
        $value = $values[$condition[0]] ?? '';
        if (Right::isLevel($condition)) {
            $level = self::level($value);
            if ($level < 1) {
                return $condition[1] === Right::LEVEL_AT_MOST_OR_ZERO;
            }

            return $level <= (int) ($condition[2] ?? 0);
        }

        return $value === '1';
    }

    /**
     * Null when the role holds the right with these values, otherwise the reason it does not
     *
     * @param array<string, string> $values
     */
    public function refusal(Right $right, RightRoleEnum $role, array $values): ?string
    {
        $cell = $right->cell($role);
        if ($cell === true) {
            return null;
        }

        if ($cell === false) {
            return $this->requiredLevel($right, $role);
        }

        foreach ($cell as $condition) {
            if ($this->holds($condition, $values)) {
                continue;
            }

            if (Right::isLevel($condition)) {
                return sprintf(T_('Asks for a higher access level: %s'), $this->describe($condition[0]));
            }

            return sprintf(T_('Disabled: %s'), $this->describe($condition[0]));
        }

        return null;
    }

    /**
     * The lowest level above the role that has the right at all, the owner column aside
     */
    private function requiredLevel(Right $right, RightRoleEnum $role): string
    {
        $above = false;
        foreach (RightRoleEnum::columns() as $candidate) {
            if ($above && $candidate !== RightRoleEnum::OWNER && $right->cell($candidate) !== false) {
                return sprintf(T_('Requires the %s level'), $candidate->label());
            }

            $above = $above || $candidate === $role;
        }

        return T_('Nobody may do this');
    }
}
