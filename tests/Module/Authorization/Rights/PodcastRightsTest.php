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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Gui\Browse\ListRenderer\LiveStreamListRenderer;
use Ampache\Gui\Browse\ListRenderer\PodcastListRenderer;
use Ampache\Module\Api\Ajax\Handler\PodcastAjaxHandler;
use Ampache\Module\Api\Method\Api8\PodcastEpisodeUpdate8Method;
use Ampache\Module\Api\Method\LiveStreamCreateMethod;
use Ampache\Module\Api\Method\LiveStreamDeleteMethod;
use Ampache\Module\Api\Method\LiveStreamEditMethod;
use Ampache\Module\Api\Method\PodcastCreateMethod;
use Ampache\Module\Api\Method\PodcastDeleteMethod;
use Ampache\Module\Api\Method\PodcastEditMethod;
use Ampache\Module\Api\Method\PodcastEpisodeDeleteMethod;
use Ampache\Module\Api\Method\UpdatePodcastMethod;
use Ampache\Module\Api\Subsonic\Handler\InternetRadioHandler;
use Ampache\Module\Api\Subsonic\Handler\PodcastHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Podcast\ConfirmDeleteAction;
use Ampache\Module\Application\Podcast\CreateAction;
use Ampache\Module\Application\Podcast\ExportPodcastsAction;
use Ampache\Module\Application\Podcast\ImportPodcastsAction;
use Ampache\Module\Application\Podcast\UpdateFromFeedAction;
use Ampache\Module\Application\PodcastEpisode\ConfirmDeleteAction as EpisodeConfirmDeleteAction;
use Ampache\Module\Application\Radio\CreateAction as RadioCreateAction;
use Ampache\Module\Catalog\CatalogLoaderInterface;
use Ampache\Module\Podcast\Exchange\PodcastOpmlImporterInterface;
use Ampache\Module\Podcast\PodcastCreatorInterface;
use Ampache\Module\Podcast\PodcastDeleterInterface;
use Ampache\Module\Podcast\PodcastSyncerInterface;
use Ampache\Module\Podcast\PodcastUpdaterInterface;
use Ampache\Module\Util\DeletionUrlResolverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\LiveStreamRepositoryInterface;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\User;
use Ampache\Repository\PodcastEpisodeRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * The podcast and radio station rows of the rights matrix against the guards that decide them
 */
