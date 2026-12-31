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

namespace Ampache\Module\Api\Output;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Json4_Data;
use Ampache\Module\Api\Json5_Data;
use Ampache\Module\Api\Json6_Data;
use Ampache\Module\Api\Json8_Data;
use Ampache\Module\Api\Xml3_Data;
use Ampache\Module\Api\Xml4_Data;
use Ampache\Module\Api\Xml5_Data;
use Ampache\Module\Api\Xml6_Data;
use Ampache\Module\Api\Xml8_Data;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ApiChildRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class ApiOutputFactoryTest extends MockeryTestCase
{
    private ApiOutputFactory $subject;

    /**
     * @return array<string, array{0: int, 1: ?int}>
     */
    public static function errorVersionProvider(): array
    {
        return [
            'api8 reports the code' => [8, 4704],
            'api6 stays a 200' => [6, null],
            'api5 stays a 200' => [5, null],
        ];
    }

    public function testCreateJsonOutputReturnsInstance(): void
    {
        $this->assertInstanceOf(
            JsonOutput::class,
            $this->subject->createJsonOutput()
        );
    }

    public function testCreateXmlOutputReturnsInstance(): void
    {
        $this->assertInstanceOf(
            XmlOutput::class,
            $this->subject->createXmlOutput()
        );
    }

    #[DataProvider('errorVersionProvider')]
    #[RunInSeparateProcess]
    public function testOutputsRememberOnlyAnApi8Error(int $apiVersion, ?int $expected): void
    {
        foreach ([$this->subject->createJsonOutput(), $this->subject->createXmlOutput()] as $output) {
            static::assertNull($output->getErrorCode());

            $output->error($apiVersion, 4704, 'Not Found', 'song', 'filter');

            static::assertSame($expected, $output->getErrorCode());
        }
    }

    #[Override]
    protected function setUp(): void
    {
        // the formatters are final, so the factory gets real ones built from mocked repositories
        $this->subject = new ApiOutputFactory(
            json4Data: new Json4_Data(...$this->legacyRepositories()),
            json5Data: new Json5_Data(...$this->repositories()),
            json6Data: new Json6_Data(...$this->repositories()),
            json8Data: new Json8_Data(...$this->version8Repositories()),
            xml3Data: new Xml3_Data(...$this->version3Repositories()),
            xml4Data: new Xml4_Data(...$this->legacyRepositories()),
            xml5Data: new Xml5_Data(...$this->repositories()),
            xml6Data: new Xml6_Data(...$this->repositories()),
            xml8Data: new Xml8_Data(...$this->version8Repositories()),
        );
    }

    /**
     * The version 4 builders take a shorter list than the later ones
     *
     * @return array<int, mixed>
     */
    private function legacyRepositories(): array
    {
        return [
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
        ];
    }

    /**
     * Every formatter takes the same six repositories, so each one gets its own set of mocks
     *
     * @return array{
     *     AlbumRepositoryInterface,
     *     BookmarkRepositoryInterface,
     *     LabelRepositoryInterface,
     *     LicenseRepositoryInterface,
     *     PodcastRepositoryInterface,
     *     SongRepositoryInterface,
     * }
     */
    private function repositories(): array
    {
        return [
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(BookmarkRepositoryInterface::class),
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        ];
    }

    /**
     * The version 3 builder takes only two
     *
     * @return array<int, mixed>
     */
    private function version3Repositories(): array
    {
        return [
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
        ];
    }

    /**
     * The version 8 builders take the playlist folder repository the earlier ones have no use for
     *
     * @return array<int, mixed>
     */
    private function version8Repositories(): array
    {
        return [
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(BookmarkRepositoryInterface::class),
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PlaylistFolderRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        ];
    }
}
