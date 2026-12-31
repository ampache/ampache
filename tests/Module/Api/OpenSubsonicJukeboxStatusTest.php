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
use Ampache\Module\Playback\Localplay\LocalPlay;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;

class OpenSubsonicJukeboxStatusTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: int, 1: float}>
     */
    public static function volumeProvider(): array
    {
        return [
            'silent' => [0, 0.0],
            'half' => [50, 0.5],
            'full' => [100, 1.0],
            'over range' => [250, 1.0],
        ];
    }

    #[DataProvider('volumeProvider')]
    public function testJsonGainIsAFractionOfTheVolume(int $volume, float $gain): void
    {
        $response = $this->json()->addJukeboxStatus(['subsonic-response' => []], $this->localplay($volume));

        self::assertSame($gain, $response['subsonic-response']['jukeboxStatus']['gain']);
    }

    #[DataProvider('volumeProvider')]
    public function testSubsonicJsonGainIsAFractionOfTheVolume(int $volume, float $gain): void
    {
        [$album, $folder, $fields, $song] = $this->dependencies();

        $response = new Subsonic_Json_Data($album, $folder, $song, $fields)
            ->addJukeboxStatus(['subsonic-response' => []], $this->localplay($volume));

        self::assertSame($gain, $response['subsonic-response']['jukeboxStatus']['gain']);
    }

    #[DataProvider('volumeProvider')]
    public function testSubsonicXmlGainIsAFractionOfTheVolume(int $volume, float $gain): void
    {
        [$album, $folder, $fields, $song] = $this->dependencies();

        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><subsonic-response/>');
        new Subsonic_Xml_Data($album, $folder, $song, $fields)->addJukeboxStatus($xml, $this->localplay($volume));

        self::assertSame($gain, (float) $xml->jukeboxStatus['gain']);
    }

    #[DataProvider('volumeProvider')]
    public function testXmlGainIsAFractionOfTheVolume(int $volume, float $gain): void
    {
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><subsonic-response/>');
        $this->xml()->addJukeboxStatus($xml, $this->localplay($volume));

        self::assertSame($gain, (float) $xml->jukeboxStatus['gain']);
    }

    /**
     * @return array{AlbumRepositoryInterface, FolderRepositoryInterface, OpenSubsonic_Fields, SongRepositoryInterface}
     */
    private function dependencies(): array
    {
        return [
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(FolderRepositoryInterface::class),
            new OpenSubsonic_Fields($this->mock(BookmarkRepositoryInterface::class), $this->mock(LabelRepositoryInterface::class)),
            $this->mock(SongRepositoryInterface::class),
        ];
    }

    private function json(): OpenSubsonic_Json_Data
    {
        return new OpenSubsonic_Json_Data(...$this->dependencies());
    }

    private function localplay(int $volume): LocalPlay
    {
        $localplay = $this->mock(LocalPlay::class);
        $localplay->allows('status')->andReturn(['track' => 1, 'state' => 'play', 'volume' => $volume]);

        return $localplay;
    }

    private function xml(): OpenSubsonic_Xml_Data
    {
        return new OpenSubsonic_Xml_Data(...$this->dependencies());
    }
}
