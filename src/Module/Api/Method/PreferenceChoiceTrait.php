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
use Ampache\Gui\Preferences\PreferenceInputRenderer;
use Ampache\Gui\Preferences\PreferenceSubject;
use Ampache\Repository\UserRepositoryInterface;

/**
 * Holding a preference with a fixed list of values to that list, as the preferences page does
 */
trait PreferenceChoiceTrait
{
    /**
     * The value to store, as its list spells it so " 5" or "05" is stored as the listed 5, and the part of
     * it the list refuses, null when it refuses none
     *
     * @return array{string, ?string}
     */
    private function listedValue(
        PreferenceChoiceProviderInterface $choiceProvider,
        UserRepositoryInterface $userRepository,
        PreferenceSubject $subject,
        string $name,
        string $value,
    ): array {
        // a few lists depend on other preferences of the account being edited, like the colors of its theme
        $held = [];
        foreach ($userRepository->getPreferenceRows($subject->userId, null, !$subject->isServer) as $row) {
            $held[$row['name']] = (string) ($row['value'] ?? '');
        }

        // the server has no playlists of its own, so its empty list cannot refuse anything
        $choices = $choiceProvider->find($name, $subject, $held);
        if ($choices === null || ($choices === [] && $subject->isServer)) {
            return [$value, null];
        }

        $parts = [$value];
        if (in_array($name, PreferenceInputRenderer::MULTIPLE, true)) {
            $parts = array_filter(explode(',', $value), static fn(string $part): bool => $part !== '');
        }

        $keys   = array_map(strval(...), array_keys($choices));
        $listed = [];
        foreach ($parts as $part) {
            // loosely, so 0.8 finds the listed 0.80, which is then what gets stored
            $index = array_search($part, $keys);
            if ($index === false) {
                return [$value, $part];
            }

            $listed[] = $keys[$index];
        }

        return [implode(',', $listed), null];
    }
}
