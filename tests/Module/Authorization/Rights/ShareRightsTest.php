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

use Ampache\Gui\Edit\Renderer\ShareEditFormRenderer;
use Ampache\Gui\Partial\ShareLineView;
use Ampache\Gui\Share\AddShareView;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Api4\ShareCreate4Method;
use Ampache\Module\Api\Method\Api4\ShareDelete4Method;
use Ampache\Module\Api\Method\Api4\ShareEdit4Method;
use Ampache\Module\Api\Method\Api5\ShareCreate5Method;
use Ampache\Module\Api\Method\Api8\ShareCreate8Method;
use Ampache\Module\Api\Method\Exception\AccessDeniedException as ApiAccessDeniedException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Method\ShareDeleteMethod;
use Ampache\Module\Api\Method\ShareEditMethod;
use Ampache\Module\Api\OpenSubsonic\Handler\ShareHandler as OpenSubsonicShareHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\Subsonic\Handler\ShareHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Share\CleanAction;
use Ampache\Module\Application\Share\CreateAction;
use Ampache\Module\Application\Share\DeleteAction;
use Ampache\Module\Application\Share\ExternalShareAction;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Share\ShareCreatorInterface;
use Ampache\Module\User\PasswordGeneratorInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Plugin\AmpacheCatalogFavorites;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepository;
use Ampache\Repository\ShareRepositoryInterface;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use PDOStatement;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * The share rows of the rights matrix against the guards that decide them
 */
