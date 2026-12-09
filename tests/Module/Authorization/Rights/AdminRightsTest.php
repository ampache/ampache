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

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Gui\Browse\ListRenderer\UserListRenderer;
use Ampache\Gui\Preferences\PreferenceExporterInterface;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Gui\Preferences\PreferencesViewFactory;
use Ampache\Module\Api\Ajax\Handler\CatalogAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\IndexAjaxHandler;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Jellyfin\JellyfinUserPolicy;
use Ampache\Module\Api\Method\Api4\CatalogAction4Method;
use Ampache\Module\Api\Method\Api4\UserCreate4Method;
use Ampache\Module\Api\Method\Api4\UserDelete4Method;
use Ampache\Module\Api\Method\Api4\UserUpdate4Method;
use Ampache\Module\Api\Method\Api5\CatalogAction5Method;
use Ampache\Module\Api\Method\Api5\PreferenceCreate5Method;
use Ampache\Module\Api\Method\Api5\PreferenceEdit5Method;
use Ampache\Module\Api\Method\Api5\SystemPreference5Method;
use Ampache\Module\Api\Method\Api5\SystemPreferences5Method;
use Ampache\Module\Api\Method\Api5\UserCreate5Method;
use Ampache\Module\Api\Method\Api5\UserDelete5Method;
use Ampache\Module\Api\Method\Api5\UserUpdate5Method;
use Ampache\Module\Api\Method\Api6\CatalogAction6Method;
use Ampache\Module\Api\Method\Api6\UserDelete6Method;
use Ampache\Module\Api\Method\Api6\UserEdit6Method;
use Ampache\Module\Api\Method\CatalogAddMethod;
use Ampache\Module\Api\Method\CatalogDeleteMethod;
use Ampache\Module\Api\Method\Exception\AccessDeniedException as ApiAccessDeniedException;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Method\PreferenceCreateMethod;
use Ampache\Module\Api\Method\PreferenceDeleteMethod;
use Ampache\Module\Api\Method\PreferenceEditMethod;
use Ampache\Module\Api\Method\PreferenceItemBuilder;
use Ampache\Module\Api\Method\SystemPreferenceMethod;
use Ampache\Module\Api\Method\SystemPreferencesMethod;
use Ampache\Module\Api\Method\UserCreateMethod;
use Ampache\Module\Api\Method\UsersMethod;
use Ampache\Module\Api\OpenSubsonic\Handler\UserHandler as OpenSubsonicUserHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\SseApiApplication;
use Ampache\Module\Api\Subsonic\Handler\UserHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Admin\Access\AddHostAction;
use Ampache\Module\Application\Admin\Access\DeleteRecordAction;
use Ampache\Module\Application\Admin\Access\ShowAction as AccessShowAction;
use Ampache\Module\Application\Admin\Access\ShowAddAction;
use Ampache\Module\Application\Admin\Access\ShowAddAdvancedAction;
use Ampache\Module\Application\Admin\Access\ShowDeleteRecordAction;
use Ampache\Module\Application\Admin\Access\ShowEditRecordAction;
use Ampache\Module\Application\Admin\Access\UpdateRecordAction;
use Ampache\Module\Application\Admin\Catalog\ClearNowPlayingAction;
use Ampache\Module\Application\Admin\Catalog\ClearStatsAction;
use Ampache\Module\Application\Admin\Catalog\DeleteCatalogAction;
use Ampache\Module\Application\Admin\Catalog\GarbageCollectAction;
use Ampache\Module\Application\Admin\Catalog\ShowAddCatalogAction;
use Ampache\Module\Application\Admin\Catalog\ShowCatalogsAction;
use Ampache\Module\Application\Admin\Catalog\ShowClearNowPlayingAction;
use Ampache\Module\Application\Admin\Catalog\ShowClearStatsAction;
use Ampache\Module\Application\Admin\Catalog\ShowCustomizeCatalogAction;
use Ampache\Module\Application\Admin\Catalog\ShowDeleteCatalogAction;
use Ampache\Module\Application\Admin\Filter\ShowAction as CatalogFilterShowAction;
use Ampache\Module\Application\Admin\Filter\ShowAddFilterAction;
use Ampache\Module\Application\Admin\Index\ShowAction as AdminIndexShowAction;
use Ampache\Module\Application\Admin\License\DeleteAction as LicenseDeleteAction;
use Ampache\Module\Application\Admin\License\EditAction as LicenseEditAction;
use Ampache\Module\Application\Admin\License\ShowAction as LicenseShowAction;
use Ampache\Module\Application\Admin\License\ShowCreateAction as LicenseShowCreateAction;
use Ampache\Module\Application\Admin\License\ShowDeleteAction as LicenseShowDeleteAction;
use Ampache\Module\Application\Admin\License\ShowEditAction as LicenseShowEditAction;
use Ampache\Module\Application\Admin\License\ShowHiddenAction as LicenseShowHiddenAction;
use Ampache\Module\Application\Admin\Mail\SendMailAction;
use Ampache\Module\Application\Admin\Mail\ShowAction as MailShowAction;
use Ampache\Module\Application\Admin\Modules\ConfirmInstallCatalogType;
use Ampache\Module\Application\Admin\Modules\ConfirmInstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\ConfirmInstallPluginAction;
use Ampache\Module\Application\Admin\Modules\ConfirmUninstallCatalogType;
use Ampache\Module\Application\Admin\Modules\ConfirmUninstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\ConfirmUninstallPluginAction;
use Ampache\Module\Application\Admin\Modules\InstallCatalogTypeAction;
use Ampache\Module\Application\Admin\Modules\InstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\InstallPluginAction;
use Ampache\Module\Application\Admin\Modules\ShowAction as ModulesShowAction;
use Ampache\Module\Application\Admin\Modules\ShowCatalogTypesAction;
use Ampache\Module\Application\Admin\Modules\ShowLocalplayAction;
use Ampache\Module\Application\Admin\Modules\ShowPluginsAction;
use Ampache\Module\Application\Admin\Modules\UninstallCatalogTypeAction;
use Ampache\Module\Application\Admin\Modules\UninstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\UninstallPluginAction;
use Ampache\Module\Application\Admin\Modules\UpgradePluginAction;
use Ampache\Module\Application\Admin\System\ClearCacheAction;
use Ampache\Module\Application\Admin\System\GenerateConfigAction;
use Ampache\Module\Application\Admin\System\ResetDbCharsetAction;
use Ampache\Module\Application\Admin\System\ShowClearCacheAction;
use Ampache\Module\Application\Admin\System\ShowDebugAction;
use Ampache\Module\Application\Admin\System\ShowResetDbCharsetAction;
use Ampache\Module\Application\Admin\System\ShowRightsAction;
use Ampache\Module\Application\Admin\System\WriteConfigAction;
use Ampache\Module\Application\Admin\Upload\ShowAction as UploadShowAction;
use Ampache\Module\Application\Admin\User\ShowAction as UserShowAction;
use Ampache\Module\Application\Admin\User\ShowPreferencesAction;
use Ampache\Module\Application\Admin\User\UpdateUserAction;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\DemocraticPlayback\CreateAction as DemocraticCreateAction;
use Ampache\Module\Application\DemocraticPlayback\DeleteAction as DemocraticDeleteAction;
use Ampache\Module\Application\DemocraticPlayback\ManageAction as DemocraticManageAction;
use Ampache\Module\Application\DemocraticPlayback\ManagePlaylistsAction;
use Ampache\Module\Application\DemocraticPlayback\ShowCreateAction;
use Ampache\Module\Application\LocalPlay\AddInstanceAction;
use Ampache\Module\Application\LocalPlay\EditInstanceAction;
use Ampache\Module\Application\LocalPlay\ShowAddInstanceAction;
use Ampache\Module\Application\LocalPlay\ShowInstancesAction;
use Ampache\Module\Application\LocalPlay\UpdateInstanceAction;
use Ampache\Module\Application\Login\DefaultAction as LoginDefaultAction;
use Ampache\Module\Application\PhpInfo\ShowAction as PhpInfoShowAction;
use Ampache\Module\Application\Preferences\AdminAction;
use Ampache\Module\Application\Preferences\AdminUpdatePreferencesAction;
use Ampache\Module\Application\Preferences\ExportPreferencesAction;
use Ampache\Module\Application\Preferences\UpdatePreferencesAction;
use Ampache\Module\Application\Update\ClearAction as UpdateClearAction;
use Ampache\Module\Application\Update\ShowAction as UpdateShowAction;
use Ampache\Module\Application\Update\UpdateAction;
use Ampache\Module\Application\Update\UpdatePluginsAction;
use Ampache\Module\Authorization\AccessListManagerInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\System\InstallationHelperInterface;
use Ampache\Module\System\Plugin\PluginManagerInterface;
use Ampache\Module\System\Preference;
use Ampache\Module\System\PreferencesFromRequestUpdater;
use Ampache\Module\System\PreferencesFromRequestUpdaterInterface;
use Ampache\Module\System\Update\UpdaterInterface;
use Ampache\Module\Util\EnvironmentInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\AccessRepositoryInterface;
use Ampache\Repository\CatalogFilterRepositoryInterface;
use Ampache\Repository\CatalogRepositoryInterface;
use Ampache\Repository\DemocraticRepositoryInterface;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PreferenceRepositoryInterface;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\Stub;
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
    protected static function unprobedGuards(): array
    {
        return [
            'admin.catalogs@web' => [
                SseApiApplication::class . '::run' => 'an account let through has every output buffer emptied, the one of PHPUnit included, before the stream',
            ],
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

        return [
            'admin.users@web' => fn(): bool => $this->agreeing(
                $userListing,
                fn(): bool => $this->asksForTheFormToken(UpdateUserAction::class)
            ),
            'admin.users@api' => fn(): bool => $this->agreeing(
                $this->createUserThroughApi(...),
                fn(): bool => $this->passesTheCheck($this->build(UserEdit6Method::class, ['stats' => $this->build(Stats::class)])),
                fn(): bool => $this->passesTheCheck($this->build(UserDelete6Method::class)),
                fn(): bool => $this->callPrintingApi($this->build(UserCreate4Method::class), [], 'Missing mandatory parameter'),
                fn(): bool => $this->callPrintingApi($this->build(UserDelete4Method::class), [], 'Missing mandatory parameter'),
                fn(): bool => $this->callPrintingApi($this->build(UserUpdate4Method::class), [], 'Missing mandatory parameter'),
                fn(): bool => $this->passesTheCheck($this->build(UserCreate5Method::class)),
                fn(): bool => $this->passesTheCheck($this->build(UserDelete5Method::class)),
                fn(): bool => $this->passesTheCheck($this->build(UserUpdate5Method::class))
            ),
            'admin.users@subsonic' => fn(): bool => $this->agreeing(
                $this->deleteUserThroughSubsonic(...),
                fn(): bool => $this->handlesUsersThroughSubsonic(UserHandler::class, 'createuser'),
                fn(): bool => $this->handlesUsersThroughSubsonic(UserHandler::class, 'updateuser'),
                fn(): bool => $this->handlesUsersThroughSubsonic(UserHandler::class, 'changepassword'),
                fn(): bool => $this->handlesUsersThroughSubsonic(OpenSubsonicUserHandler::class, 'createuser'),
                fn(): bool => $this->handlesUsersThroughSubsonic(OpenSubsonicUserHandler::class, 'updateuser'),
                fn(): bool => $this->handlesUsersThroughSubsonic(OpenSubsonicUserHandler::class, 'deleteuser'),
                fn(): bool => $this->handlesUsersThroughSubsonic(OpenSubsonicUserHandler::class, 'changepassword')
            ),
            'admin.user_list@web' => $userListing,
            'admin.user_list@api' => fn(): bool => $this->callApi(new UsersMethod($this->createStub(BrowseFactoryInterface::class)), []),
            'admin.user_list@subsonic' => fn(): bool => $this->agreeing(
                fn(): bool => $this->callSubsonic(
                    fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createUserHandler($responseHandler)->getusers(['f' => 'json'], $viewer)
                ),
                fn(): bool => $this->handlesUsersThroughSubsonic(OpenSubsonicUserHandler::class, 'getusers')
            ),
            'admin.preferences@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): mixed => new AdminUpdatePreferencesAction(
                        $this->createStub(PreferencesFromRequestUpdaterInterface::class),
                        new Psr17Factory(),
                        $this->config,
                        $requestParser,
                        $this->createStub(ModelFactoryInterface::class)
                    )->run($request, $this->gatekeeper())
                ),
                $this->applyAPreferenceToEveryone(...),
                $this->changeTheLevelOfAPreference(...),
                fn(): bool => $this->opensThePage(ShowPreferencesAction::class),
                fn(): bool => $this->opensThePage(AdminAction::class),
                $this->exportThePreferencesOfSomeoneElse(...),
                fn(): bool => $this->withRequest(['method' => 'admin'], fn(): bool => $this->asksForTheFormToken(UpdatePreferencesAction::class))
            ),
            'admin.preferences@api' => fn(): bool => $this->agreeing(
                $this->editPreferenceOfEveryone(...),
                fn(): bool => $this->passesTheCheck($this->build(PreferenceCreate5Method::class)),
                fn(): bool => $this->passesTheCheck($this->build(PreferenceEdit5Method::class), ['all' => '1']),
                fn(): bool => $this->passesTheCheck($this->build(PreferenceCreateMethod::class)),
                fn(): bool => $this->passesTheCheck($this->build(PreferenceDeleteMethod::class))
            ),
            'admin.catalogs@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new ShowCatalogsAction($ui, $this->config, $this->createStub(BrowseFactoryInterface::class))->run($request, $this->gatekeeper())
                ),
                // the guard every catalog task inherits, through one of them
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new GarbageCollectAction($ui, $this->config)->run($request, $this->gatekeeper())
                ),
                fn(): bool => $this->asksForTheFormToken(DeleteCatalogAction::class),
                fn(): bool => $this->asksForTheFormToken(ClearStatsAction::class, ['stats' => $this->build(Stats::class)]),
                fn(): bool => $this->asksForTheFormToken(ClearNowPlayingAction::class),
                $this->flipTheStateOfACatalog(...),
                // the write behind the ajax call, which checks the level again
                fn(): bool => $this->reachesTheService(CatalogRepositoryInterface::class, 'setField', static fn(): bool => Catalog::update_enabled(false, 1)),
                // the catalog is looked up past the check, and that lookup is where the probe stops
                fn(): bool => $this->reachesTheService(
                    CatalogRepositoryInterface::class,
                    'findType',
                    fn(): mixed => $this->build(ShowCustomizeCatalogAction::class)->run($request, $this->gatekeeper())
                ),
                ...$this->pages(ShowAddCatalogAction::class, ShowClearNowPlayingAction::class, ShowClearStatsAction::class, ShowDeleteCatalogAction::class)
            ),
            'admin.catalogs@api' => fn(): bool => $this->agreeing(
                $this->addCatalogThroughApi(...),
                fn(): bool => $this->passesTheCheck($this->build(CatalogAction6Method::class)),
                fn(): bool => $this->passesTheCheck($this->build(CatalogDeleteMethod::class)),
                // version 4 reads its parameters first, so a task it does not know tells that the check let it by
                fn(): bool => $this->callPrintingApi($this->build(CatalogAction4Method::class), ['catalog' => '1', 'task' => 'none'], 'Incorrect catalog task'),
                fn(): bool => $this->passesTheCheck($this->build(CatalogAction5Method::class))
            ),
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
                ),
                ...$this->formTokens(AddHostAction::class, DeleteRecordAction::class),
                ...$this->pages(ShowAddAction::class, ShowAddAdvancedAction::class, ShowDeleteRecordAction::class, ShowEditRecordAction::class)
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
                ),
                ...$this->formTokens(
                    UninstallPluginAction::class,
                    InstallLocalplayAction::class,
                    UninstallLocalplayAction::class,
                    InstallCatalogTypeAction::class,
                    UninstallCatalogTypeAction::class
                ),
                ...$this->pages(
                    UpgradePluginAction::class,
                    ConfirmInstallCatalogType::class,
                    ConfirmInstallLocalplayAction::class,
                    ConfirmInstallPluginAction::class,
                    ConfirmUninstallCatalogType::class,
                    ConfirmUninstallLocalplayAction::class,
                    ConfirmUninstallPluginAction::class,
                    ShowCatalogTypesAction::class,
                    ShowLocalplayAction::class,
                    ShowPluginsAction::class
                )
            ),
            'admin.server@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new ShowDebugAction(
                        $this->createStub(RequestParserInterface::class),
                        $this->config,
                        $ui,
                        $this->createStub(UpdateInfoRepositoryInterface::class),
                        $this->createStub(EnvironmentInterface::class)
                    )->run($request, $this->gatekeeper())
                ),
                $this->showPhpInfo(...)
            ),
            'admin.mail@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new MailShowAction($ui, $this->config, $this->createStub(RequestParserInterface::class))->run($request, $this->gatekeeper())
                ),
                ...$this->pages(SendMailAction::class)
            ),
            'admin.localplay@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new ShowInstancesAction($this->config, $ui)->run($request, $this->gatekeeper())
                ),
                fn(): bool => $this->changeALocalplayInstance(AddInstanceAction::class),
                fn(): bool => $this->changeALocalplayInstance(UpdateInstanceAction::class),
                ...$this->pages(EditInstanceAction::class, ShowAddInstanceAction::class)
            ),
            'admin.catalog_filters@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new CatalogFilterShowAction(
                        $ui,
                        $this->config,
                        $this->createStub(CatalogFilterRepositoryInterface::class),
                        $this->createStub(UserRepositoryInterface::class)
                    )->run($request, $this->gatekeeper())
                ),
                // the guard every filter task inherits, through one of them
                ...$this->pages(ShowAddFilterAction::class)
            ),
            'admin.democratic@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): mixed => new ShowCreateAction($ui, $this->config)->run($request, $this->gatekeeper())
                ),
                // the form token is read before the level there, so it is valid and the playlist lookup tells
                fn(): bool => $this->reachesTheService(
                    DemocraticRepositoryInterface::class,
                    'findByAccessLevel',
                    fn(): mixed => $this->build(DemocraticCreateAction::class, ['requestParser' => $this->validForm()])->run($request, $this->gatekeeper())
                ),
                fn(): bool => $this->withRequest(['democratic_id' => '1'], fn(): bool => $this->reachesTheService(
                    DemocraticRepositoryInterface::class,
                    'delete',
                    fn(): mixed => $this->build(DemocraticDeleteAction::class)->run($request, $this->gatekeeper())
                )),
                ...$this->pages(DemocraticManageAction::class, ManagePlaylistsAction::class)
            ),
            'admin.index@web' => fn(): bool => $this->opensThePage(AdminIndexShowAction::class),
            'admin.licenses@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->findsTheLicense(LicenseEditAction::class),
                fn(): bool => $this->findsTheLicense(LicenseShowEditAction::class),
                ...$this->formTokens(LicenseDeleteAction::class),
                ...$this->pages(LicenseShowAction::class, LicenseShowCreateAction::class, LicenseShowDeleteAction::class, LicenseShowHiddenAction::class)
            ),
            'admin.system@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheService(
                    InstallationHelperInterface::class,
                    'generate_config',
                    fn(Stub $installationHelper): mixed => $this->build(GenerateConfigAction::class, ['installationHelper' => $installationHelper, 'configContainer' => $this->shippedConfig()])->run($request, $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheService(
                    InstallationHelperInterface::class,
                    'write_config',
                    fn(Stub $installationHelper): mixed => $this->build(WriteConfigAction::class, ['installationHelper' => $installationHelper])->run($request, $this->gatekeeper())
                ),
                ...$this->formTokens(ClearCacheAction::class, ResetDbCharsetAction::class),
                ...$this->pages(ShowClearCacheAction::class, ShowResetDbCharsetAction::class)
            ),
            'admin.rights@web' => fn(): bool => $this->opensThePage(ShowRightsAction::class, ['rightsMatrix' => new RightsMatrix(), 'rightsEvaluator' => new RightsEvaluator($this->config, new RightsMatrix()), 'preferenceHelpCatalog' => new PreferenceHelpCatalog()]),
            'admin.update@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->isLetThrough(fn(): ?ResponseInterface => $this->build(UpdateShowAction::class)->run($request, $this->gatekeeper())),
                fn(): bool => $this->reachesTheService(
                    UpdaterInterface::class,
                    'hasPendingUpdates',
                    fn(Stub $updater): mixed => $this->build(UpdateAction::class, ['updater' => $updater])->run($request, $this->gatekeeper())
                ),
                fn(): bool => $this->isLetThrough(fn(): ?ResponseInterface => $this->build(UpdatePluginsAction::class)->run($request, $this->gatekeeper())),
                fn(): bool => $this->isLetThrough(fn(): ?ResponseInterface => $this->build(UpdateClearAction::class)->run($request, $this->gatekeeper()))
            ),
            'admin.system_preferences@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->callApi($this->build(SystemPreferencesMethod::class, ['preferenceItemBuilder' => new PreferenceItemBuilder()]), []),
                fn(): bool => $this->passesTheCheck($this->build(SystemPreferenceMethod::class, ['preferenceItemBuilder' => new PreferenceItemBuilder()])),
                fn(): bool => $this->passesTheCheck($this->build(SystemPreference5Method::class)),
                fn(): bool => $this->callApi($this->build(SystemPreferences5Method::class), [])
            ),
            'admin.uploads@web' => fn(): bool => $this->opensThePage(UploadShowAction::class),
            'admin.user_activity@web' => fn(): bool => $this->viewAnswers(UserListRenderer::class . '::showActivity'),
        ];
    }

    /**
     * The catalog of a readable folder is only stored past the check
     */
    private function addCatalogThroughApi(): bool
    {
        $inserted   = false;
        $repository = $this->createStub(CatalogRepositoryInterface::class);
        $repository->method('getSubTypePaths')->willReturn([]);
        $repository->method('insertSubType')->willReturn(true);
        $repository->method('insert')->willReturnCallback(static function () use (&$inserted): int {
            $inserted = true;

            return 99;
        });
        $this->provide([CatalogRepositoryInterface::class => $repository]);

        return $this->callApi(new CatalogAddMethod($this->privilegeChecker), ['name' => 'music', 'path' => sys_get_temp_dir()]) && $inserted;
    }

    /**
     * A preference is only written for every account past the check, for the account itself otherwise
     */
    private function applyAPreferenceToEveryone(): bool
    {
        $everyone   = false;
        $repository = $this->createStub(PreferenceRepositoryInterface::class);
        $repository->method('findIdByName')->willReturn(1);
        $repository->method('hasUserPreferenceName')->willReturn(true);
        $repository->method('getLevel')->willReturn(25);
        $repository->method('updateValue')->willReturnCallback(static function (int|string $preference, mixed $value, ?int $userId) use (&$everyone): void {
            $everyone = $userId === null;
        });
        $this->provide([PreferenceRepositoryInterface::class => $repository]);

        Preference::update('theme_color', self::VIEWER, 'light', true);

        return $everyone;
    }

    /**
     * Whether the action, posted from a page of this server, asked for its form token
     *
     * @param class-string<ApplicationActionInterface> $action
     * @param array<string, mixed> $built constructor arguments by parameter name
     */
    private function asksForTheFormToken(string $action, array $built = []): bool
    {
        return $this->fromThisServer(fn(): bool => $this->reachesTheFormToken(
            fn(RequestParserInterface $requestParser): mixed => $this->build($action, [...$built, 'requestParser' => $requestParser])
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ));
    }

    /**
     * An instance posted to a controller that is not there, so that the action runs to its redirect
     *
     * @param class-string<ApplicationActionInterface> $action
     */
    private function changeALocalplayInstance(string $action): bool
    {
        $this->configure('localplay_controller', 'none');

        return $this->withRequest(['instance' => '1'], fn(): bool => $this->isLetThrough(
            fn(): ?ResponseInterface => $this->build($action)->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ));
    }

    /**
     * The level of a preference posted with the form is only stored past the check
     */
    private function changeTheLevelOfAPreference(): bool
    {
        $changed    = false;
        $repository = $this->createStub(PreferenceRepositoryInterface::class);
        $repository->method('updateLevel')->willReturnCallback(static function () use (&$changed): void {
            $changed = true;
        });
        $this->provide([PreferenceRepositoryInterface::class => $repository]);

        $this->withRequest(['level_theme_color' => '25'], fn(): mixed => $this->withPreferenceRows(
            [['id' => 1, 'name' => 'theme_color', 'category' => 'interface']],
            fn(): mixed => new PreferencesFromRequestUpdater($this->privilegeChecker)->update(self::VIEWER)
        ));

        return $changed;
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

    /**
     * The account is only stored past the check
     */
    private function createUserThroughApi(): bool
    {
        $created    = false;
        $repository = $this->createStub(UserRepositoryInterface::class);
        $repository->method('create')->willReturnCallback(static function () use (&$created): int {
            $created = true;

            return 99;
        });
        $this->provide([UserRepositoryInterface::class => $repository]);

        return $this->callApi(
            new UserCreateMethod($this->privilegeChecker, $this->createStub(UserRepositoryInterface::class)),
            ['username' => 'newcomer', 'password' => 'secret', 'email' => 'newcomer@example.com']
        ) && $created;
    }

    /**
     * The account named is only deleted past the check
     */
    private function deleteUserThroughSubsonic(): bool
    {
        $deleted = false;
        $account = $this->createPartialMock(User::class, ['delete']);
        $account->method('delete')->willReturnCallback(static function () use (&$deleted): bool {
            $deleted = true;

            return true;
        });

        $repository = $this->createStub(UserRepositoryInterface::class);
        $repository->method('findByUsername')->willReturn($account);
        $this->provide([UserRepositoryInterface::class => $repository]);

        return $this->callSubsonic(
            fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->createUserHandler($responseHandler)->deleteuser([], $viewer)
        ) && $deleted;
    }

    /**
     * A preference of every account is only written past the check
     */
    private function editPreferenceOfEveryone(): bool
    {
        $written    = false;
        $repository = $this->createStub(PreferenceRepositoryInterface::class);
        $repository->method('getStoredPreferences')->willReturn([]);
        $repository->method('getSystemDefaultPreferences')->willReturn([]);
        $repository->method('getAllPreferences')->willReturn([]);
        $repository->method('getUserPreferenceRow')->willReturn(
            ['id' => 1, 'name' => 'theme_color', 'level' => 25, 'description' => '', 'value' => 'dark', 'type' => 'string', 'category' => 'interface', 'subcategory' => '']
        );
        $repository->method('findIdByName')->willReturn(1);
        $repository->method('hasUserPreferenceName')->willReturn(true);
        $repository->method('getLevel')->willReturn(25);
        $repository->method('updateValue')->willReturnCallback(static function () use (&$written): void {
            $written = true;
        });
        $this->provide([PreferenceRepositoryInterface::class => $repository]);

        return $this->callApi(new PreferenceEditMethod($this->privilegeChecker), ['all' => '1', 'filter' => 'theme_color', 'value' => 'light']) && $written;
    }

    /**
     * The preferences of another account are only exported past the check
     */
    private function exportThePreferencesOfSomeoneElse(): bool
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['user_id' => (string) self::SOMEONE_ELSE]);

        return $this->reachesTheService(
            PreferenceExporterInterface::class,
            'export',
            fn(Stub $exporter): mixed => $this->build(ExportPreferencesAction::class, ['exporter' => $exporter])->run($request, $this->gatekeeper())
        );
    }

    /**
     * Whether the action looked the license posted up, which it does past its check
     *
     * @param class-string<ApplicationActionInterface> $action
     */
    private function findsTheLicense(string $action): bool
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(['license_id' => '1']);

        return $this->reachesTheService(
            LicenseRepositoryInterface::class,
            'findById',
            fn(Stub $licenseRepository): mixed => $this->build($action, ['licenseRepository' => $licenseRepository])->run($request, $this->gatekeeper())
        );
    }

    /**
     * The catalog whose state is flipped is only looked up past the check
     */
    private function flipTheStateOfACatalog(): bool
    {
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(static fn(string $name): string => ['action' => 'flip_state'][$name] ?? '1');

        return $this->reachesTheService(
            CatalogRepositoryInterface::class,
            'findType',
            fn(): mixed => new CatalogAjaxHandler($requestParser)->handle($this->viewer ?? new User())
        );
    }

    /**
     * A probe per action, each asking whether the action asked for its form token
     *
     * @param class-string<ApplicationActionInterface> ...$actions
     * @return list<Closure(): bool>
     */
    private function formTokens(string ...$actions): array
    {
        return array_values(array_map(fn(string $action): Closure => fn(): bool => $this->asksForTheFormToken($action), $actions));
    }

    /**
     * Whether a user handler of Subsonic or OpenSubsonic looked an account up, which it does past its check
     *
     * @param class-string $handler
     */
    private function handlesUsersThroughSubsonic(string $handler, string $method): bool
    {
        $looked     = false;
        $repository = $this->createStub(UserRepositoryInterface::class);
        $repository->method('findByUsername')->willReturnCallback(static function () use (&$looked): ?User {
            $looked = true;

            return null;
        });
        $repository->method('idByUsername')->willReturnCallback(static function () use (&$looked): int {
            $looked = true;

            return 0;
        });
        $repository->method('getValid')->willReturnCallback(static function () use (&$looked): array {
            $looked = true;

            return [];
        });
        $this->provide([UserRepositoryInterface::class => $repository]);

        $responseHandlerInterface = SubsonicResponseHandlerInterface::class;
        if ($handler === OpenSubsonicUserHandler::class) {
            $responseHandlerInterface = OpenSubsonicResponseHandlerInterface::class;
        }

        // the handler looks up an account it does not find and says so, which only happens past its check
        $passed = $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $this->build($handler, ['responseHandler' => $responseHandler, 'userRepository' => $repository])
                ->$method(['f' => 'json'], $viewer),
            pastTheCheck: [Subsonic_Api::SSERROR_DATA_NOTFOUND],
            responseHandlerInterface: $responseHandlerInterface
        );
        if ($passed && !$looked) {
            self::markTestIncomplete('the handler neither refused nor looked an account up');
        }

        return $passed;
    }

    /**
     * A probe per action, each asking whether the page of the action got as far as its header
     *
     * @param class-string<ApplicationActionInterface> ...$actions
     * @return list<Closure(): bool>
     */
    private function pages(string ...$actions): array
    {
        return array_values(array_map(fn(string $action): Closure => fn(): bool => $this->opensThePage($action), $actions));
    }

    /**
     * Whether an API method that checks before it reads its parameters got as far as asking for one
     *
     * @param array<string, mixed> $input
     */
    private function passesTheCheck(MethodInterface $method, array $input = []): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        try {
            $method->handle(
                $this->createStub(GatekeeperInterface::class),
                new Psr17Factory()->createResponse(),
                $this->createStub(ApiOutputInterface::class),
                $input,
                $this->viewer,
                8
            );
        } catch (AccessFailedException|ApiAccessDeniedException) {
            return false;
        } catch (RequestParamMissingException) {
            return true;
        }

        self::markTestIncomplete('the API method asked for no parameter after its check');
    }

    // the action reads the config file, which a checkout does not have: give it the shipped one
    private function shippedConfig(): ConfigContainerInterface
    {
        return $this->createConfiguredStub(ConfigContainerInterface::class, ['getConfigFilePath' => __DIR__ . '/../../../../config/ampache.cfg.php.dist']);
    }

    /**
     * The information page of PHP is only printed past the check
     */
    private function showPhpInfo(): bool
    {
        ob_start();
        try {
            $letThrough = $this->isLetThrough(
                fn(): ?ResponseInterface => $this->build(PhpInfoShowAction::class)->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            );
        } finally {
            $shown = (string) ob_get_clean();
        }

        return $letThrough && str_contains($shown, 'PHP Version');
    }

    /**
     * Runs with a database handle that answers every query with those rows of the preference table
     *
     * @template T
     * @param list<array<string, mixed>> $rows
     * @param Closure(): T $run
     * @return T
     */
    private function withPreferenceRows(array $rows, Closure $run): mixed
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('fetch')->willReturn(...[...$rows, false]);
        $handle = $this->createStub(PDO::class);
        $handle->method('query')->willReturn($statement);

        $database = AmpConfig::get('database_name');
        AmpConfig::set('database_name', 'probe', true);
        AmpConfig::set('dbh_probe', $handle, true);
        try {
            return $run();
        } finally {
            AmpConfig::set('dbh_probe', null, true);
            AmpConfig::set('database_name', $database, true);
        }
    }

    /**
     * Runs with those values posted, and in the request
     *
     * @template T
     * @param array<string, string> $values
     * @param Closure(): T $run
     * @return T
     */
    private function withRequest(array $values, Closure $run): mixed
    {
        $post     = $_POST;
        $request  = $_REQUEST;
        $_POST    = [...$post, ...$values];
        $_REQUEST = [...$request, ...$values];
        try {
            return $run();
        } finally {
            $_POST    = $post;
            $_REQUEST = $request;
        }
    }
}
