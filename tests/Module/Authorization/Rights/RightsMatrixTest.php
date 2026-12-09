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

use Ampache\Config\ConfigContainer;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Gui\Preferences\PreferencePrerequisite;
use Ampache\Module\System\Preference;
use PHPUnit\Framework\TestCase;

/**
 * The rights matrix is complete, names only things that exist, and the documentation is generated from it
 */
class RightsMatrixTest extends TestCase
{
    public function testEveryCellIsFilledForTheSevenRoles(): void
    {
        $roles = array_column(RightRoleEnum::columns(), 'value');
        foreach (new RightsMatrix()->all() as $right) {
            self::assertSame($roles, array_keys($right->cells), $right->key());

            foreach ($right->cells as $cell) {
                // an empty list of conditions would read as a cell that always holds, which `true` already says
                self::assertNotSame([], $cell, $right->key());
            }
        }
    }

    public function testEveryConditionUsesAnOperatorTheMatcherKnows(): void
    {
        $known = [PreferencePrerequisite::IS_ON, Right::LEVEL_AT_MOST, Right::LEVEL_AT_MOST_OR_ZERO];
        foreach (new RightsMatrix()->all() as $right) {
            foreach ($right->cells as $cell) {
                foreach ((is_array($cell)) ? $cell : [] as $condition) {
                    self::assertContains($condition[1], $known, $right->key());
                }
            }
        }
    }

    public function testEveryGuardIsAMethodThatExists(): void
    {
        foreach (new RightsMatrix()->all() as $right) {
            self::assertNotSame([], $right->guards, $right->key());

            foreach ($right->guards as $guard) {
                [$class, $method] = explode('::', $guard);

                self::assertTrue(method_exists($class, $method), $guard);
            }
        }
    }

    public function testEveryRightBelongsToTheRightCategoryAndEntry(): void
    {
        foreach (new RightsMatrix()->all() as $right) {
            self::assertStringStartsWith($right->category->value . '.', $right->id);
            self::assertContains($right->entry, [Right::WEB, ...array_keys(RightsMatrix::ENTRY_SWITCHES)]);
        }
    }

    public function testEverySettingIsAPreferenceOrAConfigKey(): void
    {
        $config = (string) file_get_contents(__DIR__ . '/../../../../config/ampache.cfg.php.dist');
        foreach (new RightsMatrix()->settings() as $setting) {
            if (PreferencePrerequisite::isConfigKey($setting)) {
                // a key commented out in the shipped file still exists, it is just off by default
                self::assertMatchesRegularExpression('/^;?' . preg_quote(RightsEvaluator::settingKey($setting), '/') . ' = /m', $config, $setting);

                continue;
            }

            self::assertArrayHasKey($setting, Preference::DEFAULTS);
        }
    }

    public function testKeysAreUnique(): void
    {
        $keys = array_map(static fn(Right $right): string => $right->key(), new RightsMatrix()->all());

        self::assertSame(array_values(array_unique($keys)), $keys);
    }

    public function testTheDocumentationIsUpToDate(): void
    {
        $matrix        = new RightsMatrix();
        $documentation = new RightsDocumentation(
            $matrix,
            new RightsEvaluator(new ConfigContainer([]), $matrix),
            new PreferenceHelpCatalog()
        );

        // run `composer rights:docs` after changing the matrix; the stamp is the only part left out
        foreach (RightsDocumentation::FILES as $name) {
            $file = (string) file_get_contents(__DIR__ . '/../../../../docs/' . $name);

            self::assertNotSame('', RightsDocumentation::readStamp($file), $name . ' carries no stamp');
            self::assertSame($file, $documentation->render($name, RightsDocumentation::readStamp($file)));
        }
    }
}
