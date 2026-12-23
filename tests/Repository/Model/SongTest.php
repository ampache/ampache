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

namespace Ampache\Repository\Model;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Song\Tag\SongTagWriterInterface;
use Ampache\Repository\SongRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;

class SongTest extends MockeryTestCase
{
    /**
     * @return list<array{string, string}>
     */
    public static function customPlayArgProvider(): array
    {
        return [
            ['/music/Björk - Jóga [2019].flac', '/music/Björk - Jóga [2019].flac'],
            ['ogg;id;', 'oggid'],
            ['Grapevine"; id; #', 'Grapevine id '],
            ['/music/`id`.mp3', '/music/id.mp3'],
            ['/music/$(id).mp3', '/music/id.mp3'],
            ["Grapevine\nid", 'Grapevineid'],
            ['back\\slash', 'backslash'],
        ];
    }

    /**
     * @return list<array{string, string}>
     */
    public static function customPlayMetadataArgProvider(): array
    {
        return [
            ['The Beatles', 'TheBeatles'],
            ['-oProxyCommand=evil more words', 'oProxyCommand=evilmorewords'],
            ['---flag', 'flag'],
            ['Grapevine"; id; #', 'Grapevineid'],
        ];
    }

    /**
     * A genre a user set by hand maps a second time, and a file can name the same genre twice, so the two lists held the
     * same set of genres while the scan reported a difference on every pass
     *
     * @return list<array{list<string>, list<string>}>
     */
    public static function duplicateTagProvider(): array
    {
        return [
            'file repeats a genre' => [
                ['EBM', 'Electro', 'Electronic', 'Industrial'],
                ['EBM', 'Electro', 'Electronic', 'Industrial', 'Industrial'],
            ],
            'file repeats a genre in another case' => [
                ['EBM', 'Electro', 'Electronic', 'Industrial'],
                ['EBM', 'Electro', 'Electronic', 'Industrial', 'industrial'],
            ],
            'a user mapped a genre the file also carries' => [
                ['EBM', 'Electro', 'Electronic', 'Industrial', 'Industrial'],
                ['EBM', 'Electro', 'Electronic', 'Industrial'],
            ],
        ];
    }

    /**
     * @return iterable<string, array{int, ?string, ?LyricsSourceEnum}>
     */
    public static function lyricsSourceProvider(): iterable
    {
        yield 'read from the file' => [4495101, 'file', LyricsSourceEnum::FILE];
        yield 'found by a plugin' => [4495102, 'plugin', LyricsSourceEnum::PLUGIN];
        yield 'set by a user' => [4495103, 'user', LyricsSourceEnum::USER];
        yield 'no lyrics' => [4495104, null, null];
        yield 'a value the enum does not know' => [4495105, 'bogus', null];
    }

    // playlists and collections hide a disabled song from anyone below a manager
    public function testADisabledSongIsVisibleOnlyToAManager(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn(7);

        foreach ([true, false] as $isManager) {
            $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
            $privilegeChecker->shouldReceive('check')
                ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER, 7)
                ->once()
                ->andReturn($isManager);
            $dic = $this->mock(ContainerInterface::class);
            $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
            $GLOBALS['dic'] = $dic;

            $song          = new Song();
            $song->enabled = false;

            self::assertSame($isManager, $song->isVisible($viewer));
        }