class PodcastRightsTest extends AbstractRightsProbeTestCase
{
    /** Whether the probe got as far as deleting or fetching */
    private bool $done = false;

    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::PODCAST;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            PodcastListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            LiveStreamListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'podcast.subscribe@subsonic',
            'podcast.radio_create@subsonic',
            'podcast.radio_delete@web',
            'podcast.sync_episode@subsonic',
        ];
    }

    #[Override]
    protected function probes(): array
    {
        $ui = $this->createStub(UiInterface::class);

        // the methods go on to ask for a parameter they were not given, or for an item the stubs do not hold
        return [
            'podcast.subscribe@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new CreateAction($this->config, $ui, $this->createStub(PodcastCreatorInterface::class), $requestParser)
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new ImportPodcastsAction(
                        $this->config,
                        $ui,
                        $requestParser,
                        $this->createStub(CatalogLoaderInterface::class),
                        $this->createStub(PodcastOpmlImporterInterface::class)
                    )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                )
            ),
            'podcast.subscribe@api' => fn(): bool => $this->callApi(new PodcastCreateMethod($this->config, $this->createStub(PodcastCreatorInterface::class), $this->privilegeChecker), []),
            'podcast.edit@web' => fn(): bool => $this->saveTheEditDialog('podcast_row', $this->createStub(Podcast::class)),
            'podcast.edit@api' => fn(): bool => $this->callApi(new PodcastEditMethod($this->config, $this->createStub(PodcastRepositoryInterface::class), $this->privilegeChecker), []),
            'podcast.sync@web' => $this->syncOnTheWeb(...),
            'podcast.sync_button@web' => $this->syncThroughAjax(...),
            'podcast.sync_episode@web' => $this->syncThroughAjax(...),
            'podcast.sync_episode@api' => fn(): bool => $this->callApi(
                new PodcastEpisodeUpdate8Method($this->config, $this->createStub(ModelFactoryInterface::class), $this->createStub(PodcastSyncerInterface::class), $this->privilegeChecker),
                []
            ),
            'podcast.sync@api' => fn(): bool => $this->callApi(
                new UpdatePodcastMethod($this->createStub(PodcastRepositoryInterface::class), $this->createStub(PodcastSyncerInterface::class), $this->privilegeChecker),
                []
            ),
            'podcast.delete@web' => fn(): bool => $this->reachesTheFormToken(
                fn(RequestParserInterface $requestParser): ?ResponseInterface => new ConfirmDeleteAction(
                    $requestParser,
                    $this->config,
                    $ui,
                    $this->createStub(PodcastRepositoryInterface::class),
                    $this->createStub(PodcastDeleterInterface::class),
                    $this->createStub(DeletionUrlResolverInterface::class)
                )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ),
            'podcast.delete@api' => fn(): bool => $this->callApi(
                new PodcastDeleteMethod($this->createStub(PodcastDeleterInterface::class), $this->config, $this->privilegeChecker, $this->createStub(PodcastRepositoryInterface::class)),
                []
            ),
            'podcast.sync@subsonic' => fn(): bool => $this->callSubsonic(
                fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createPodcastHandler($responseHandler)->refreshpodcasts([], $viewer)
            ),
            'podcast.delete@subsonic' => $this->deletePodcastThroughSubsonic(...),
            'podcast.delete_episode@web' => $this->deleteEpisodeOnTheWeb(...),
            'podcast.delete_episode@api' => fn(): bool => $this->callApi(new PodcastEpisodeDeleteMethod($this->config, $this->createStub(ModelFactoryInterface::class), $this->privilegeChecker), []),
            // no such episode: an allowed account is told so, anybody else that they may not
            'podcast.delete_episode@subsonic' => fn(): bool => $this->callSubsonic(
                fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createPodcastHandler($responseHandler)->deletepodcastepisode([], $viewer)
            ),
            'podcast.radio_create@web' => fn(): bool => $this->reachesTheFormToken(
                fn(RequestParserInterface $requestParser): ?ResponseInterface => new RadioCreateAction($this->config, $ui, $requestParser)
                    ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ),
            'podcast.radio_create@api' => fn(): bool => $this->callApi(new LiveStreamCreateMethod($this->privilegeChecker), []),
            'podcast.radio_edit@web' => fn(): bool => $this->saveTheEditDialog('live_stream_row', $this->createStub(Live_Stream::class)),
            'podcast.radio_edit@api' => fn(): bool => $this->callApi(new LiveStreamEditMethod($this->createStub(ModelFactoryInterface::class), $this->privilegeChecker), []),
            'podcast.radio_delete@api' => fn(): bool => $this->callApi(new LiveStreamDeleteMethod($this->createStub(LiveStreamRepositoryInterface::class), $this->privilegeChecker), []),
            // no such station: an allowed account is told so, anybody else that they may not
            'podcast.radio_edit@subsonic' => fn(): bool => $this->callSubsonic(
                fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new InternetRadioHandler(
                    $this->createStub(LiveStreamRepositoryInterface::class),
                    $responseHandler,
                    $this->createStub(Subsonic_Json_Data::class),
                    $this->createStub(Subsonic_Xml_Data::class)
                )->updateinternetradiostation(['homepageUrl' => ''], $viewer)
            ),
            'podcast.radio_delete@subsonic' => $this->deleteRadioThroughSubsonic(...),
            // the export goes on to read the catalogs of the account from the database
            'podcast.export@web' => fn(): bool => $this->isLetThrough(fn(): ?ResponseInterface => $this->build(ExportPodcastsAction::class)->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper()) ?? throw new AccessDeniedException()),
        ];
    }

    private function createPodcastHandler(
        SubsonicResponseHandlerInterface $responseHandler,
        ?PodcastDeleterInterface $deleter = null,
        ?PodcastRepositoryInterface $podcastRepository = null,
    ): PodcastHandler {
        return new PodcastHandler(
            $this->createStub(PodcastCreatorInterface::class),
            $deleter ?? $this->createStub(PodcastDeleterInterface::class),
            $podcastRepository ?? $this->createStub(PodcastRepositoryInterface::class),
            $this->createStub(PodcastSyncerInterface::class),
            $responseHandler,
            $this->createStub(Subsonic_Json_Data::class),
            $this->createStub(Subsonic_Xml_Data::class)
        );
    }

    /**
     * The episode stands for one nobody uploaded, as every episode is
     */
    private function deleteEpisodeOnTheWeb(): bool
    {
        $episode          = $this->createStub(Podcast_Episode::class);
        $episode->podcast = 1;

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createPodcastEpisode')->willReturn($episode);

        $requestParser = $this->validForm();

        $this->done = false;
        $deleter    = $this->createStub(PodcastDeleterInterface::class);
        $deleter->method('deleteEpisode')->willReturnCallback(function (): void {
            $this->done = true;
        });

        return $this->isLetThrough(
            fn(): ?ResponseInterface => new EpisodeConfirmDeleteAction(
                $requestParser,
                $this->config,
                $this->createStub(UiInterface::class),
                $modelFactory,
                $deleter,
                new NullLogger(),
                $this->createStub(DeletionUrlResolverInterface::class)
            )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ) && $this->done;
    }

    private function deletePodcastThroughSubsonic(): bool
    {
        $podcastRepository = $this->createStub(PodcastRepositoryInterface::class);
        $podcastRepository->method('findById')->willReturn($this->createStub(Podcast::class));

        $this->done = false;
        $deleter    = $this->createStub(PodcastDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback(function (): void {
            $this->done = true;
        });

        return $this->callSubsonic(
            fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createPodcastHandler($responseHandler, $deleter, $podcastRepository)
                ->deletepodcastchannel([], $viewer)
        ) && $this->done;
    }

    private function deleteRadioThroughSubsonic(): bool
    {
        $this->done = false;
        $repository = $this->createStub(LiveStreamRepositoryInterface::class);
        $repository->method('findById')->willReturn($this->createStub(Live_Stream::class));
        $repository->method('delete')->willReturnCallback(function (): void {
            $this->done = true;
        });

        return $this->callSubsonic(fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new InternetRadioHandler(
            $repository,
            $responseHandler,
            $this->createStub(Subsonic_Json_Data::class),
            $this->createStub(Subsonic_Xml_Data::class)
        )->deleteinternetradiostation([], $viewer)) && $this->done;
    }

    /**
     * An allowed account gets the page, here telling that the podcast does not exist
     */
    private function syncOnTheWeb(): bool
    {
        $this->done = false;
        $ui         = $this->createStub(UiInterface::class);
        $ui->method('showHeader')->willReturnCallback(function (): void {
            $this->done = true;
        });

        ob_start();
        try {
            return $this->isLetThrough(
                fn(): ?ResponseInterface => new UpdateFromFeedAction($this->config, $ui, $this->createStub(PodcastRepositoryInterface::class), $this->createStub(PodcastUpdaterInterface::class))
                    ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ) && $this->done;
        } finally {
            ob_end_clean();
        }
    }

    /**
     * An allowed account goes on to read which podcast or episode to fetch
     */
    private function syncThroughAjax(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $reached       = false;
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(static function () use (&$reached): string {
            $reached = true;

            return '';
        });

        new PodcastAjaxHandler(
            $requestParser,
            $this->createStub(PodcastSyncerInterface::class),
            $this->createStub(PodcastRepositoryInterface::class),
            $this->createStub(PodcastEpisodeRepositoryInterface::class),
            $this->privilegeChecker,
            new NullLogger()
        )->handle($this->viewer);

        return $reached;
    }
}
