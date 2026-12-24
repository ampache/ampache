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
 */

namespace Ampache\Gui\Partial;

use PHPUnit\Framework\TestCase;

class ObjectHeaderViewTest extends TestCase
{
    public function testMoodsGetALineOfTheirOwnUnderTheGenres(): void
    {
        $html = new ObjectHeaderView(
            kind: 'Album',
            title: 'Record',
            tags: [new HeaderChip('Rock', url: '/tag/1', genre: true)],
            moods: [new HeaderChip('Calm', url: '/mood/2', genre: true)],
        )->render();

        self::assertMatchesRegularExpression('#<title>Genre</title>.*Rock.*</ul>\s*<ul [^>]*>.*<title>Mood</title>.*Calm#s', $html);
    }
}
