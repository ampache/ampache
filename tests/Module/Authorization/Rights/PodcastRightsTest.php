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
use Ampache\Module\Api\Method\Api4\PodcastCreate4Method;
use Ampache\Module\Api\Method\Api4\PodcastDelete4Method;
use Ampache\Module\Api\Method\Api4\PodcastEdit4Method;
use Ampache\Module\Api\Method\Api4\PodcastEpisodeDelete4Method;
use Ampache\Module\Api\Method\Api4\UpdatePodcast4Method;
use Ampache\Module\Api\Method\Api8\PodcastEpisodeUpdate8Method;
use Ampache\Module\Api\Method\LiveStreamCreateMethod;
use Ampache\Module\Api\Method\LiveStreamDeleteMethod;
use Ampache\Module\Api\Method\LiveStreamEditMethod;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Method\PodcastCreateMethod;
use Ampache\Module\Api\Method\PodcastDeleteMethod;
use Ampache\Module\Api\Method\PodcastEditMethod;
use Ampache\Module\Api\Method\PodcastEpisodeDeleteMethod;
use Ampache\Module\Api\Method\UpdatePodcastMethod;
use Ampache\Module\Api\OpenSubsonic\Handler\InternetRadioHandler as OpenSubsonicInternetRadioHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\PodcastHandler as OpenSubsonicPodcastHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\Subsonic\Handler\InternetRadioHandler;
use Ampache\Module\Api\Subsonic\Handler\PodcastHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Podcast\ConfirmDeleteAction;
use Ampache\Module\Application\Podcast\CreateAction;
use Ampache\Module\Application\Podcast\DeleteAction as PodcastDeleteAction;
use Ampache\Module\Application\Podcast\ExportPodcastsAction;
use Ampache\Module\Application\Podcast\ImportPodcastsAction;
use Ampache\Module\Application\Podcast\ShowAction as PodcastShowAction;
use Ampache\Module\Application\Podcast\ShowCreateAction as PodcastShowCreateAction;
use Ampache\Module\Application\Podcast\ShowImportPodcastsAction;
use Ampache\Module\Application\Podcast\UpdateFromFeedAction;
use Ampache\Module\Application\PodcastEpisode\ConfirmDeleteAction as EpisodeConfirmDeleteAction;
use Ampache\Module\Application\Radio\CreateAction as RadioCreateAction;
use Ampache\Module\Application\Radio\ShowCreateAction as RadioShowCreateAction;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\CatalogLoaderInterface;
use Ampache\Module\Database\database_object;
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
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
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
    protected function interfaceProbes(): array
    {
        return [
            // the page of a podcast offers its edit dialog to who may manage it
            'podcast.edit@web ' . PodcastShowAction::class . '::run' => fn(): bool => $this->podcastPageOffers(
                static fn(array $answers): bool => ($answers[AccessLevelEnum::MANAGER->value] ?? false) || ($answers[AccessLevelEnum::CONTENT_MANAGER->value] ?? false)
            ),
            // and to delete it to who may
            'podcast.delete@web ' . PodcastShowAction::class . '::run' => fn(): bool => $this->podcastPageOffers(
                static fn(array $answers): bool => $answers[AccessLevelEnum::MANAGER->value] ?? false
            ),
        ];
    }

    #[Override]
    protected function probes(): array
    {
        $ui = $this->createStub(UiInterface::class);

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
                ),
                fn(): bool => $this->opensThePage(PodcastShowCreateAction::class),
                fn(): bool => $this->opensThePage(ShowImportPodcastsAction::class)
            ),
            'podcast.subscribe@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->subscribeThroughApi(
                    fn(PodcastCreatorInterface $creator): MethodInterface => new PodcastCreateMethod($this->config, $creator, $this->privilegeChecker)
                ),
                fn(): bool => $this->subscribeThroughApi(
                    fn(PodcastCreatorInterface $creator): MethodInterface => new PodcastCreate4Method($creator, new Psr17Factory())
                )
            ),
            'podcast.edit@web' => fn(): bool => $this->saveTheEditDialog('podcast_row', $this->createStub(Podcast::class)),
            'podcast.edit@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->editPodcastThroughApi(
                    fn(PodcastRepositoryInterface $repository): MethodInterface => new PodcastEditMethod($this->config, $repository, $this->privilegeChecker)
                ),
                fn(): bool => $this->editPodcastThroughApi(
                    fn(PodcastRepositoryInterface $repository): MethodInterface => new PodcastEdit4Method($repository)
                )
            ),
            'podcast.sync@web' => $this->syncOnTheWeb(...),
            'podcast.sync_button@web' => $this->syncThroughAjax(...),
            'podcast.sync_episode@web' => $this->syncThroughAjax(...),
            'podcast.sync_episode@api' => $this->syncEpisodeThroughApi(...),
            'podcast.sync@api' => fn(): bool => $this->agreeing(
                $this->syncPodcastThroughApi(...),
                $this->syncPodcastThroughApi4(...)
            ),
            'podcast.delete@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new ConfirmDeleteAction(
                        $requestParser,
                        $this->config,
                        $ui,
                        $this->createStub(PodcastRepositoryInterface::class),
                        $this->createStub(PodcastDeleterInterface::class),
                        $this->createStub(DeletionUrlResolverInterface::class)
                    )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->opensThePage(PodcastDeleteAction::class)
            ),
            'podcast.delete@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->deletePodcastThroughApi(
                    fn(PodcastDeleterInterface $deleter): MethodInterface => new PodcastDeleteMethod($deleter, $this->config, $this->privilegeChecker, $this->existingPodcast())
                ),
                fn(): bool => $this->deletePodcastThroughApi(
                    fn(PodcastDeleterInterface $deleter): MethodInterface => new PodcastDelete4Method($deleter, $this->config, $this->privilegeChecker, $this->existingPodcast())
                )
            ),
            'podcast.sync@subsonic' => fn(): bool => $this->agreeing(
                fn(): bool => $this->syncThroughSubsonic(SubsonicResponseHandlerInterface::class),
                fn(): bool => $this->syncThroughSubsonic(OpenSubsonicResponseHandlerInterface::class)
            ),
            'podcast.delete@subsonic' => fn(): bool => $this->agreeing(
                fn(): bool => $this->deletePodcastThroughSubsonic(SubsonicResponseHandlerInterface::class),
                fn(): bool => $this->deletePodcastThroughSubsonic(OpenSubsonicResponseHandlerInterface::class)
            ),
            'podcast.delete_episode@web' => $this->deleteEpisodeOnTheWeb(...),
            'podcast.delete_episode@api' => fn(): bool => $this->agreeing(
                $this->deleteEpisodeThroughApi(...),
                $this->deleteEpisodeThroughApi4(...)
            ),
            'podcast.delete_episode@subsonic' => fn(): bool => $this->agreeing(
                fn(): bool => $this->deleteEpisodeThroughSubsonic(SubsonicResponseHandlerInterface::class),
                fn(): bool => $this->deleteEpisodeThroughSubsonic(OpenSubsonicResponseHandlerInterface::class)
            ),
            'podcast.radio_create@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new RadioCreateAction($this->config, $ui, $requestParser)
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->opensThePage(RadioShowCreateAction::class)
            ),
            'podcast.radio_create@api' => $this->createRadioThroughApi(...),
            'podcast.radio_edit@web' => fn(): bool => $this->saveTheEditDialog('live_stream_row', $this->createStub(Live_Stream::class)),
            'podcast.radio_edit@api' => $this->editRadioThroughApi(...),
            'podcast.radio_delete@api' => $this->deleteRadioThroughApi(...),
            'podcast.radio_edit@subsonic' => fn(): bool => $this->agreeing(
                fn(): bool => $this->editRadioThroughSubsonic(SubsonicResponseHandlerInterface::class),
                fn(): bool => $this->editRadioThroughSubsonic(OpenSubsonicResponseHandlerInterface::class)
            ),
            'podcast.radio_delete@subsonic' => fn(): bool => $this->agreeing(
                fn(): bool => $this->deleteRadioThroughSubsonic(SubsonicResponseHandlerInterface::class),
                fn(): bool => $this->deleteRadioThroughSubsonic(OpenSubsonicResponseHandlerInterface::class)
            ),
            // the export goes on to read the catalogs of the account from the database
            'podcast.export@web' => fn(): bool => $this->isLetThrough(fn(): ?ResponseInterface => $this->build(ExportPodcastsAction::class)->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper()) ?? throw new AccessDeniedException()),
        ];
    }

    /**
     * The podcast handler of the Subsonic API, or of the OpenSubsonic one for its response handler
     */
    private function createPodcastHandler(
        OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler,
        ?PodcastDeleterInterface $deleter = null,
        ?PodcastRepositoryInterface $podcastRepository = null,
    ): OpenSubsonicPodcastHandler|PodcastHandler {
        $deleter ??= $this->createStub(PodcastDeleterInterface::class);
        $podcastRepository ??= $this->createStub(PodcastRepositoryInterface::class);
        if ($responseHandler instanceof OpenSubsonicResponseHandlerInterface) {
            return new OpenSubsonicPodcastHandler(
                $this->createStub(PodcastCreatorInterface::class),
                $deleter,
                $podcastRepository,
                $this->createStub(PodcastSyncerInterface::class),
                $responseHandler,
                $this->createStub(OpenSubsonic_Json_Data::class),
                $this->createStub(OpenSubsonic_Xml_Data::class)
            );
        }

        return new PodcastHandler(
            $this->createStub(PodcastCreatorInterface::class),
            $deleter,
            $podcastRepository,
            $this->createStub(PodcastSyncerInterface::class),
            $responseHandler,
            $this->createStub(Subsonic_Json_Data::class),
            $this->createStub(Subsonic_Xml_Data::class)
        );
    }

    /**
     * The radio handler of the Subsonic API, or of the OpenSubsonic one for its response handler
     */
    private function createRadioHandler(
        OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler,
        LiveStreamRepositoryInterface $repository,
    ): InternetRadioHandler|OpenSubsonicInternetRadioHandler {
        if ($responseHandler instanceof OpenSubsonicResponseHandlerInterface) {
            return new OpenSubsonicInternetRadioHandler(
                $repository,
                $responseHandler,
                $this->createStub(OpenSubsonic_Json_Data::class),
                $this->createStub(OpenSubsonic_Xml_Data::class)
            );
        }

        return new InternetRadioHandler(
            $repository,
            $responseHandler,
            $this->createStub(Subsonic_Json_Data::class),
            $this->createStub(Subsonic_Xml_Data::class)
        );
    }

    /**
     * The station gets as far as the repository storing it
     */
    private function createRadioThroughApi(): bool
    {
        $this->done = false;
        $repository = $this->createStub(LiveStreamRepositoryInterface::class);
        $repository->method('persist')->willReturnCallback(function (): int {
            $this->done = true;

            return 1;
        });

        $this->provide([LiveStreamRepositoryInterface::class => $repository]);

        return $this->withCatalog(fn(): bool => $this->callApi(
            new LiveStreamCreateMethod($this->privilegeChecker),
            ['name' => 'Radio', 'codec' => 'mp3', 'url' => 'https://radio.example/stream', 'catalog' => '1']
        )) && $this->done;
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

    private function deleteEpisodeThroughApi(): bool
    {
        $this->done = false;
        $episode    = $this->createStub(Podcast_Episode::class);
        $episode->method('isNew')->willReturn(false);
        $episode->method('remove')->willReturnCallback(function (): bool {
            $this->done = true;

            return true;
        });

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createPodcastEpisode')->willReturn($episode);

        return $this->callApi(new PodcastEpisodeDeleteMethod($this->config, $modelFactory, $this->privilegeChecker), ['filter' => '1']) && $this->done;
    }

    /**
     * Episode 1, read from the object cache, is only removed through the deleter past the check of API 4
     */
    private function deleteEpisodeThroughApi4(): bool
    {
        $this->done = false;
        $deleter    = $this->createStub(PodcastDeleterInterface::class);
        $deleter->method('deleteEpisode')->willReturnCallback($this->markDone(...));
        $this->provide([PodcastDeleterInterface::class => $deleter]);

        return $this->withRow('podcast_episode', ['podcast' => 1], fn(): bool => $this->callPrintingApi(
            new PodcastEpisodeDelete4Method(),
            ['filter' => '1']
        )) && $this->done;
    }

    /**
     * The handler builds the episode itself, read from the object cache, and removes it through the deleter
     *
     * @param class-string<OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface> $responseHandlerInterface
     */
    private function deleteEpisodeThroughSubsonic(string $responseHandlerInterface): bool
    {
        $this->done = false;
        $deleter    = $this->createStub(PodcastDeleterInterface::class);
        $deleter->method('deleteEpisode')->willReturnCallback($this->markDone(...));

        $this->provide([PodcastDeleterInterface::class => $deleter]);

        return $this->withRow('podcast_episode', ['podcast' => 1], fn(): bool => $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createPodcastHandler($responseHandler)->deletepodcastepisode([], $viewer),
            ['id' => '1'],
            responseHandlerInterface: $responseHandlerInterface
        )) && $this->done;
    }

    /**
     * @param Closure(PodcastDeleterInterface): MethodInterface $method builds the method with the deleter given
     */
    private function deletePodcastThroughApi(Closure $method): bool
    {
        $this->done = false;
        $deleter    = $this->createStub(PodcastDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback($this->markDone(...));

        return $this->callApi($method($deleter), ['filter' => '1']) && $this->done;
    }

    /**
     * @param class-string<OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface> $responseHandlerInterface
     */
    private function deletePodcastThroughSubsonic(string $responseHandlerInterface): bool
    {
        $podcastRepository = $this->createStub(PodcastRepositoryInterface::class);
        $podcastRepository->method('findById')->willReturn($this->createStub(Podcast::class));

        $this->done = false;
        $deleter    = $this->createStub(PodcastDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback(function (): void {
            $this->done = true;
        });

        return $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createPodcastHandler($responseHandler, $deleter, $podcastRepository)
                ->deletepodcastchannel([], $viewer),
            ['id' => '1'],
            responseHandlerInterface: $responseHandlerInterface
        ) && $this->done;
    }

    private function deleteRadioThroughApi(): bool
    {
        $this->done = false;
        $repository = $this->createStub(LiveStreamRepositoryInterface::class);
        $repository->method('findById')->willReturn($this->createStub(Live_Stream::class));
        $repository->method('delete')->willReturnCallback($this->markDone(...));

        return $this->callApi(new LiveStreamDeleteMethod($repository, $this->privilegeChecker), ['filter' => '1']) && $this->done;
    }

    /**
     * The station exists, so the handler answering that it does not is how it turns a refused account away
     *
     * @param class-string<OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface> $responseHandlerInterface
     */
    private function deleteRadioThroughSubsonic(string $responseHandlerInterface): bool
    {
        $this->done = false;
        $repository = $this->createStub(LiveStreamRepositoryInterface::class);
        $repository->method('findById')->willReturn($this->createStub(Live_Stream::class));
        $repository->method('delete')->willReturnCallback($this->markDone(...));

        return $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createRadioHandler($responseHandler, $repository)
                ->deleteinternetradiostation(['id' => '1'], $viewer),
            ['id' => '1'],
            [Subsonic_Api::SSERROR_DATA_NOTFOUND],
            responseHandlerInterface: $responseHandlerInterface
        ) && $this->done;
    }

    /**
     * @param Closure(PodcastRepositoryInterface): MethodInterface $method builds the method with the repository given
     */
    private function editPodcastThroughApi(Closure $method): bool
    {
        $this->done = false;
        $podcast    = $this->createStub(Podcast::class);
        foreach (['setFeedUrl', 'setTitle', 'setWebsite', 'setDescription', 'setGenerator', 'setCopyright'] as $setter) {
            $podcast->method($setter)->willReturnSelf();
        }
        $podcast->method('save')->willReturnCallback($this->markDone(...));

        $repository = $this->createStub(PodcastRepositoryInterface::class);
        $repository->method('findById')->willReturn($podcast);

        return $this->callPrintingApi($method($repository), ['filter' => '1', 'title' => 'Podcast']) && $this->done;
    }

    private function editRadioThroughApi(): bool
    {
        $this->done       = false;
        $station          = $this->createStub(Live_Stream::class);
        $station->catalog = 1;
        $station->method('isNew')->willReturn(false);
        $station->method('update')->willReturnCallback(function (): int {
            $this->done = true;

            return 1;
        });

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createLiveStream')->willReturn($station);

        return $this->withCatalog(
            fn(): bool => $this->callApi(new LiveStreamEditMethod($modelFactory, $this->privilegeChecker), ['filter' => '1', 'name' => 'Radio'])
        ) && $this->done;
    }

    /**
     * The handler builds the station itself, read from the object cache, and saves it through the repository
     *
     * @param class-string<OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface> $responseHandlerInterface
     */
    private function editRadioThroughSubsonic(string $responseHandlerInterface): bool
    {
        $this->done = false;
        $repository = $this->createStub(LiveStreamRepositoryInterface::class);
        $repository->method('persist')->willReturnCallback(function (): int {
            $this->done = true;

            return 1;
        });

        $input = ['id' => '1', 'streamUrl' => 'https://radio.example/stream', 'name' => 'Radio', 'homepageUrl' => ''];

        $this->provide([LiveStreamRepositoryInterface::class => $repository]);

        return $this->withRow('live_stream', ['catalog' => 1], fn(): bool => $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createRadioHandler($responseHandler, $repository)
                ->updateinternetradiostation($input, $viewer),
            $input,
            responseHandlerInterface: $responseHandlerInterface
        )) && $this->done;
    }

    /**
     * A podcast repository holding podcast 1
     */
    private function existingPodcast(): PodcastRepositoryInterface
    {
        $repository = $this->createStub(PodcastRepositoryInterface::class);
        $repository->method('findById')->willReturn($this->createStub(Podcast::class));

        return $repository;
    }

    private function markDone(): void
    {
        $this->done = true;
    }

    /**
     * What the page of a podcast of a catalog of the account decides from the interface checks it makes, by level,
     * the page stopped at the check for an account, the last before it renders
     *
     * @param Closure(array<int, bool>): bool $decides
     */
    private function podcastPageOffers(Closure $decides): bool
    {
        $podcast = $this->createStub(Podcast::class);
        $podcast->method('getCatalogId')->willReturn(1);

        $repository = $this->createStub(PodcastRepositoryInterface::class);
        $repository->method('findById')->willReturn($podcast);

        // the podcast is in a catalog of the account, nobody signed in standing for user -1
        $userId = -1;
        if ($this->viewer instanceof User) {
            $userId = $this->viewer->getId();
        }

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['podcast' => '1']);

        database_object::add_to_cache('user_catalog', $userId, [1]);
        try {
            $answers = $this->interfaceChecks(
                fn(GuiGatekeeperInterface $gatekeeper): ?ResponseInterface => $this->build(PodcastShowAction::class, ['podcastRepository' => $repository])
                    ->run($request, $gatekeeper),
                AccessLevelEnum::USER
            );
        } finally {
            database_object::remove_from_cache('user_catalog', $userId);
        }

        return $decides($answers);
    }

    /**
     * The podcast gets as far as the creator subscribing to its feed
     *
     * @param Closure(PodcastCreatorInterface): MethodInterface $method builds the method with the creator given
     */
    private function subscribeThroughApi(Closure $method): bool
    {
        $this->done = false;
        $creator    = $this->createStub(PodcastCreatorInterface::class);
        $creator->method('create')->willReturnCallback(function (): Podcast {
            $this->done = true;

            return $this->createStub(Podcast::class);
        });

        return $this->withCatalog(fn(): bool => $this->callPrintingApi(
            $method($creator),
            ['url' => 'https://podcast.example/feed.xml', 'catalog' => '1', 'auth' => 'session']
        )) && $this->done;
    }

    private function syncEpisodeThroughApi(): bool
    {
        $episode = $this->createStub(Podcast_Episode::class);
        $episode->method('isNew')->willReturn(false);
        $episode->method('getFile')->willReturn('');

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createPodcastEpisode')->willReturn($episode);

        return $this->callApi(
            new PodcastEpisodeUpdate8Method($this->config, $modelFactory, $this->syncer('syncEpisode'), $this->privilegeChecker),
            ['filter' => '1', 'auth' => 'session']
        ) && $this->done;
    }

    /**
     * A syncer that succeeds and notes it was reached through `$method`
     */
    private function syncer(string $method): PodcastSyncerInterface
    {
        $this->done = false;
        $syncer     = $this->createStub(PodcastSyncerInterface::class);
        $syncer->method($method)->willReturnCallback(function (): bool {
            $this->done = true;

            return true;
        });

        return $syncer;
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

    private function syncPodcastThroughApi(): bool
    {
        return $this->callApi(
            new UpdatePodcastMethod($this->existingPodcast(), $this->syncer('sync'), $this->privilegeChecker),
            ['filter' => '1', 'auth' => 'session']
        ) && $this->done;
    }

    /**
     * The podcast only reaches the syncer past the check of API 4; the sync is answered as failed, which spares the
     * session the method extends on a success
     */
    private function syncPodcastThroughApi4(): bool
    {
        $this->done = false;
        $syncer     = $this->createStub(PodcastSyncerInterface::class);
        $syncer->method('sync')->willReturnCallback(function (): bool {
            $this->done = true;

            return false;
        });

        return $this->callPrintingApi(
            new UpdatePodcast4Method($this->existingPodcast(), $syncer),
            ['filter' => '1', 'auth' => 'session']
        ) && $this->done;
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

    /**
     * @param class-string<OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface> $responseHandlerInterface
     */
    private function syncThroughSubsonic(string $responseHandlerInterface): bool
    {
        return $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createPodcastHandler($responseHandler)->refreshpodcasts([], $viewer),
            [],
            responseHandlerInterface: $responseHandlerInterface
        );
    }

    /**
     * A catalog of id 1 the static lookups find in the object cache, while the run lasts
     *
     * @template T
     * @param Closure(): T $run
     * @return T
     */
    private function withCatalog(Closure $run): mixed
    {
        return $this->withRow('catalog', ['catalog_type' => 'local'], $run);
    }
}
