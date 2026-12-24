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

namespace Ampache\Plugin;

use Ampache\MockeryTestCase;
use Ampache\Module\Util\UrlValidatorInterface;
use Ampache\Repository\Model\Song;

class AmpacheLrcLibTest extends MockeryTestCase
{
    public function testADurationFarFromTheSongRulesAnItemOut(): void
    {
        $far = $this->item(6, '[00:01.00] too long', null, ['duration' => 600.0]);

        self::assertNull($this->plugin([$far])->get_lyrics($this->song()));
    }

    public function testAMismatchedTimedItemDoesNotBeatAMatchingPlainOne(): void
    {
        $other  = $this->item(4, '[00:01.00] wrong song', 'wrong', ['trackName' => 'Another Song']);
        $lyrics = $this->plugin([$other, $this->item(5, null, 'right words')])->get_lyrics($this->song());

        self::assertSame('right words', $lyrics['text']);
    }

    public function testAnInstrumentalWithNoLyricsAtAllIsNotAMatch(): void
    {
        self::assertNull($this->plugin([$this->item(7, null, null)])->get_lyrics($this->song()));
        self::assertNull($this->plugin([$this->item(8, '   ', '')])->get_lyrics($this->song()));
    }

    public function testAnItemWithOnlyTimedLyricsIsAccepted(): void
    {
        $lyrics = $this->plugin([$this->item(3, '[00:02.00] only timed', null)])->get_lyrics($this->song());

        self::assertSame('[00:02.00] only timed', $lyrics['text']);
    }

    public function testAnUnreachableServerGivesNothing(): void
    {
        self::assertNull($this->plugin(null)->get_lyrics($this->song()));
    }

    public function testAPlainMatchIsUsedWhenNoTimedOneExists(): void
    {
        $lyrics = $this->plugin([$this->item(1, null, 'plain words')])->get_lyrics($this->song());

        self::assertSame('plain words', $lyrics['text']);
    }

    public function testATimedMatchBeatsAnEarlierPlainOne(): void
    {
        $lyrics = $this->plugin([
            $this->item(1, null, 'plain words'),
            $this->item(2, "[00:01.00] timed words\n[00:05.50] more", 'plain words'),
        ])->get_lyrics($this->song());

        self::assertSame("[00:01.00] timed words\n[00:05.50] more", $lyrics['text']);
        self::assertStringEndsWith('/api/get/2', $lyrics['url']);
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function item(int $id, ?string $synced, ?string $plain, array $override = []): array
    {
        return $override + [
            'id' => $id,
            'name' => 'Title',
            'trackName' => 'Title',
            'artistName' => 'Artist',
            'albumName' => 'Album',
            'duration' => 200.0,
            'plainLyrics' => $plain,
            'syncedLyrics' => $synced,
        ];
    }

    /**
     * @param array<int, array<string, mixed>>|null $response
     */
    private function plugin(?array $response): AmpacheLrcLib
    {
        return new class ($this->mock(UrlValidatorInterface::class), $response) extends AmpacheLrcLib {
            /**
             * @param array<int, array<string, mixed>>|null $response
             */
            public function __construct(UrlValidatorInterface $validator, private readonly ?array $response)
            {
                parent::__construct($validator);
            }

            #[\Override]
            protected function _query_server(string $path_str, string $query_str = ''): ?array
            {
                return $this->response;
            }
        };
    }

    private function song(): Song
    {
        $song = \Mockery::mock(Song::class)->makePartial();
        $song->shouldReceive('get_parent_fullname')->andReturn('Artist');
        $song->shouldReceive('get_album_fullname')->andReturn('Album');
        $song->title = 'Title';
        $song->time  = 202;

        return $song;
    }
}
