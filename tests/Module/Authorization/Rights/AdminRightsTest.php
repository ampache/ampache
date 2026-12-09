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

use Ampache\Gui\Browse\ListRenderer\UserListRenderer;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Gui\Preferences\PreferencesViewFactory;
use Ampache\Module\Api\Ajax\Handler\IndexAjaxHandler;
use Ampache\Module\Api\Jellyfin\JellyfinUserPolicy;
use Ampache\Module\Api\Method\CatalogAddMethod;
use Ampache\Module\Api\Method\PreferenceEditMethod;
use Ampache\Module\Api\Method\PreferenceItemBuilder;
use Ampache\Module\Api\Method\SystemPreferencesMethod;
use Ampache\Module\Api\Method\UserCreateMethod;
use Ampache\Module\Api\Method\UsersMethod;
use Ampache\Module\Api\Subsonic\Handler\UserHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Admin\Access\ShowAction as AccessShowAction;
use Ampache\Module\Application\Admin\Access\UpdateRecordAction;
use Ampache\Module\Application\Admin\Catalog\GarbageCollectAction;
use Ampache\Module\Application\Admin\Catalog\ShowCatalogsAction;
use Ampache\Module\Application\Admin\Filter\ShowAction as CatalogFilterShowAction;
use Ampache\Module\Application\Admin\Index\ShowAction as AdminIndexShowAction;
use Ampache\Module\Application\Admin\License\ShowAction as LicenseShowAction;
use Ampache\Module\Application\Admin\Mail\ShowAction as MailShowAction;
use Ampache\Module\Application\Admin\Modules\InstallPluginAction;
use Ampache\Module\Application\Admin\Modules\ShowAction as ModulesShowAction;
use Ampache\Module\Application\Admin\System\ShowClearCacheAction;
use Ampache\Module\Application\Admin\System\ShowDebugAction;
use Ampache\Module\Application\Admin\System\ShowRightsAction;
use Ampache\Module\Application\Admin\Upload\ShowAction as UploadShowAction;
use Ampache\Module\Application\Admin\User\ShowAction as UserShowAction;
use Ampache\Module\Application\DemocraticPlayback\ShowCreateAction;
use Ampache\Module\Application\LocalPlay\ShowInstancesAction;
use Ampache\Module\Application\Login\DefaultAction as LoginDefaultAction;
use Ampache\Module\Application\Preferences\AdminUpdatePreferencesAction;
use Ampache\Module\Application\Update\ShowAction as UpdateShowAction;
use Ampache\Module\Authorization\AccessListManagerInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\System\Plugin\PluginManagerInterface;
use Ampache\Module\System\PreferencesFromRequestUpdaterInterface;
use Ampache\Module\Util\EnvironmentInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\AccessRepositoryInterface;
use Ampache\Repository\CatalogFilterRepositoryInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * The administration rows of the rights matrix against the guards that decide them
 */
class AdminRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::ADMIN;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            UserListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            PreferencesViewFactory::class . '::create' => 'collects the preferences of the account shown, through a final collector reading the database',
            LoginDefaultAction::class . '::run' => 'signs the account in before it tells an admin about the update',
            IndexAjaxHandler::class . '::handle' => 'builds the blocks of the home page from the database',
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'admin.catalogs@jellyfin',
            'admin.user_details@api',
            'admin.user_details@subsonic',
            'admin.history@web',
            'admin.update@api',
        ];
    }

    #[Override]
    protected function interfaceProbes(): array
    {
        return [
            JellyfinUserPolicy::class . '::build' => fn(): bool => $this->jellyfinPolicySays('IsAdministrator'),
        ];
    }

    #[Override]
    protected function probes(): array
    {
        $request     = $this->createStub(ServerRequestInterface::class);
        $userListing = fn(): bool => $this->reachesTheHeader(
            fn(UiInterface $ui): mixed => new UserShowAction($ui, $this->createStub(BrowseFactoryInterface::class))->run($request, $this->gatekeeper())
        );

        // the methods go on to ask for a parameter they were not given
        return [
            'admin.users@web' => $userListing,
            'admin.users@api' => fn(): bool => $this->callApi(new UserCreateMethod($this->privilegeChecker, $this->createStub(UserRepositoryInterface::class)), []),
            // no such account: an admin is told so, anybody else that they may not
            'admin.users@subsonic' => fn(): bool => $this->callSubsonic(
                fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createUserHandler($responseHandler)->deleteuser([], $viewer)
            ),
            'admin.user_list@web' => $userListing,
            'admin.user_list@api' => fn(): bool => $this->callApi(new UsersMethod($this->createStub(BrowseFactoryInterface::class)), []),
            'admin.user_list@subsonic' => fn(): bool => $this->callSubsonic(
                fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createUserHandler($responseHandler)->getusers(['f' => 'json'], $viewer)
            ),
            'admin.preferences@web' => fn(): bool => $this->reachesTheFormToken(
                fn(RequestParserInterface $requestParser): mixed => new AdminUpdatePreferencesAction(
                    $this->createStub(PreferencesFromRequestUpdaterInterface::class),
                    new Psr17Factory(),
                    $this->config,
                    $requestParser,
                    $this->createStub(ModelFactoryInterface::class)
                )->run($request, $this->gatekeeper())
            ),
            'admin.preferences@api' => fn(): bool => $this->callApi(new PreferenceEditMethod($this->privilegeChecker), ['all' => '1']),
            'admin.catalogs@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new ShowCatalogsAction($ui, $this->config, $this->createStub(BrowseFactoryInterface::class))->run($request, $this->gatekeeper())
                ),
                // the guard every catalog task inherits, through one of them
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new GarbageCollectAction($ui, $this->config)->run($request, $this->gatekeeper())
                )
            ),
            'admin.catalogs@api' => fn(): bool => $this->callApi(new CatalogAddMethod($this->privilegeChecker), []),
            'admin.access@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new AccessShowAction($ui, $this->createStub(AccessRepositoryInterface::class), $this->createStub(ModelFactoryInterface::class), $this->config)
                        ->run($request, $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): mixed => new UpdateRecordAction(
                        $this->createStub(UiInterface::class),
                        $this->config,
                        $this->createStub(ModelFactoryInterface::class),
                        $this->createStub(AccessListManagerInterface::class),
                        $requestParser
                    )->run($request, $this->gatekeeper())
                )
            ),
            'admin.modules@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new ModulesShowAction($ui)->run($request, $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): mixed => new InstallPluginAction(
                        $requestParser,
                        $this->createStub(UiInterface::class),
                        $this->config,
                        new NullLogger(),
                        $this->createStub(PluginManagerInterface::class)
                    )->run($request, $this->gatekeeper())
                )
            ),
            'admin.server@web' => fn(): bool => $this->reachesTheHeader(
                fn(UiInterface $ui): mixed => new ShowDebugAction(
                    $this->createStub(RequestParserInterface::class),
                    $this->config,
                    $ui,
                    $this->createStub(UpdateInfoRepositoryInterface::class),
                    $this->createStub(EnvironmentInterface::class)
                )->run($request, $this->gatekeeper())
            ),
            'admin.mail@web' => fn(): bool => $this->reachesTheHeader(
                fn(UiInterface $ui): mixed => new MailShowAction($ui, $this->config, $this->createStub(RequestParserInterface::class))->run($request, $this->gatekeeper())
            ),
            'admin.localplay@web' => fn(): bool => $this->reachesTheHeader(
                fn(UiInterface $ui): mixed => new ShowInstancesAction($this->config, $ui)->run($request, $this->gatekeeper())
            ),
            'admin.catalog_filters@web' => fn(): bool => $this->reachesTheHeader(
                fn(UiInterface $ui): mixed => new CatalogFilterShowAction(
                    $ui,
                    $this->config,
                    $this->createStub(CatalogFilterRepositoryInterface::class),
                    $this->createStub(UserRepositoryInterface::class)
                )->run($request, $this->gatekeeper())
            ),
            'admin.democratic@web' => fn(): bool => $this->reachesTheHeader(
                fn(UiInterface $ui): mixed => new ShowCreateAction($ui, $this->config)->run($request, $this->gatekeeper())
            ),
            'admin.index@web' => fn(): bool => $this->opensThePage(AdminIndexShowAction::class),
            'admin.licenses@web' => fn(): bool => $this->opensThePage(LicenseShowAction::class),
            'admin.system@web' => fn(): bool => $this->opensThePage(ShowClearCacheAction::class),
            'admin.rights@web' => fn(): bool => $this->opensThePage(ShowRightsAction::class, ['rightsMatrix' => new RightsMatrix(), 'rightsEvaluator' => new RightsEvaluator($this->config, new RightsMatrix()), 'preferenceHelpCatalog' => new PreferenceHelpCatalog()]),
            'admin.update@web' => fn(): bool => $this->isLetThrough(fn(): ?ResponseInterface => $this->build(UpdateShowAction::class)->run($request, $this->gatekeeper())),
            'admin.system_preferences@api' => fn(): bool => $this->callApi($this->build(SystemPreferencesMethod::class, ['preferenceItemBuilder' => new PreferenceItemBuilder()]), []),
            'admin.uploads@web' => fn(): bool => $this->opensThePage(UploadShowAction::class),
            'admin.user_activity@web' => fn(): bool => $this->viewAnswers(UserListRenderer::class . '::showActivity'),
        ];
    }

    private function createUserHandler(SubsonicResponseHandlerInterface $responseHandler): UserHandler
    {
        return new UserHandler(
            $responseHandler,
            $this->createStub(Subsonic_Json_Data::class),
            $this->createStub(Subsonic_Xml_Data::class),
            $this->createStub(UserRepositoryInterface::class)
        );
    }
}
