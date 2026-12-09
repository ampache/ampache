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
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Database\database_object;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the account page and "view as" say about a right: held, or what is missing
 */
class RightsEvaluatorTest extends TestCase
{
    private const int VIEWER = 42;

    /**
     * @return iterable<string, array{string, RightRoleEnum, array<string, string>, ?string}>
     */
    public static function provideRefusals(): iterable
    {
        yield 'a cell that always holds' => ['library.edit@web', RightRoleEnum::CONTENT_MANAGER, [], null];
        yield 'a user is sent to the lowest level that may' => ['library.edit@web', RightRoleEnum::USER, [], 'Requires the Content Manager level'];
        yield 'nobody signed in is too' => ['library.edit@web', RightRoleEnum::ANONYMOUS, [], 'Requires the Content Manager level'];
        yield 'the owner column is not a level to ask for' => ['library.art@web', RightRoleEnum::USER, [], 'Requires the Content Manager level'];
        yield 'an uploader with the switch on' => ['library.edit@web', RightRoleEnum::OWNER, ['upload_allow_edit' => '1'], null];
        yield 'an uploader with the switch off is told which one' => ['library.edit@web', RightRoleEnum::OWNER, ['upload_allow_edit' => '0'], 'Disabled: Allow users to edit uploaded songs'];
        yield 'a config key is named as the file spells it' => ['library.delete@web', RightRoleEnum::MANAGER, ['config:delete_from_disk' => ''], 'Disabled: delete_from_disk in the server configuration file'];
        yield 'a level setting above the role' => ['upload.send@web', RightRoleEnum::GUEST, ['allow_upload' => '1', 'upload_access_level' => '25'], 'Asks for a higher access level: Upload Access Level'];
        yield 'a level setting the role meets' => ['upload.send@web', RightRoleEnum::GUEST, ['allow_upload' => '1', 'upload_access_level' => '5'], null];
        yield 'a level setting written as a name' => ['playback.stream@web', RightRoleEnum::USER, ['allow_stream_playback' => '1', 'config:webplayer_level' => 'user'], null];
        yield 'level 0 lets nobody in' => ['upload.send@web', RightRoleEnum::ADMIN, ['allow_upload' => '1', 'upload_access_level' => '0'], 'Asks for a higher access level: Upload Access Level'];
        yield 'level 0 lets everybody in where the guard reads it so' => ['playback.stream@web', RightRoleEnum::GUEST, ['allow_stream_playback' => '1', 'config:webplayer_level' => '0'], null];
        yield 'a setting that was not read' => ['library.edit@web', RightRoleEnum::OWNER, [], 'Disabled: Allow users to edit uploaded songs'];
        yield 'a row nobody holds' => ['library.disabled@subsonic', RightRoleEnum::ADMIN, [], 'Nobody may do this'];
    }

    /**
     * @return iterable<string, array{int, RightRoleEnum}>
     */
    public static function provideRoles(): iterable
    {
        yield 'no access' => [0, RightRoleEnum::ANONYMOUS];
        yield 'guest' => [AccessLevelEnum::GUEST->value, RightRoleEnum::GUEST];
        yield 'user' => [AccessLevelEnum::USER->value, RightRoleEnum::USER];
        yield 'between two levels' => [30, RightRoleEnum::USER];
        yield 'content manager' => [AccessLevelEnum::CONTENT_MANAGER->value, RightRoleEnum::CONTENT_MANAGER];
        yield 'manager' => [AccessLevelEnum::MANAGER->value, RightRoleEnum::MANAGER];
        yield 'admin' => [AccessLevelEnum::ADMIN->value, RightRoleEnum::ADMIN];
    }

    #[DataProvider('provideRoles')]
    public function testAnAccountFallsInTheColumnOfItsLevel(int $access, RightRoleEnum $expected): void
    {
        $user         = new User();
        $user->access = $access;

        self::assertSame($expected, RightRoleEnum::fromUser($user));
    }

    #[DataProvider('provideRefusals')]
    public function testARefusalSaysWhatIsMissing(string $key, RightRoleEnum $role, array $values, ?string $expected): void
    {
        self::assertSame($expected, $this->createSubject()->refusal($this->findRight($key), $role, $values));
    }

    public function testDefaultsAreTheShippedValues(): void
    {
        $defaults = $this->createSubject()->defaults();

        self::assertSame('1', $defaults['upload_allow_edit']);
        self::assertSame('25', $defaults['upload_access_level']);
        self::assertSame('user', $defaults['config:webplayer_level']);
        // spelled "true" in the shipped config file
        self::assertSame('1', $defaults['config:sociable']);
        // commented out in the shipped config file
        self::assertSame('', $defaults['config:delete_from_disk']);
    }

    public function testNobodySignedInIsAnonymous(): void
    {
        self::assertSame(RightRoleEnum::ANONYMOUS, RightRoleEnum::fromUser(null));
    }

    public function testNobodySignedInReadsTheSystemValues(): void
    {
        $this->cachePreferences(-1, ['download' => '0']);

        self::assertSame('0', $this->createSubject()->collect(null)['download']);
    }

    public function testViewingAsAUserReadsTheirPreferencesAndTheSystemOnes(): void
    {
        // the server allows uploads, which the account's own row cannot override, and the account turned downloads off
        $this->cachePreferences(-1, ['allow_upload' => '1', 'download' => '1', 'upload_allow_edit' => '0']);
        $this->cachePreferences(self::VIEWER, ['allow_upload' => '0', 'download' => '0', 'upload_allow_edit' => '1']);

        $user         = new User();
        $user->id     = self::VIEWER;
        $user->access = AccessLevelEnum::USER->value;

        $subject = new RightsEvaluator(new ConfigContainer(['allow_zip_download' => true, 'webplayer_level' => 'user']), new RightsMatrix());
        $values  = $subject->collect($user);

        self::assertSame('1', $values['allow_upload']);
        self::assertSame('0', $values['download']);
        self::assertSame('0', $values['upload_allow_edit']);
        self::assertSame('1', $values['config:allow_zip_download']);
        self::assertSame('user', $values['config:webplayer_level']);
        self::assertSame('Disabled: Allow Downloads', $subject->refusal($this->findRight('playback.zip@web'), RightRoleEnum::USER, $values));
        self::assertSame('Disabled: Allow users to edit uploaded songs', $subject->refusal($this->findRight('library.edit@web'), RightRoleEnum::OWNER, $values));
        self::assertNull($subject->refusal($this->findRight('upload.send@web'), RightRoleEnum::USER, $values));
    }

    protected function tearDown(): void
    {
        database_object::clear_cache();
    }

    /**
     * Fills the cache Preference::get_by_user() reads before the database, with every setting of the matrix
     *
     * @param array<string, string> $values
     */
    private function cachePreferences(int $userId, array $values): void
    {
        foreach (new RightsMatrix()->settings() as $setting) {
            database_object::add_to_cache('get_by_user-' . $setting, $userId, [$values[$setting] ?? '1']);
        }
    }

    private function createSubject(): RightsEvaluator
    {
        return new RightsEvaluator(new ConfigContainer([]), new RightsMatrix());
    }

    private function findRight(string $key): Right
    {
        foreach (new RightsMatrix()->all() as $right) {
            if ($right->key() === $key) {
                return $right;
            }
        }

        self::fail('No right ' . $key);
    }
}
