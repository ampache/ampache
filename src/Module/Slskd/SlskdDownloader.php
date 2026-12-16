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

namespace Ampache\Module\Slskd;

use Ampache\Module\System\LegacyLogger;
use Ampache\Module\Wanted\WantedArtistNameResolverInterface;
use Ampache\Module\Wanted\WantedDownloadNotifierInterface;
use Ampache\Module\Wanted\WantedTrackCountResolverInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\WantedDownloadStateEnum;
use Ampache\Repository\UserRepositoryInterface;
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Closure;
use Override;
use Psr\Log\LoggerInterface;

/**
 * Follows each download from the wanted request to the last file, and only then takes the release off the wanted list
 *
 * @phpstan-import-type DownloadRow from WantedDownloadRepositoryInterface
 */
final readonly class SlskdDownloader implements SlskdDownloaderInterface
{
    /** A download not finished after this long is given up on, so a peer that went offline does not hold the list forever */
    /** The name the messages give for where the album was fetched from */
    private const string SOURCE = 'slskd';

    private const int TIMEOUT = 7 * 86400;

    public function __construct(
        private WantedDownloadRepositoryInterface $downloadRepository,
        private WantedRepositoryInterface $wantedRepository,
        private UserRepositoryInterface $userRepository,
        private SlskdConfigLoaderInterface $configLoader,
        private SlskdClientFactoryInterface $clientFactory,
        private SlskdFolderSelector $folderSelector,
        private WantedDownloadNotifierInterface $notifier,
        private WantedArtistNameResolverInterface $artistNames,
        private WantedTrackCountResolverInterface $trackCounts,
        private LoggerInterface $logger,
    ) {}

    #[Override]
    public function process(?Closure $progress = null, ?int $searchLimit = null): array
    {
        $summary = ['checked' => 0, 'completed' => 0, 'failed' => 0, 'not_found' => 0, 'deferred' => 0];
        $budget  = $searchLimit;

        // releases accepted before the plugin was enabled have no attempt yet
        $unrequested = $this->downloadRepository->findUnrequested();
        if ($unrequested !== [] && $progress instanceof Closure) {
            $progress(sprintf(nT_('Queuing %d accepted album that was never searched for', 'Queuing %d accepted albums that were never searched for', count($unrequested)), count($unrequested)));
        }

        foreach ($unrequested as $wanted) {
            $user = $this->userRepository->findById($wanted['user']);
            if ($user instanceof User && $this->configLoader->forUser($user) instanceof SlskdConfig) {
                $this->request($user, $wanted['id'], $wanted['mbid'], $wanted['artist'], $wanted['artist_name'], $wanted['name']);
            }
        }

        foreach ($this->downloadRepository->findActive() as $download) {
            $user   = $this->userRepository->findById($download['user']);
            $config = ($user instanceof User) ? $this->configLoader->forUser($user) : null;
            if (!$user instanceof User || !$config instanceof SlskdConfig) {
                continue;
            }

            // an album still to be searched waits for the next run once the searches for this one are used up
            if ($budget !== null && $budget <= 0 && $download['state'] === WantedDownloadStateEnum::PENDING) {
                ++$summary['deferred'];
                continue;
            }

            ++$summary['checked'];

            try {
                $outcome = $this->advance($user, $config, $download, $progress, $budget);
            } catch (SlskdException $slskdException) {
                // slskd being unreachable is not the download's fault, so it is tried again on the next run
                $this->logger->warning(
                    $slskdException->getMessage(),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
                continue;
            }

            match ($outcome) {
                WantedDownloadStateEnum::COMPLETED => ++$summary['completed'],
                WantedDownloadStateEnum::FAILED => ++$summary['failed'],
                WantedDownloadStateEnum::NOT_FOUND => ++$summary['not_found'],
                default => null,
            };

            if ($progress instanceof Closure && $download['state'] !== $outcome) {
                $progress(sprintf('%s - %s: %s', $download['artist_name'], $download['name'], $outcome->label()));
            }
        }

        return $summary;
    }

    #[Override]
    public function request(
        User $user,
        ?int $wantedId,
        string $musicbrainzId,
        ?int $artistId,
        string $artistName,
        string $name,
    ): bool {
        if ($musicbrainzId === '') {
            return false;
        }

        // adding it again while it is being fetched must not start a second copy
        if ($this->downloadRepository->hasActive($musicbrainzId, $user->getId())) {
            return true;
        }

        // a release the library already holds needs no download, unless an earlier download of it ended: then the user wants another
        if (
            !$this->downloadRepository->hasCompleted($musicbrainzId, $user->getId())
            && $this->wantedRepository->isInLibrary($musicbrainzId, $artistId, $name)
        ) {
            $this->wantedRepository->ignore($musicbrainzId);

            return true;
        }

        $this->downloadRepository->create($user->getId(), $wantedId, $artistId, $artistName, $musicbrainzId, $name);

        return true;
    }

    /**
     * @param DownloadRow $download
     */
    private function advance(User $user, SlskdConfig $config, array $download, ?Closure $progress = null, ?int &$budget = null): WantedDownloadStateEnum
    {
        // only a download slskd was asked for can run out of time, an album still waiting for its search has done nothing yet
        if ($download['state'] === WantedDownloadStateEnum::DOWNLOADING && time() - $download['updated'] > self::TIMEOUT) {
            return $this->fail($user, $download, T_('It did not finish within a week, so it was given up on.'));
        }

        // an album a catalog scan added since the attempt began finishes it the same as slskd would
        if ($this->wantedRepository->isInLibrary($download['mbid'], $download['artist'], $download['name'], $download['created'])) {
            return $this->finish($user, $download);
        }

        // a release stored without its artist is searched for under the artist's name, found again here
        if ($download['state'] === WantedDownloadStateEnum::PENDING && trim($download['artist_name']) === '') {
            $name = $this->artistNames->resolve($download);
            if ($name !== null) {
                $download['artist_name'] = $name;
                $this->downloadRepository->setArtistName($download['id'], $name);
            }
        }

        $client = $this->clientFactory->create($config);

        return ($download['state'] === WantedDownloadStateEnum::PENDING)
            ? $this->start($user, $client, $config, $download, $progress, $budget)
            : $this->follow($user, $client, $download);
    }

    /**
     * @param DownloadRow $download
     */
    private function fail(User $user, array $download, string $reason): WantedDownloadStateEnum
    {
        $this->downloadRepository->setState($download['id'], WantedDownloadStateEnum::FAILED, $reason);
        $this->notifier->failed($user, self::SOURCE, $download, $reason);

        return WantedDownloadStateEnum::FAILED;
    }

    /**
     * @param DownloadRow $download
     */
    private function finish(User $user, array $download): WantedDownloadStateEnum
    {
        $names      = array_column($download['files'], 'filename');
        $extensions = DownloadFormat::extensions($names);
        // files that came by other means were never listed, so there is nothing to warn about
        $clean = $names === [] || DownloadFormat::isClean($names);

        // the album leaves the wanted list once the regular catalog scan has added it, which the next clean takes care of
        $inLibrary = $this->wantedRepository->isInLibrary($download['mbid'], $download['artist'], $download['name']);
        if ($inLibrary) {
            $this->wantedRepository->deleteByMusicbrainzId($download['mbid'], $user);
        }

        $this->downloadRepository->setState($download['id'], WantedDownloadStateEnum::COMPLETED, null, DownloadFormat::format($names));
        $this->notifier->downloaded($user, self::SOURCE, $download, $extensions, $clean, $inLibrary);

        return WantedDownloadStateEnum::COMPLETED;
    }

    /**
     * @param DownloadRow $download
     */
    private function follow(User $user, SlskdClientInterface $client, array $download): WantedDownloadStateEnum
    {
        // only the transfers this attempt queued count, so files left by an earlier attempt can never complete it
        $transfers = [];
        foreach ($client->downloads((string) $download['peer']) as $transfer) {
            $transfers[$transfer['id']] = $transfer['state'];
        }

        $succeeded = 0;
        foreach ($download['files'] as $file) {
            $state = $transfers[$file['id']] ?? null;
            if ($state === null) {
                continue;
            }

            if (str_contains($state, 'Succeeded')) {
                ++$succeeded;
            } elseif (str_starts_with($state, 'Completed')) {
                return $this->fail($user, $download, sprintf(T_('A file did not download (%s).'), $state));
            }
        }

        if ($download['expected'] === 0 || $succeeded < $download['expected']) {
            return WantedDownloadStateEnum::DOWNLOADING;
        }

        return $this->finish($user, $download);
    }

    /**
     * @param DownloadRow $download
     */
    private function start(User $user, SlskdClientInterface $client, SlskdConfig $config, array $download, ?Closure $progress = null, ?int &$budget = null): WantedDownloadStateEnum
    {
        $folder   = null;
        $tried    = [];
        $found    = '';
        $searches = SearchTerms::variants($download['artist_name'], $download['name']);
        $tracks   = $this->trackCounts->forRelease($download['mbid']);

        // a single, an EP and an album look alike without the release's track count, so the search waits until MusicBrainz gives it
        if ($tracks === null) {
            $detail = T_('Waiting for MusicBrainz to give the number of tracks');
            if ($progress instanceof Closure) {
                $progress(sprintf('%s - %s: %s', $download['artist_name'], $download['name'], $detail));
            }

            if ($download['detail'] !== $detail) {
                $this->downloadRepository->setState($download['id'], WantedDownloadStateEnum::PENDING, $detail);
            }

            return WantedDownloadStateEnum::PENDING;
        }

        foreach ($searches as $search) {
            if ($progress instanceof Closure) {
                $progress(sprintf(T_('Searching for "%s"'), $search['text']));
            }

            $responses = $client->search($search['text']);
            if ($budget !== null) {
                --$budget;
            }

            $folder    = $this->folderSelector->select($responses, $search['album'], $config->preferFlac, $download['artist_name'], $tracks);
            $why       = $this->folderSelector->explain($responses, $search['album'], $download['artist_name'], $tracks);
            $tried[]   = sprintf('"%s": %s', $search['text'], $why);
            $this->logger->info(
                sprintf('slskd search "%s" for wanted %d: %s', $search['text'], $download['id'], $why),
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );
            if ($progress instanceof Closure) {
                $progress('  ' . $why);
            }

            if ($folder !== null) {
                $found = sprintf(T_('Found by "%1$s": %2$s from %3$s, %4$s'), $search['text'], $folder['directory'], $folder['username'], $folder['note']);
                break;
            }
        }

        if ($folder === null) {
            $download['detail'] = sprintf(T_('Searched %s'), implode(' / ', $tried));
            $this->downloadRepository->setState($download['id'], WantedDownloadStateEnum::NOT_FOUND, $download['detail']);
            $this->notifier->notFound($user, self::SOURCE, $download);

            return WantedDownloadStateEnum::NOT_FOUND;
        }

        $queued = $client->enqueue($folder['username'], $folder['files']);

        // a missing track makes an incomplete album, so one refused file ends the attempt
        if (count($queued) !== count($folder['files'])) {
            return $this->fail($user, $download, T_('Soulseek refused some of the files, so the album would be incomplete.'));
        }

        $this->downloadRepository->markDownloading($download['id'], $folder['username'], $folder['directory'], $queued);
        $this->downloadRepository->setState($download['id'], WantedDownloadStateEnum::DOWNLOADING, $found);

        return WantedDownloadStateEnum::DOWNLOADING;
    }
}
