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

namespace Ampache\Module\Util;

use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Share;
use PHPUnit\Framework\TestCase;

class ObjectTypeLabelTest extends TestCase
{
    public function testEveryCollectionAndShareTypeHasAReadableLabel(): void
    {
        $types = array_merge(
            Collection::VALID_TYPES,
            array_map(static fn(LibraryItemEnum $type): string => $type->value, Share::VALID_TYPES)
        );

        foreach ($types as $type) {
            static::assertStringNotContainsString('_', ObjectTypeLabel::get($type), $type);
            static::assertNotSame($type, ObjectTypeLabel::get($type), $type);
        }
    }

    public function testGetReturnsReadableLabels(): void
    {
        static::assertSame('Album Disk', ObjectTypeLabel::get('album_disk'));
        static::assertSame('Podcast Episode', ObjectTypeLabel::get('podcast_episode'));
        static::assertSame('Radio Station', ObjectTypeLabel::get('live_stream'));
        static::assertSame('Smart Playlist', ObjectTypeLabel::get('smartlist'));
    }

    public function testTableSpellingsShareTheApiLabel(): void
    {
        static::assertSame(ObjectTypeLabel::get('genre'), ObjectTypeLabel::get('tag'));
        static::assertSame('Search', ObjectTypeLabel::get('search'));
    }

    public function testUnknownTypeFallsBackToItsReadableName(): void
    {
        static::assertSame('Some Thing', ObjectTypeLabel::get('some_thing'));
    }
}