class ShareRightsTest extends AbstractRightsProbeTestCase
{
    /** Whether the probe got as far as changing or deleting the share */
    private bool $changed = false;

    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::SHARE;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            ShareEditFormRenderer::class . '::showDownload' => 'reads the share of the form, which only renderForm() hands it',
            AmpacheCatalogFavorites::class . '::display_home' => 'a plugin printing the whole home block, its favorites read from the database',
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'share.create@subsonic',
            'share.list@web',
            'share.download@web',
        ];
    }

    #[Override]
    protected function interfaceProbes(): array
    {
        return [
            ShareLineView::class . '::isOfferedTo' => fn(): bool => ShareLineView::isOfferedTo($this->viewer),
            Share::class . '::show_action_buttons' => $this->offersTheDeleteButton(...),
            // the option sits in the share form, offered for a song even when it cannot be zipped
            AddShareView::class . '::showDownload' => fn(): bool => $this->probes()['share.create@web']()
                && new AddShareView($this->createStub(Song::class), LibraryItemEnum::SONG, '', false, false, '', '', 0)->showDownload(),
        ];
    }

    #[Override]
    protected function probes(): array
    {
        // a share the account may not touch is answered as one that does not exist, so only the change tells
        return [
            'share.create@web' => fn(): bool => $this->reachesTheFormToken(
                fn(RequestParserInterface $requestParser): ?ResponseInterface => new CreateAction(
                    $this->config,
                    $this->createStub(UiInterface::class),
                    new NullLogger(),
                    $this->createStub(PasswordGeneratorInterface::class),
                    $this->createStub(ZipHandlerInterface::class),
                    $requestParser,
                    $this->createStub(ShareCreatorInterface::class),
                    $this->createStub(LibraryItemLoaderInterface::class)
                )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ),
            'share.create@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->createThroughApi(
                    fn(ShareCreatorInterface $shareCreator): MethodInterface => new ShareCreate8Method($this->config, $this->functionChecker, $this->createStub(PasswordGeneratorInterface::class), $shareCreator)
                ),
                fn(): bool => $this->createThroughApi(
                    fn(ShareCreatorInterface $shareCreator): MethodInterface => new ShareCreate5Method($this->config, $this->functionChecker, $this->createStub(PasswordGeneratorInterface::class), $shareCreator, new Psr17Factory())
                ),
                fn(): bool => $this->createThroughApi(
                    fn(ShareCreatorInterface $shareCreator): MethodInterface => new ShareCreate4Method($this->functionChecker, $this->createStub(PasswordGeneratorInterface::class), $shareCreator, new Psr17Factory())
                ),
            ),
            'share.external@web' => $this->shareExternally(...),
            'share.edit@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->changesThroughApi(new ShareEditMethod($this->config, $this->createShareRepository())),
                fn(): bool => $this->changesThroughApi(new ShareEdit4Method($this->createShareRepository())),
            ),
            'share.delete@web' => $this->deleteOnTheWeb(...),
            'share.delete@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->changesThroughApi(new ShareDeleteMethod($this->config, $this->createShareRepository())),
                fn(): bool => $this->changesThroughApi(new ShareDelete4Method($this->createShareRepository())),
            ),
            'share.delete@subsonic' => fn(): bool => $this->agreeing(
                fn(): bool => $this->deleteThroughSubsonic(
                    SubsonicResponseHandlerInterface::class,
                    fn(SubsonicResponseHandlerInterface $responseHandler, ShareRepositoryInterface $shareRepository, User $viewer): mixed => new ShareHandler(
                        $this->createStub(PasswordGeneratorInterface::class),
                        $responseHandler,
                        $this->createStub(ShareCreatorInterface::class),
                        $shareRepository,
                        $this->createStub(Subsonic_Json_Data::class),
                        $this->createStub(Subsonic_Xml_Data::class)
                    )->deleteshare(['id' => '1'], $viewer)
                ),
                fn(): bool => $this->deleteThroughSubsonic(
                    OpenSubsonicResponseHandlerInterface::class,
                    fn(OpenSubsonicResponseHandlerInterface $responseHandler, ShareRepositoryInterface $shareRepository, User $viewer): mixed => new OpenSubsonicShareHandler(
                        $this->createStub(PasswordGeneratorInterface::class),
                        $responseHandler,
                        $this->createStub(ShareCreatorInterface::class),
                        $shareRepository,
                        $this->createStub(OpenSubsonic_Json_Data::class),
                        $this->createStub(OpenSubsonic_Xml_Data::class)
                    )->deleteshare(['id' => '1'], $viewer)
                ),
            ),
            'share.list@subsonic' => fn(): bool => $this->agreeing(
                $this->listThroughSubsonic(...),
                $this->listThroughOpenSubsonic(...),
            ),
            'share.clean@web' => $this->clean(...),
        ];
    }

    /**
     * Whether the share reached the repository; the share exists, so a Not Found is the method hiding it
     */
    private function changesThroughApi(MethodInterface $method): bool
    {
        $hiding = new class ($method) implements MethodInterface {
            public function __construct(private readonly MethodInterface $method) {}

            /**
             * @param array<string, mixed> $input
             * @param 3|4|5|6|8 $apiVersion
             */
            public function handle(
                GatekeeperInterface $gatekeeper,
                ResponseInterface $response,
                ApiOutputInterface $output,
                array $input,
                User $user,
                int $apiVersion,
            ): ResponseInterface {
                try {
                    return $this->method->handle($gatekeeper, $response, $output, $input, $user, $apiVersion);
                } catch (ResultEmptyException) {
                    throw new ApiAccessDeniedException('hidden');
                }
            }
        };

        return $this->callPrintingApi($hiding, ['filter' => '1']) && $this->changed;
    }

    private function clean(): bool
    {
        // share.php needs a session for this action, so nobody signed in never reaches it
        if (!$this->viewer instanceof User) {
            return false;
        }

        return $this->isLetThrough(
            fn(): ?ResponseInterface => new CleanAction($this->config, $this->createStub(UiInterface::class), $this->createStub(ShareRepositoryInterface::class))
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        );
    }

    /**
     * A repository holding one share of the item owner of the current role, noting when it is changed or deleted
     *
     * The share is saved through the real repository, whose statement is narrowed to the shares of the account.
     */
    private function createShareRepository(): ShareRepositoryInterface
    {
        $this->changed = false;

        $share                 = new Share();
        $share->id             = 1;
        $share->user           = $this->ownerId();
        $share->allow_stream   = true;
        $share->allow_download = true;
        $share->expire_days    = 7;
        $share->max_counter    = 0;

        $connection = $this->createStub(DatabaseConnectionInterface::class);
        $connection->method('query')->willReturnCallback(function (string $sql, array $params) use ($share): PDOStatement {
            // the statement narrows the update to the shares of the account, unless it may change them all
            $this->changed = !str_contains($sql, 'AND `user` = ?') || end($params) === $share->user;

            return $this->createStub(PDOStatement::class);
        });
        $this->provide([ShareRepositoryInterface::class => new ShareRepository($connection, $this->config, new NullLogger())]);

        $shareRepository = $this->createStub(ShareRepositoryInterface::class);
        $shareRepository->method('findById')->willReturn($share);
        $shareRepository->method('delete')->willReturnCallback(function (): void {
            $this->changed = true;
        });

        return $shareRepository;
    }

    /**
     * Whether the share of an existing song was handed to the creator
     *
     * @param Closure(ShareCreatorInterface): MethodInterface $method builds the method with the creator given
     */
    private function createThroughApi(Closure $method): bool
    {
        // the method loads the song with `new`, which finds it in the cache
        database_object::add_to_cache('song', 1, ['id' => 1]);

        $created      = false;
        $shareCreator = $this->createStub(ShareCreatorInterface::class);
        $shareCreator->method('create')->willReturnCallback(static function () use (&$created): int {
            $created = true;

            return 1;
        });

        try {
            return $this->callPrintingApi($method($shareCreator), ['filter' => '1', 'type' => 'song']) && $created;
        } finally {
            database_object::remove_from_cache('song', 1);
        }
    }

    private function deleteOnTheWeb(): bool
    {
        $requestParser = $this->validForm();
        $requestParser->method('getFromRequest')->willReturn('1');

        return $this->isLetThrough(
            fn(): ?ResponseInterface => new DeleteAction($requestParser, $this->config, $this->createStub(UiInterface::class), $this->createShareRepository())
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ) && $this->changed;
    }

    /**
     * Whether the share was deleted; the share exists, so a not found answer is the handler hiding it
     *
     * @param class-string<OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface> $responseHandlerInterface
     * @param Closure(OpenSubsonicResponseHandlerInterface&SubsonicResponseHandlerInterface, ShareRepositoryInterface, User): mixed $run
     */
    private function deleteThroughSubsonic(string $responseHandlerInterface, Closure $run): bool
    {
        $shareRepository = $this->createShareRepository();

        return $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $run($responseHandler, $shareRepository, $viewer),
            refusals: [Subsonic_Api::SSERROR_DATA_NOTFOUND],
            responseHandlerInterface: $responseHandlerInterface
        ) && $this->changed;
    }

    /**
     * Whether the OpenSubsonic handler read the shares of the account to list them
     */
    private function listThroughOpenSubsonic(): bool
    {
        $listed          = false;
        $shareRepository = $this->createStub(ShareRepositoryInterface::class);
        $shareRepository->method('getIdsByUser')->willReturnCallback(static function () use (&$listed): array {
            $listed = true;

            return [];
        });

        return $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new OpenSubsonicShareHandler(
                $this->createStub(PasswordGeneratorInterface::class),
                $responseHandler,
                $this->createStub(ShareCreatorInterface::class),
                $shareRepository,
                $this->createStub(OpenSubsonic_Json_Data::class),
                $this->createStub(OpenSubsonic_Xml_Data::class)
            )->getshares(['f' => 'json'], $viewer),
            responseHandlerInterface: OpenSubsonicResponseHandlerInterface::class
        ) && $listed;
    }

    /**
     * Whether the handler read the shares of the account to list them
     */
    private function listThroughSubsonic(): bool
    {
        $listed          = false;
        $shareRepository = $this->createStub(ShareRepositoryInterface::class);
        $shareRepository->method('getIdsByUser')->willReturnCallback(static function () use (&$listed): array {
            $listed = true;

            return [];
        });

        return $this->callSubsonic(fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new ShareHandler(
            $this->createStub(PasswordGeneratorInterface::class),
            $responseHandler,
            $this->createStub(ShareCreatorInterface::class),
            $shareRepository,
            $this->createStub(Subsonic_Json_Data::class),
            $this->createStub(Subsonic_Xml_Data::class)
        )->getshares(['f' => 'json'], $viewer)) && $listed;
    }

    /**
     * Whether the list of shares shows the delete button of a share of the item owner of the role
     */
    private function offersTheDeleteButton(): bool
    {
        $share                 = new Share();
        $share->id             = 1;
        $share->user           = $this->ownerId();
        $share->allow_download = false;

        ob_start();
        $share->show_action_buttons();

        return str_contains((string) ob_get_clean(), 'action=show_delete');
    }

    /**
     * Past the rule, the action asks which plugin to share through, and none is given
     */
    private function shareExternally(): bool
    {
        try {
            new ExternalShareAction(
                $this->createStub(RequestParserInterface::class),
                $this->config,
                $this->createStub(PasswordGeneratorInterface::class),
                new Psr17Factory(),
                $this->functionChecker,
                $this->createStub(ShareCreatorInterface::class),
                $this->createStub(LibraryItemLoaderInterface::class)
            )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper());
        } catch (AccessDeniedException $exception) {
            return $exception->getMessage() === 'Access Denied - Unknown external share plugin';
        }

        return true;
    }
}
