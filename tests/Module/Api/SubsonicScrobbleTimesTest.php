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

namespace Ampache\Module\Api;

use Ampache\MockeryTestCase;

class SubsonicScrobbleTimesTest extends MockeryTestCase
{
    public function testASingleIdWithoutTimeIsNow(): void
    {
        $this->assertSame([5000], SubsonicApiApplication::scrobbleTimes(null, [200], 5000));
        $this->assertSame([1000], SubsonicApiApplication::scrobbleTimes('1000000', [200], 5000));
    }

    public function testATimeOfZeroIsNow(): void
    {
        $this->assertSame([5000], SubsonicApiApplication::scrobbleTimes('0', [200], 5000));
    }

    public function testEachIdKeepsTheTimeSentWithIt(): void
    {
        $this->assertSame([1000, 2000], SubsonicApiApplication::scrobbleTimes(['1000000', '2000000'], [200, 300], 5000));
    }

    // one shared time would have each play mark the one before it as skipped
    public function testIdsWithoutTimeArePlayedOneAfterTheOtherUpToNow(): void
    {
        $this->assertSame([4500, 4800, 5000], SubsonicApiApplication::scrobbleTimes(null, [100, 300, 200], 5000));
    }
}
