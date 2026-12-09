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

use Ampache\Gui\Playlist\NewPlaylistDialogAdapter;
use Ampache\Module\Api\Ajax\Handler\CollectionAjaxHandler;
use Ampache\Module\Api\Method\Api8\CollectionAdd8Method;
use Ampache\Module\Api\Method\Api8\CollectionCreate8Method;
use Ampache\Module\Api\Method\Api8\CollectionDelete8Method;
use Ampache\Module\Api\Method\Api8\CollectionEdit8Method;
use Ampache\Module\Api\Method\Api8\CollectionRemove8Method;
use Ampache\Module\Application\Collection\AddObjectAction;
use Ampache\Module\Application\Collection\CreateAction;
use Ampache\Module\Application\Collection\DeleteCollectionAction;
use Ampache\Module\Application\Collection\RemoveObjectAction;
use Ampache\Module\Application\Collection\SetTrackNumbersAction;
use Ampache\Module\Application\Collection\ShowCreateAction;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Playlist\PlaylistLoaderInterface;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\CollectionRepositoryInterface;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The collection rows of the rights matrix against the guards that decide them
 */
class CollectionRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::COLLECTION;
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [];
    }

    #[Override]
    protected function interfaceProbes(): array
    {
        return [
            // a list of songs, with the sidebar link to collections left at its default
            NewPlaylistDialogAdapter::class . '::getCollectionsEnabled' => function (): bool {
                $this->configure('show_collection', '1');

                return new NewPlaylistDialogAdapter(
                    $this->createStub(PlaylistLoaderInterface::class),
                    $this->createStub(AjaxUriRetrieverInterface::class),
                    $this->createStub(CollectionRepositoryInterface::class),
                    $this->gatekeeper(),
                    'song',
                    '1'
                )->getCollectionsEnabled();
            },
        ];
    }

    #[Override]
    protected function probes(): array
    {
        return [
            'collection.create@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new CreateAction(
                        $this->config,
                        $this->createStub(CollectionRepositoryInterface::class),
                        $requestParser,
                        $this->createStub(UiInterface::class)
                    )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->opensThePage(ShowCreateAction::class),
            ),
            'collection.create@api' => $this->createThroughApi(...),
            'collection.create_from_list@web' => $this->createFromAList(...),
            'collection.add@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): ?ResponseInterface => new SetTrackNumbersAction($this->createStub(RequestParserInterface::class), $this->createRepository(), $ui)
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->changeOnTheWeb(AddObjectAction::class),
                fn(): bool => $this->changeOnTheWeb(RemoveObjectAction::class),
                $this->addFromAList(...),
            ),
            'collection.add@api' => fn(): bool => $this->agreeing(
                $this->addThroughApi(...),
                $this->removeThroughApi(...),
                $this->reorderThroughApi(...),
            ),
            'collection.rename@api' => $this->renameThroughApi(...),
            'collection.delete@web' => $this->deleteOnTheWeb(...),
            'collection.delete@api' => fn(): bool => $this->callApi(new CollectionDelete8Method($this->createRepository()), ['filter' => '1']),
        ];
    }

    /**
     * A song is only added to the collection of the request past the check, the collection named by the list
     */
    private function addFromAList(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(
            static fn(string $name): string => match ($name) {
                'action' => 'append_item',
                'collection_id', 'item_id' => '1',
                'item_type' => 'song',
                default => '',
            }
        );

        $added      = false;
        $collection = $this->createCollection();
        $collection->method('add_item')->willReturnCallback(static function () use (&$added): bool {
            $added = true;

            return false;
        });

        $repository = $this->createRepository($collection);
        $repository->method('objectExists')->willReturn(true);

        ob_start();
        new CollectionAjaxHandler($requestParser, $repository, $this->createStub(BrowseFactoryInterface::class), $this->createStub(ModelFactoryInterface::class))
            ->handle($this->viewer);
        ob_end_clean();

        return $added;
    }

    /**
     * A song is only added to the collection past the check
     */
    private function addThroughApi(): bool
    {
        $added      = false;
        $collection = $this->createCollection();
        $collection->method('add_item')->willReturnCallback(static function () use (&$added): bool {
            $added = true;

            return true;
        });

        $repository = $this->createRepository($collection);
        $repository->method('objectExists')->willReturn(true);

        return $this->callApi(new CollectionAdd8Method($repository), ['filter' => '1', 'id' => '1', 'object_type' => 'song']) && $added;
    }

    /**
     * Whether a web action changing the members of the collection got as far as its page
     *
     * @param class-string<AddObjectAction|RemoveObjectAction> $action
     */
    private function changeOnTheWeb(string $action): bool
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['collection' => '1', 'object_type' => 'song', 'object_id' => '1']);

        return $this->fromThisServer(fn(): bool => $this->reachesTheHeader(
            fn(UiInterface $ui): ?ResponseInterface => new $action($this->createRepository(), $ui)->run($request, $this->gatekeeper())
        ));
    }

    /**
     * A public collection of the item owner of the role, so that only the right to change it is in question
     */
    private function createCollection(): Collection&MockObject
    {
        $collection       = $this->createPartialMock(Collection::class, ['add_item', 'get_link', 'regenerate_track_numbers', 'set_by_track_number']);
        $collection->id   = 1;
        $collection->user = $this->ownerId();
        $collection->type = 'public';

        return $collection;
    }

    /**
     * A refused account is turned away before the collection is created, an allowed one gets it created
     */
    private function createFromAList(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(
            static fn(string $name): string => ($name === 'action') ? 'append_item' : ''
        );

        $created    = false;
        $repository = $this->createStub(CollectionRepositoryInterface::class);
        $repository->method('create')->willReturnCallback(static function () use (&$created): ?int {
            $created = true;

            return null;
        });

        ob_start();
        new CollectionAjaxHandler($requestParser, $repository, $this->createStub(BrowseFactoryInterface::class), $this->createStub(ModelFactoryInterface::class))
            ->handle($this->viewer);
        ob_end_clean();

        return $created;
    }

    /**
     * A repository holding that collection, or a public one of the item owner of the role
     */
    private function createRepository(?Collection $collection = null): CollectionRepositoryInterface&Stub
    {
        $repository = $this->createStub(CollectionRepositoryInterface::class);
        $repository->method('findById')->willReturn($collection ?? $this->createCollection());

        return $repository;
    }

    /**
     * The collection is only stored past the check
     */
    private function createThroughApi(): bool
    {
        $created    = false;
        $repository = $this->createStub(CollectionRepositoryInterface::class);
        $repository->method('create')->willReturnCallback(static function () use (&$created): int {
            $created = true;

            return 1;
        });

        return $this->callApi(new CollectionCreate8Method($repository), ['name' => 'favorites', 'auth' => '']) && $created;
    }

    private function deleteOnTheWeb(): bool
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['collection' => '1']);

        return $this->fromThisServer(fn(): bool => $this->isLetThrough(
            fn(): ResponseInterface => new DeleteCollectionAction($this->createRepository(), new Psr17Factory(), $this->config)->run($request, $this->gatekeeper())
        ));
    }

    /**
     * A song is only taken out of the collection past the check
     */
    private function removeThroughApi(): bool
    {
        $removed    = false;
        $repository = $this->createRepository();
        $repository->method('removeItem')->willReturnCallback(static function () use (&$removed): void {
            $removed = true;
        });

        return $this->callApi(new CollectionRemove8Method($repository), ['filter' => '1', 'id' => '1', 'object_type' => 'song']) && $removed;
    }

    /**
     * The new name is only stored past the check
     */
    private function renameThroughApi(): bool
    {
        $renamed    = false;
        $repository = $this->createRepository();
        $repository->method('update')->willReturnCallback(static function () use (&$renamed): void {
            $renamed = true;
        });

        return $this->callApi(new CollectionEdit8Method($repository), ['filter' => '1', 'name' => 'renamed', 'auth' => '']) && $renamed;
    }

    /**
     * A member is only moved past the check
     */
    private function reorderThroughApi(): bool
    {
        $moved      = false;
        $collection = $this->createCollection();
        $collection->method('set_by_track_number')->willReturnCallback(static function () use (&$moved): bool {
            $moved = true;

            return true;
        });

        return $this->callApi(new CollectionEdit8Method($this->createRepository($collection)), ['filter' => '1', 'items' => 'song:1', 'tracks' => '1', 'auth' => '']) && $moved;
    }
}
