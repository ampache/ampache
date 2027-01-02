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

namespace Ampache\Module\Cache;

use Ampache\Module\Statistics\Stats;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionMethod;

class ObjectCacheTest extends TestCase
{
    public function testADiskIsCountedThroughItsSongs(): void
    {
        $sql = $this->sql('album_disk');

        self::assertStringContainsString("'album_disk' AS `object_type`", $sql);
        self::assertStringContainsString('`song`.`album` = `album_disk`.`album_id`', $sql);
        self::assertStringContainsString("`object_count`.`object_type` = 'song'", $sql);
    }

    public function testAnAllTimeCountHasNoDateLimit(): void
    {
        self::assertStringNotContainsString('`object_count`.`date` >=', $this->sql('song', 0));
        self::assertStringContainsString('`object_count`.`date` >=', $this->sql('song', 7));
    }

    public function testAPodcastIsCountedThroughItsEpisodes(): void
    {
        $sql = $this->sql('podcast');

        self::assertStringContainsString("'podcast' AS `object_type`", $sql);
        self::assertStringContainsString('`podcast_episode`.`podcast` AS `id`', $sql);
    }

    /** a type counted as another one ran the same queries again and rewrote the same rows */
    public function testEachTypeIsCountedOnce(): void
    {
        $types   = (array) new ReflectionClassConstant(ObjectCache::class, 'OBJECT_TYPES')->getValue();
        $counted = array_map(Stats::validate_type(...), $types);

        self::assertSame($counted, array_unique($counted));
    }

    public function testTheCacheIsWrittenForEveryUserWithoutAnyCondition(): void
    {
        $sql = $this->sql('song');

        self::assertStringContainsString("`object_count`.`object_type` = 'song'", $sql);
        self::assertStringContainsString('7 AS `threshold`', $sql);
        self::assertStringNotContainsString('`song`.`enabled`', $sql);
        self::assertStringNotContainsString('`object_count`.`user`', $sql);
    }

    private function sql(string $type, int $threshold = 7, string $countType = 'stream'): string
    {
        $subject = new ObjectCache();

        return (string) new ReflectionMethod($subject, 'topCountsSql')->invoke($subject, $type, $threshold, $countType);
    }
}
