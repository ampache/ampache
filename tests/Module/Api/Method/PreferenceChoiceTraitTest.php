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

namespace Ampache\Module\Api\Method;

use Ampache\Gui\Preferences\PreferenceChoiceProviderInterface;
use Ampache\Gui\Preferences\PreferenceSubject;
use Ampache\MockeryTestCase;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class PreferenceChoiceTraitTest extends MockeryTestCase
{
    /**
     * @return array<string, array{string, string, ?array<array-key, string>, array{string, ?string}}>
     */
    public static function values(): array
    {
        return [
            'padded' => ['popular_threshold', ' 5', [5 => '5', 10 => '10'], ['5', null]],
            'leading zero' => ['popular_threshold', '05', [5 => '5', 10 => '10'], ['5', null]],
            'decimal' => ['transcode_quality', '0.8', ['0.80' => '0.80'], ['0.80', null]],
            'several' => ['personalfav_playlist', '3,09', [3 => 'Mine', 9 => 'Theirs'], ['3,9', null]],
            'refused' => ['theme_color', 'pink', ['dark' => 'Dark'], ['pink', 'pink']],
            'free text' => ['notify_email', ' a@b.c', null, [' a@b.c', null]],
        ];
    }

    /**
     * @param ?array<array-key, string> $choices
     * @param array{string, ?string} $expected
     */
    #[DataProvider('values')]
    public function testAListedValueIsStoredAsItsListSpellsIt(string $name, string $value, ?array $choices, array $expected): void
    {
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(42);
        $users = $this->mock(UserRepositoryInterface::class);
        $users->shouldReceive('getPreferenceRows')->andReturn([]);
        $choiceProvider = $this->mock(PreferenceChoiceProviderInterface::class);
        $choiceProvider->shouldReceive('find')->andReturn($choices);

        $subject = new class {
            use PreferenceChoiceTrait;

            /**
             * @return array{string, ?string}
             */
            public function read(
                PreferenceChoiceProviderInterface $choiceProvider,
                UserRepositoryInterface $userRepository,
                PreferenceSubject $subject,
                string $name,
                string $value,
            ): array {
                return $this->listedValue($choiceProvider, $userRepository, $subject, $name, $value);
            }
        };

        $this->assertSame(
            $expected,
            $subject->read($choiceProvider, $users, PreferenceSubject::ownPreferences($user), $name, $value)
        );
    }
}