        $song          = new Song();
        $song->enabled = false;
        self::assertFalse($song->isVisible(null));
    }

    // without a login, the session user carries default_auth_level, which a rebuilt user -1 would not
    public function testADisabledSongIsVisibleWithoutALoginWhenEveryoneIsAManager(): void
    {
        $viewer = $this->createMock(User::class);
        $viewer->method('getId')->willReturn(-1);

        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER, null)
            ->once()
            ->andReturnTrue();
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        $GLOBALS['dic'] = $dic;

        $song          = new Song();
        $song->enabled = false;

        self::assertTrue($song->isVisible($viewer));
    }

    /**
     * A player asks for bpm first, and that read must not be mistaken for the whole row afterwards
     */
    public function testAPartialReadDoesNotBlockTheWholeRowLater(): void
    {
        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('getPartialDataRow')
            ->with(4495002)
            ->once()
            ->andReturn(['bpm' => 120]);
        $songRepository->shouldReceive('getDataRow')
            ->with(4495002)
            ->once()
            ->andReturn(['lyrics' => 'Hey Joe']);

        $song = $this->songWithRepository(4495002, $songRepository);
        $song->fill_ext_info(Song::PARTIAL_FILTER);

        self::assertSame(['text' => 'Hey Joe'], $song->get_lyrics(true));
    }

    public function testCompareSongInformationClearsFileLyricsTheFileNoLongerHas(): void
    {
        $song                = new Song();
        $song->title         = 'Grapevine';
        $song->lyrics        = 'From the tag';
        $song->lyrics_source = LyricsSourceEnum::FILE;

        $new_song        = new Song();
        $new_song->title = 'Grapevine';

        self::assertTrue(Song::compare_song_information($song, $new_song)['change']);
    }

    /**
     * @param list<string> $tags
     * @param list<string> $new_tags
     */
    #[DataProvider('duplicateTagProvider')]
    public function testCompareSongInformationIgnoresRepeatedTags(array $tags, array $new_tags): void
    {
        $song        = new Song();
        $song->title = 'Grapevine';
        $song->time  = 195;
        $song->tags  = $this->tagRows($tags);

        $new_song        = new Song();
        $new_song->title = 'Grapevine';
        $new_song->time  = 195;
        $new_song->tags  = $this->tagRows($new_tags);

        $result = Song::compare_song_information($song, $new_song);

        $this->assertFalse($result['change']);
        $this->assertSame([], $result['element']);
    }

    /** A genre stored in another case sorted elsewhere in the list, so every scan reported a change (#4166) */
    public function testCompareSongInformationIgnoresTheCaseOfAGenre(): void
    {
        $song        = new Song();
        $song->title = 'Grapevine';
        $song->time  = 195;
        $song->tags  = $this->tagRows(['Rock', 'Smooth Jazz', 'Soft Rock', 'jazz']);

        $new_song        = new Song();
        $new_song->title = 'Grapevine';
        $new_song->time  = 195;
        $new_song->tags  = $this->tagRows(['Jazz', 'Rock', 'Smooth Jazz', 'Soft Rock']);

        $result = Song::compare_song_information($song, $new_song);

        $this->assertFalse($result['change']);
        $this->assertSame([], $result['element']);
    }

    public function testCompareSongInformationIgnoresTheFileForUserSetLyrics(): void
    {
        $song                = new Song();
        $song->title         = 'Grapevine';
        $song->lyrics        = 'Typed by hand';
        $song->lyrics_source = LyricsSourceEnum::USER;

        $new_song         = new Song();
        $new_song->title  = 'Grapevine';
        $new_song->lyrics = 'From the tag';

        self::assertFalse(Song::compare_song_information($song, $new_song)['change']);
    }

    public function testCompareSongInformationIgnoresWhitespaceOnlyStringChanges(): void
    {
        $song          = new Song();
        $song->title   = ' Grapevine ';
        $song->comment = "a  padded\tcomment";
        $song->time    = 195;

        $new_song          = new Song();
        $new_song->title   = 'Grapevine';
        $new_song->comment = 'a padded comment';
        $new_song->time    = 195;

        $result = Song::compare_song_information($song, $new_song);

        $this->assertFalse($result['change']);
        $this->assertSame([], $result['element']);
    }

    public function testCompareSongInformationKeepsAPluginResultWhenTheFileHasNone(): void
    {
        $song                = new Song();
        $song->title         = 'Grapevine';
        $song->lyrics        = 'From a plugin';
        $song->lyrics_source = LyricsSourceEnum::PLUGIN;

        $new_song        = new Song();
        $new_song->title = 'Grapevine';

        self::assertFalse(Song::compare_song_information($song, $new_song)['change']);
    }

    public function testCompareSongInformationLetsTheFileReplaceAPluginResult(): void
    {
        $song                = new Song();
        $song->title         = 'Grapevine';
        $song->lyrics        = 'From a plugin';
        $song->lyrics_source = LyricsSourceEnum::PLUGIN;

        $new_song         = new Song();
        $new_song->title  = 'Grapevine';
        $new_song->lyrics = 'From the tag';

        $result = Song::compare_song_information($song, $new_song);

        self::assertTrue($result['change']);
        self::assertArrayHasKey('lyrics', $result['element']);
    }

    /**
     * `time` used to be compared as a string, so update_from_tags died on the first song whose length changed with
     * _clean_string_field_value(): Argument #1 ($value) must be of type ?string, int given
     */
    public function testCompareSongInformationReportsNumericFieldChange(): void
    {
        $song        = new Song();
        $song->title = 'I Heard It Through the Grapevine';
        $song->time  = 195;

        $new_song        = new Song();
        $new_song->title = 'I Heard It Through the Grapevine';
        $new_song->time  = 201;

        $result = Song::compare_song_information($song, $new_song);

        $this->assertTrue($result['change']);
        $this->assertSame(['time' => 'OLD:195 --> 201'], $result['element']);
    }

    public function testCompareSongInformationReportsStringFieldChange(): void
    {
        $song        = new Song();
        $song->title = 'Grapevine';
        $song->time  = 195;

        $new_song        = new Song();
        $new_song->title = 'I Heard It Through the Grapevine';
        $new_song->time  = 195;

        $result = Song::compare_song_information($song, $new_song);

        $this->assertTrue($result['change']);
        $this->assertSame(['title' => 'OLD: Grapevine --> I Heard It Through the Grapevine'], $result['element']);
    }

    public function testCompareSongInformationReportsTagChange(): void
    {
        $song        = new Song();
        $song->title = 'Grapevine';
        $song->time  = 195;
        $song->tags  = $this->tagRows(['EBM', 'Electro']);

        $new_song        = new Song();
        $new_song->title = 'Grapevine';
        $new_song->time  = 195;
        $new_song->tags  = $this->tagRows(['EBM', 'Electro', 'Industrial']);

        $result = Song::compare_song_information($song, $new_song);

        $this->assertTrue($result['change']);
        $this->assertSame(['tags' => 'OLD: EBM Electro --> EBM Electro Industrial'], $result['element']);
    }

    public function testGetDeletedIncludesUpdateTime(): void
    {
        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('getDeletedRows')->andReturn([
            [
                'id' => 123,
                'addition_time' => 1000,
                'delete_time' => 2000,
                'title' => 'Some Title',
                'file' => '/music/some.flac',
                'catalog' => 1,
                'total_count' => 5,
                'total_skip' => 1,
                'update_time' => 1500,
                'album' => 42,
                'artist' => 7,
            ],
        ]);

        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(SongRepositoryInterface::class)->andReturn($songRepository);
        $GLOBALS['dic'] = $dic;

        $deleted = Song::get_deleted();

        self::assertCount(1, $deleted);
        // every output formatter gates the row on `isset($row['update_time'])`; a missing key drops it silently
        self::assertSame(1500, $deleted[0]['update_time']);
    }

    public function testIsCodecNameRejectsAnythingButABareWord(): void
    {
        $method = new ReflectionMethod(Song::class, '_is_codec_name');

        $this->assertTrue($method->invoke(null, 'ogg'));
        $this->assertTrue($method->invoke(null, 'pcm_s16le'));
        $this->assertFalse($method->invoke(null, 'ogg;id;'));
        $this->assertFalse($method->invoke(null, 'ogg id'));
        $this->assertFalse($method->invoke(null, ''));
    }

    // the song page and a shared link refuse alike: outside the viewer's catalogs, or withdrawn
    public function testIsShownToNeedsTheViewersCatalogAndAnEnabledSong(): void
    {
        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')->andReturnFalse();
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        $GLOBALS['dic'] = $dic;

        $viewer           = $this->createMock(User::class);
        $viewer->catalogs = ['music' => [3]];

        $song          = new Song();
        $song->catalog = 3;

        self::assertTrue($song->isShownTo($viewer));

        $song->enabled = false;
        self::assertFalse($song->isShownTo($viewer));

        $song->enabled = true;
        $song->catalog = 9;
        self::assertFalse($song->isShownTo($viewer));
    }

    /**
     * The partial row carries the replaygain scalars and bpm, and no lyrics column at all: a read routed there
     * answers nothing, which reads exactly like a song that has no lyrics.
     */
    public function testLyricsComeFromTheWholeRowNotThePartialOne(): void
    {
        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('getDataRow')
            ->with(4495001)
            ->once()
            ->andReturn(['lyrics' => '[00:09.12] Hey Joe']);
        $songRepository->shouldNotReceive('getPartialDataRow');

        $song     = $this->songWithRepository(4495001, $songRepository);
        $lyrics   = $song->get_lyrics(true);

        self::assertSame(['text' => '[00:09.12] Hey Joe'], $lyrics);
    }

    /** A lan user with transcoding set to always got a flac url for an mp3 stream (#3596) */
    public function testPlayUrlKeepsTheTranscodeForALanUserWhenTranscodingIsAlways(): void
    {
        $config = [
            'cache_target' => '',
            'downsample_remote' => true,
            'encode_player_api_target' => null,
            'encode_target' => 'mp3',
            'encode_target_flac' => null,
            'require_session' => false,
            'stream_beautiful_url' => false,
            'transcode' => 'always',
            'use_auth' => false,
            'web_path' => 'http://ampache.test',
        ];
        $previous = [];
        foreach ($config as $key => $value) {
            $previous[$key] = AmpConfig::get($key);
            AmpConfig::set($key, $value, true);
        }

        unset($GLOBALS['transcode']);

        $networkChecker = $this->mock(NetworkCheckerInterface::class);
        $networkChecker->shouldReceive('check')
            ->with(AccessTypeEnum::NETWORK, -1, AccessLevelEnum::DEFAULT)
            ->andReturnTrue();

        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(NetworkCheckerInterface::class)->andReturn($networkChecker);
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn($this->mock(LoggerInterface::class)->shouldIgnoreMissing());
        $GLOBALS['dic'] = $dic;

        $song          = new Song();
        $song->id      = 3596;
        $song->title   = 'Grapevine';
        $song->type    = 'flac';
        $song->bitrate = 900000;
        new ReflectionProperty(Song::class, 'artist_full_name')->setValue($song, 'Artist');

        try {
            $url = $song->play_url('', 'api');
        } finally {
            foreach ($previous as $key => $value) {
                AmpConfig::set($key, $value, true);
            }

            unset($GLOBALS['transcode']);
        }

        self::assertStringContainsString('&transcode_to=mp3', $url);
        self::assertStringEndsWith('.mp3', $url);
    }

    public function testRunCustomPlayActionIgnoresAnIndexOutsideTheActionList(): void
    {
        $song = new Song();

        $this->assertSame([], $song->run_custom_play_action(-1));
        $this->assertSame([], $song->run_custom_play_action(0));
        $this->assertSame([], $song->run_custom_play_action(1));
    }

    #[DataProvider('customPlayArgProvider')]
    public function testScrubCustomPlayArgDropsShellMetacharacters(string $value, string $expected): void
    {
        $method = new ReflectionMethod(Song::class, '_scrub_custom_play_arg');

        $this->assertSame($expected, $method->invoke(null, $value));
    }

    /**
     * Title/artist/album are a tag a user sets, so a leading hyphen or embedded space must not survive into an
     * admin's quoteless custom-play-action command, where either would be read as a new flag or argument.
     */
    #[DataProvider('customPlayMetadataArgProvider')]
    public function testScrubCustomPlayMetadataArgDropsWhitespaceAndLeadingHyphens(string $value, string $expected): void
    {
        $method = new ReflectionMethod(Song::class, '_scrub_custom_play_metadata_arg');

        $this->assertSame($expected, $method->invoke(null, $value));
    }

    /**
     * The narrow read is the point of PARTIAL_FILTER, so it has to stay narrow
     */
    public function testThePartialFilterStillTakesTheNarrowRead(): void
    {
        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('getPartialDataRow')
            ->with(4495003)
            ->once()
            ->andReturn(['bpm' => 120]);
        $songRepository->shouldNotReceive('getDataRow');

        $song = $this->songWithRepository(4495003, $songRepository);
        $song->fill_ext_info(Song::PARTIAL_FILTER);

        self::assertSame(120.0, $song->bpm);
    }

    /**
     * The player's has-lyrics flag comes from the partial read, which never loads the lyrics themselves.
     */
    public function testThePartialReadCarriesTheLyricsSource(): void
    {
        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('getPartialDataRow')
            ->with(4495106)
            ->once()
            ->andReturn(['lyrics_source' => 'file', 'bpm' => 120]);

        $song = $this->songWithRepository(4495106, $songRepository);
        $song->fill_ext_info(Song::PARTIAL_FILTER);

        self::assertSame(LyricsSourceEnum::FILE, $song->lyrics_source);
        self::assertNull($song->lyrics);
    }

    /**
     * The stored `lyrics_source` must reach the song as its enum, or the rescan and the player misread who set the lyrics.
     */
    #[DataProvider('lyricsSourceProvider')]
    public function testTheStoredLyricsSourceReachesTheSong(int $songId, ?string $stored, ?LyricsSourceEnum $expected): void
    {
        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('getDataRow')
            ->with($songId)
            ->once()
            ->andReturn(['lyrics' => ($stored === null) ? null : 'Some lyrics', 'lyrics_source' => $stored]);

        $song = $this->songWithRepository($songId, $songRepository);
        $song->fill_ext_info();

        self::assertSame($expected, $song->lyrics_source);
    }

    public function testUpdateClearsBlankLyricsToNullWithoutWritingTags(): void
    {
        $song         = new Song();
        $song->id     = 123;
        $song->lyrics = 'Old lyrics';

        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('setLyrics')->once()->with(123, null, LyricsSourceEnum::USER)->andReturnTrue();
        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')->andReturnTrue();
        $songTagWriter = $this->mock(SongTagWriterInterface::class);
        $songTagWriter->shouldNotReceive('write');
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(SongRepositoryInterface::class)->andReturn($songRepository);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        $dic->shouldReceive('get')->with(SongTagWriterInterface::class)->andReturn($songTagWriter);
        $GLOBALS['dic'] = $dic;

        $song->update(['lyrics' => "  \r\n"]);

        self::assertNull($song->lyrics);
    }

    public function testUpdateDoesNotWriteTagsForANonTagField(): void
    {
        $song          = new Song();
        $song->id      = 123;
        $song->bitrate = 128000;

        $this->mockUpdateDependencies()->shouldNotReceive('write');

        $song->update(['bitrate' => 320000]);
    }

    public function testUpdateEnabledNeverConsultsTheOwnerToLowerTheLevel(): void
    {
        $owner     = $this->mock(User::class);
        $owner->id = 42;

        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        // the owner path would ask at USER, which this instance grants; the field itself asks at MANAGER
        $privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER, null)
            ->andReturnTrue();
        $privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER, null)
            ->andReturnFalse();

        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('findOwnerId')->andReturn(42);
        // the tell that the exemption is gone: the write never happens even though the caller owns the song
        $songRepository->shouldNotReceive('setField');

        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        $dic->shouldReceive('get')->with(SongRepositoryInterface::class)->andReturn($songRepository);

        $GLOBALS['dic']  = $dic;
        $GLOBALS['user'] = $owner;

        Song::update_enabled(true, 666);

        unset($GLOBALS['user']);
    }

    public function testUpdateIgnoresLyricsThatDifferOnlyInLineEndings(): void
    {
        $song         = new Song();
        $song->id     = 123;
        $song->lyrics = "Line one\nLine two";

        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldNotReceive('setDataField');
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(SongRepositoryInterface::class)->andReturn($songRepository);
        $GLOBALS['dic'] = $dic;

        $song->update(['lyrics' => "Line one\r\nLine two"]);

        self::assertSame("Line one\nLine two", $song->lyrics);
    }

    public function testUpdateSkipsTheTagWriteWhenNothingActuallyChanged(): void
    {
        $song        = new Song();
        $song->id    = 123;
        $song->title = 'Same Title';

        $this->mockUpdateDependencies()->shouldNotReceive('write');

        $newId = $song->update(['title' => 'Same Title']);

        self::assertSame(123, $newId);
    }

    public function testUpdateWritesTagsWhenATagRelevantFieldChanges(): void
    {
        $song        = new Song();
        $song->id    = 123;
        $song->title = 'Old Title';

        $songTagWriter = $this->mockUpdateDependencies();
        $songTagWriter->shouldReceive('write')->once()->with($song);

        $song->update(['title' => 'New Title']);
    }

    /**
     * Wires the dic a Song::update() call reaches through: a permissive repository and privilege checker,
     * plus a SongTagWriterInterface mock the caller sets its own write()/write-never expectation on.
     */
    private function mockUpdateDependencies(): mixed
    {
        $songRepository = $this->mock(SongRepositoryInterface::class);
        $songRepository->shouldReceive('setField')->andReturn(true);
        $songRepository->shouldReceive('setDataField')->andReturn(true);

        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')->andReturnTrue();

        $songTagWriter = $this->mock(SongTagWriterInterface::class);

        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(SongRepositoryInterface::class)->andReturn($songRepository);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        $dic->shouldReceive('get')->with(SongTagWriterInterface::class)->andReturn($songTagWriter);
        $GLOBALS['dic'] = $dic;

        return $songTagWriter;
    }

    /**
     * A song that exists as far as the model is concerned, reading through the given repository
     */
    private function songWithRepository(int $songId, mixed $songRepository): Song
    {
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(SongRepositoryInterface::class)->andReturn($songRepository);
        $GLOBALS['dic'] = $dic;

        $song     = new Song();
        $song->id = $songId;

        return $song;
    }

    /**
     * @param list<string> $names
     * @return list<array{id: int, name: string, is_hidden: int, count: int}>
     */
    private function tagRows(array $names): array
    {
        $rows = [];
        foreach ($names as $index => $name) {
            $rows[] = [
                'id' => $index + 1,
                'name' => $name,
                'is_hidden' => 0,
                'count' => 0,
            ];
        }

        return $rows;
    }
}
