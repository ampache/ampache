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

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Repository\Model\Song;
use ReflectionMethod;

/**
 * The transcoding extension counts every bitrate in bits per second, and a 0 is no limit rather than a target: with
 * no limit the target is the source rate.
 */
class OpenSubsonicTranscodeBitrateTest extends MockeryTestCase
{
    public function testAClientLimitIsReadInBitsPerSecond(): void
    {
        $song           = $this->mock(Song::class);
        $song->type     = 'mp3';
        $song->bitrate  = 192000;
        $song->channels = 2;
        $song->rate     = 44100;

        $reasons = new ReflectionMethod(OpenSubsonic_Transcode::class, '_directPlayReasons')->invoke(null, $song, ['maxAudioBitrate' => 128000]);
        $source  = new ReflectionMethod(OpenSubsonic_Transcode::class, '_sourceStream')->invoke(null, $song);

        self::assertSame(['The bitrate exceeds the client maximum of 128000 bps'], $reasons);
        self::assertSame(192000, $source['audioBitrate']);
    }

    public function testAServerWithoutLimitTranscodesAtTheClientLimit(): void
    {
        $previous = [];
        foreach (['transcode_bitrate', 'max_bit_rate', 'min_bit_rate'] as $key) {
            $previous[$key] = AmpConfig::get($key);
            AmpConfig::set($key, 0, true);
        }

        try {
            $target = new ReflectionMethod(OpenSubsonic_Transcode::class, '_targetBitrate');
            $limits = [
                $target->invoke(null, ['maxTranscodingAudioBitrate' => 96000], 'ogg', 192000),
                $target->invoke(null, ['maxAudioBitrate' => 128000], 'ogg', 192000),
                // nothing limits it: the source rate, held to what mp3 can carry
                $target->invoke(null, [], 'mp3', 192000),
                $target->invoke(null, [], 'mp3', 1411000),
                // nothing is known
                $target->invoke(null, [], 'unknown', 0),
            ];
        } finally {
            AmpConfig::set_by_array($previous, true);
        }

        self::assertSame([96000, 128000, 192000, 320000, 0], $limits);
    }
}
