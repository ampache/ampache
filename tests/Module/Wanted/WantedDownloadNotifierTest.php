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

namespace Ampache\Module\Wanted;

use Ampache\Gui\Wanted\WantedPageUrlBuilderInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\User\Notification\UserNotifierInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\WantedDownloadStateEnum;
use Mockery\MockInterface;

class WantedDownloadNotifierTest extends MockeryTestCase
{
    private WantedDownloadNotifier $subject;
    private User&MockInterface $user;
    private UserNotifierInterface&MockInterface $userNotifier;

    public function testACleanDownloadLinksBackToTheWantedPageWithoutAWarning(): void
    {
        $this->userNotifier->expects('notify')->withArgs(
            fn(User $to, string $subject, string $body, string $preference): bool => $to === $this->user
                && $preference === 'wanted_notify'
                && str_contains($subject, 'Some Album')
                && str_contains($body, 'from slskd')
                && str_contains($body, 'show_missing&mbid=some-mbid')
                && !str_contains($body, 'Warning')
        );

        $this->subject->downloaded($this->user, 'slskd', $this->download(), ['flac'], true, true);
    }

    public function testAFailureGivesTheReasonAndTheLink(): void
    {
        $this->userNotifier->expects('notify')->withArgs(
            static fn(User $to, string $subject, string $body, string $preference): bool => str_contains($body, 'a reason') && str_contains($body, 'show_missing')
        );

        $this->subject->failed($this->user, 'slskd', $this->download(), 'a reason');
    }

    public function testAnAlbumTheScanDidNotFindStaysOnTheList(): void
    {
        $this->userNotifier->expects('notify')->withArgs(
            static fn(User $to, string $subject, string $body, string $preference): bool => str_contains($body, 'leaves your wanted list then')
        );

        $this->subject->downloaded($this->user, 'slskd', $this->download(), ['flac'], true, false);
    }

    public function testMixedFormatsAreCalledOut(): void
    {
        $this->userNotifier->expects('notify')->withArgs(
            static fn(User $to, string $subject, string $body, string $preference): bool => str_contains($body, 'Warning') && str_contains($body, 'FLAC, MP3')
        );

        $this->subject->downloaded($this->user, 'slskd', $this->download(), ['flac', 'mp3'], false, true);
    }

    public function testNotFoundOffersToTryAgain(): void
    {
        $this->userNotifier->expects('notify')->withArgs(
            static fn(User $to, string $subject, string $body, string $preference): bool => str_contains($body, 'show_missing') && str_contains($body, 'on slskd')
        );

        $this->subject->notFound($this->user, 'slskd', $this->download());
    }

    protected function setUp(): void
    {
        $this->user         = $this->mock(User::class);
        $this->userNotifier = $this->mock(UserNotifierInterface::class);

        $urls = $this->mock(WantedPageUrlBuilderInterface::class);
        $urls->allows('build')->with('some-mbid', 3)->andReturn('https://example.org/albums.php?action=show_missing&mbid=some-mbid&artist=3');

        $this->subject = new WantedDownloadNotifier($this->userNotifier, $urls);
    }

    /**
     * @return array{id: int, user: int, wanted: ?int, artist: ?int, artist_name: string, mbid: string, name: string, state: WantedDownloadStateEnum, peer: ?string, directory: ?string, files: list<array{filename: string, size: int, id: string}>, expected: int, format: ?string, detail: ?string, created: int, updated: int}
     */
    private function download(): array
    {
        return [
            'id' => 1,
            'user' => 7,
            'wanted' => 2,
            'artist' => 3,
            'artist_name' => 'Some Artist',
            'mbid' => 'some-mbid',
            'name' => 'Some Album',
            'state' => WantedDownloadStateEnum::COMPLETED,
            'peer' => null,
            'directory' => null,
            'files' => [],
            'expected' => 0,
            'format' => null,
            'detail' => null,
            'created' => 0,
            'updated' => 0,
        ];
    }
}
