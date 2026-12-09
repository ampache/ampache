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
use Ampache\Config\ConfigContainer;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Gui\Preferences\PreferencePrerequisite;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Edit\EditObjectAction;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Jellyfin\JellyfinUserPolicy;
use Ampache\Module\Api\Method\Exception\AccessDeniedException as ApiAccessDeniedException;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\FunctionChecker;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\Check\PrivilegeChecker;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Authorization\GatekeeperFactoryInterface;
use Ampache\Module\Authorization\GuiGatekeeper;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Song\UploaderRefilingResolverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepositoryInterface;
use Closure;
use DI\Container;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/**
 * Runs every row of one category of the rights matrix against the real guard behind it.
 *
 * Each role is tried with every combination of the settings its row cites. A probe builds the request the guard
 * expects, with stubs only where the guard reaches past the rule itself (a repository, the page output), and answers
 * whether the guard let it through. The privilege and function checkers, the gatekeeper and the config container
 * are the real ones, fed by the role's account and the settings, so the decision under test is the production one.
 */
abstract class AbstractRightsProbeTestCase extends TestCase
{
    /** why a view building a whole row of a list, template included, is left to the test of its page */
    protected const string RENDERS_A_ROW = 'renders a whole row of the list, template included, from the item it is handed';

    protected const int SOMEONE_ELSE = 7;
    protected const int VIEWER       = 42;

    protected ConfigContainer $config;
    protected FunctionChecker $functionChecker;
    protected PrivilegeChecker $privilegeChecker;
    protected RightRoleEnum $role;
    protected ?User $viewer = null;

    /** @var list<string> */
    private array $configured = [];

    /**
     * @return iterable<string, array{string, RightRoleEnum, array<string, string>, bool}>
     */
    public static function provideCases(): iterable
    {
        $evaluator = new RightsEvaluator(new ConfigContainer([]), new RightsMatrix());
        foreach (new RightsMatrix()->byCategory(static::category()) as $right) {
            if (in_array($right->key(), static::unprobed(), true)) {
                continue;
            }

            foreach (self::combinations($right) as $values) {
                foreach (RightRoleEnum::columns() as $role) {
                    $settings = [];
                    foreach ($values as $setting => $value) {
                        $settings[] = $setting . '=' . $value;
                    }

                    yield sprintf('%s, %s %s', $right->key(), $role->value, implode(' ', $settings)) => [
                        $right->key(),
                        $role,
                        $values,
                        $evaluator->refusal($right, $role, $values) === null,
                    ];
                }
            }
        }
    }

    /**
     * The views of the interface that cannot be called on their own in a unit test, with the reason
     *
     * @return array<string, string>
     */
    protected static function interfaceUnprobed(): array
    {
        return [];
    }

    /**
     * The guards a probed row names that its probe cannot run, by row key and `Class::method`, with the reason
     *
     * @return array<string, array<string, string>>
     */
    protected static function unprobedGuards(): array
    {
        return [];
    }

    /**
     * Every combination of the values the conditions of a row name, plus the other side of each switch
     *
     * @return list<array<string, string>>
     */
    private static function combinations(Right $right): array
    {
        $candidates = [];
        foreach ($right->conditions() as $condition) {
            $tried = [$condition[2] ?? ''];
            if ($condition[1] === PreferencePrerequisite::IS_ON) {
                $tried = ['1', '0'];
            }

            // level 0 lets nobody or everybody in, unless the row says the guard is not tested there
            if (Right::isLevel($condition) && $right->untested === '') {
                $tried[] = '0';
            }

            $candidates[$condition[0]] = array_values(array_unique([...$candidates[$condition[0]] ?? [], ...$tried]));
        }

        $combinations = [[]];
        foreach ($candidates as $setting => $tried) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($tried as $value) {
                    $next[] = [...$combination, $setting => $value];
                }
            }

            $combinations = $next;
        }

        return $combinations;
    }

    /**
     * A role and settings, and what the row says the view should do for them
     *
     * @param array<string, string> $values
     */
    private static function describeCase(RightRoleEnum $role, array $values, bool $expected): string
    {
        $case = $role->value;
        foreach ($values as $setting => $value) {
            $case .= ' ' . $setting . '=' . $value;
        }

        $verdict = 'hidden but allowed';
        if (!$expected) {
            $verdict = 'shown but refused';
        }

        return $case . ': ' . $verdict;
    }

    public function testEveryRightOfTheCategoryIsProbed(): void
    {
        $keys = [];
        foreach (new RightsMatrix()->byCategory(static::category()) as $right) {
            $keys[] = $right->key();
        }

        $covered = [...array_keys($this->probes()), ...static::unprobed()];
        sort($keys);
        sort($covered);

        // a row with neither a probe nor the reason it has none would be written without anything checking it
        self::assertSame($keys, $covered);
        self::assertSame([], array_intersect(array_keys($this->probes()), static::unprobed()));
        foreach (new RightsMatrix()->byCategory(static::category()) as $right) {
            if (in_array($right->key(), static::unprobed(), true)) {
                self::assertNotSame('', $right->untested, $right->key() . ' has no probe, its row must say why');
            }
        }
    }

    public function testEveryUnprobedGuardIsOneTheRowNames(): void
    {
        $stale = [];
        foreach (static::unprobedGuards() as $key => $guards) {
            $named = [];
            foreach (new RightsMatrix()->byCategory(static::category()) as $right) {
                if ($right->key() === $key) {
                    $named = $right->guards;
                }
            }

            foreach ($guards as $guard => $reason) {
                if (!in_array($guard, $named, true) || $reason === '') {
                    $stale[] = $key . ' ' . $guard;
                }
            }
        }

        // a reason left behind by a guard the row no longer names would excuse nothing
        self::assertSame([], $stale);
    }

    public function testEveryViewOfTheInterfaceIsProbed(): void
    {
        $views = [];
        foreach (new RightsMatrix()->byCategory(static::category()) as $right) {
            $views = [...$views, ...$right->interface];
        }

        // a view left out of the probes says why, and only while the matrix still cites it
        self::assertSame([], array_diff(array_keys(static::interfaceUnprobed()), $views));
        self::assertSame([], array_diff(array_map(static fn(string $key): string => preg_replace('/^\\S+ /', '', $key) ?? $key, array_keys($this->interfaceProbes())), $views));
        self::assertNotContains('', static::interfaceUnprobed());
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('provideCases')]
    public function testTheGuardDecidesWhatTheMatrixSays(string $key, RightRoleEnum $role, array $values, bool $expected): void
    {
        $this->arrange($role, $values);

        $watched = [];
        if (extension_loaded('pcov') && ini_get('pcov.enabled') === '1') {
            $watched = $this->watchedGuards($key);
        }

        if ($watched === []) {
            self::assertSame($expected, $this->probes()[$key]());

            return;
        }

        \pcov\clear();
        \pcov\start();
        try {
            $answer = $this->probes()[$key]();
        } finally {
            \pcov\stop();
        }

        self::assertSame($expected, $answer);
        if (!$answer) {
            // a refused account may stop at the first door, before the others
            return;
        }

        // an account let through went past every door the row names: one the probe never entered is untested
        $entered = \pcov\collect(\pcov\inclusive, array_values(array_unique(array_column($watched, 0))));
        $missed  = [];
        foreach ($watched as $guard => [$file, $first, $last]) {
            $hits = array_filter(
                $entered[$file] ?? [],
                static fn(int $hit, int $line): bool => $hit > 0 && $line >= $first && $line <= $last,
                ARRAY_FILTER_USE_BOTH
            );
            if ($hits === []) {
                $missed[] = $guard;
            }
        }

        self::assertSame([], $missed, 'guards of ' . $key . ' the probe never ran; probe them or list them in unprobedGuards()');
    }

    /**
     * Every view of the interface against the cells of its row, with the role and settings it gets wrong
     */
    public function testTheInterfaceShowsWhatTheMatrixSays(): void
    {
        // a view hiding what the row allows, or offering what it refuses, sends the account to a dead end
        self::assertSame([], $this->interfaceReport());
    }

    /**
     * What the probes of the guards one row names answer, all alike, or a failure when two doors of the code disagree
     *
     * @param Closure(): bool ...$probes
     */
    protected function agreeing(Closure ...$probes): bool
    {
        $answers = [];
        foreach (array_values($probes) as $at => $probe) {
            // each door starts from the case as arrange() left it, whatever the one before swapped or configured
            $dic    = $GLOBALS['dic'];
            $config = AmpConfig::get_all();
            try {
                $answers[$at + 1] = $probe();
            } finally {
                $GLOBALS['dic'] = $dic;
                foreach (array_keys(AmpConfig::get_all()) as $name) {
                    AmpConfig::set($name, $config[$name] ?? null, true);
                }
            }
        }

        if (count(array_unique($answers)) > 1) {
            $said = [];
            foreach ($answers as $door => $answer) {
                $verdict = 'refuses';
                if ($answer) {
                    $verdict = 'lets through';
                }

                $said[] = 'door ' . $door . ' ' . $verdict;
            }

            self::fail('the guards of one row disagree: the code checks this right differently at two of its doors (' . implode(', ', $said) . ', in the order of the probe)');
        }

        return reset($answers);
    }

    /**
     * The class built with the real gatekeeper, checkers and config, the arguments `$built` names, and stubs
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $built constructor arguments by parameter name
     * @return T
     */
    protected function build(string $class, array $built = []): object
    {
        $reflection = new ReflectionClass($class);
        $arguments  = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $arguments[] = $built[$parameter->getName()] ?? $this->standIn($parameter);
        }

        return $reflection->newInstanceArgs($arguments);
    }

    /**
     * True once the method ran to its end, false when it refuses the account; any other error leaves the case
     * incomplete, since the method may have stopped before its check
     *
     * @param array<string, mixed> $input
     * @param ?ApiOutputInterface $output for a method that answers a refusal with an error of its own; it then judges
     * every error itself
     */
    protected function callApi(MethodInterface $method, array $input, ?ApiOutputInterface $output = null): bool
    {
        // ApiHandler answers a request without a session before any method is reached
        if (!$this->viewer instanceof User) {
            return false;
        }

        $errors = [];
        if ($output === null) {
            $output = $this->createStub(ApiOutputInterface::class);
            $output->method('error')->willReturnCallback(static function (int $version, int $code, string $message) use (&$errors): string {
                $errors[$code] = $message;

                return '';
            });
        }

        $factory = new Psr17Factory();
        try {
            $method->handle(
                $this->createStub(GatekeeperInterface::class),
                $factory->createResponse(),
                $output,
                $input,
                $this->viewer,
                8
            );
        } catch (AccessFailedException|ApiAccessDeniedException) {
            return false;
        } catch (RequestParamMissingException|ResultEmptyException $error) {
            self::markTestIncomplete('the API method stopped before its check could be told apart: ' . $error->getMessage());
        }

        if (isset($errors[ErrorCodeEnum::ACCESS_DENIED]) || isset($errors[ErrorCodeEnum::FAILED_ACCESS_CHECK])) {
            return false;
        }

        if ($errors !== []) {
            self::markTestIncomplete('the API method answered an error that is no refusal: ' . implode(', ', array_keys($errors)) . ' ' . implode(' / ', $errors));
        }

        return true;
    }

    /**
     * True once a method of API 3 or 4, which prints its answer, refusals included, went past its check, false when
     * it refused the account; with `$pastTheCheck`, an answer without that text leaves the case incomplete
     *
     * @param array<string, mixed> $input
     */
    protected function callPrintingApi(MethodInterface $method, array $input, string $pastTheCheck = ''): bool
    {
        $passed  = false;
        $printed = $this->printed(function () use ($method, $input, &$passed): void {
            $passed = $this->callApi($method, ['api_format' => 'json', 'auth' => '', ...$input]);
        });

        if (!$passed || str_contains($printed, 'does not have access') || str_contains($printed, 'Access Denied')) {
            return false;
        }

        if ($pastTheCheck !== '' && !str_contains($printed, $pastTheCheck)) {
            self::markTestIncomplete('the API method answered something else: ' . $printed);
        }

        return true;
    }

    /**
     * False for nobody signed in, whom the Subsonic application turns away first, and for an account refused with
     * SSERROR_UNAUTHORIZED or one of `$refusals`; any other error leaves the case incomplete, since the handler may
     * have stopped before its check
     *
     * @param Closure(OpenSubsonicResponseHandlerInterface&SubsonicResponseHandlerInterface, User): mixed $run runs
     * the handler for the viewer
     * @param ?array<string, string> $input the parameters the handler finds, every one it checks for given as `1`
     * when null
     * @param list<int> $refusals the errors of a refused account, besides SSERROR_UNAUTHORIZED
     * @param list<int> $pastTheCheck the errors a handler answers once past its check, which are no refusal
     * @param class-string<OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface> $responseHandlerInterface
     */
    protected function callSubsonic(
        Closure $run,
        ?array $input = null,
        array $refusals = [],
        array $pastTheCheck = [],
        string $responseHandlerInterface = SubsonicResponseHandlerInterface::class,
    ): bool {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $parameters = static fn(): string => '1';
        if ($input !== null) {
            $parameters = static fn(array $given, string $parameter): string|false => $input[$parameter] ?? false;
        }

        $errors          = [];
        $responseHandler = $this->createStub($responseHandlerInterface);
        $responseHandler->method('checkParameter')->willReturnCallback($parameters);
        $responseHandler->method('errorOutput')->willReturnCallback(static function (array $given, int $errorCode) use (&$errors): void {
            $errors[] = $errorCode;
        });
        $run($responseHandler, $this->viewer);

        if (array_intersect([Subsonic_Api::SSERROR_UNAUTHORIZED, ...$refusals], $errors) !== []) {
            return false;
        }

        if (array_diff($errors, $pastTheCheck) !== []) {
            self::markTestIncomplete('the Subsonic handler answered an error that is no refusal: ' . implode(', ', $errors));
        }

        return true;
    }

    abstract protected static function category(): RightCategoryEnum;

    /**
     * Sets a config key for the current case only, the way arrange() sets the ones of the row
     */
    protected function configure(string $name, string $value): void
    {
        AmpConfig::set($name, $value, true);
        $this->configured[] = $name;
    }

    /**
     * Saves the edit dialog of a song uploaded by the item owner of the role, the way the dialog posts it
     *
     * The refiling resolver is stubbed to accept the posted artist: it stands for one the uploader owns.
     *
     * @param array<string, string> $posted
     * @return ?array<array-key, mixed> what reached Song::update(), or null when the edit was refused
     */
    protected function editSong(array $posted): ?array
    {
        $saved = null;
        $song  = $this->createStub(Song::class);
        $song->method('get_user_owner')->willReturn($this->ownerId());
        $song->method('update')->willReturnCallback(static function (array $data) use (&$saved): int {
            $saved = $data;

            return 1;
        });

        $this->saveTheEditDialog('song_row', $song, $posted);

        return $saved;
    }

    /**
     * Runs a web action as a request from a page of this server, whatever web path an earlier test left behind
     *
     * @template T
     * @param Closure(): T $run
     * @return T
     */
    protected function fromThisServer(Closure $run): mixed
    {
        $webPath = AmpConfig::get_web_path();
        $referer = $_SERVER['HTTP_REFERER'] ?? null;
        AmpConfig::set('web_path', 'https://music.example', true);
        $_SERVER['HTTP_REFERER'] = 'https://music.example/index.php';
        try {
            return $run();
        } finally {
            AmpConfig::set('web_path', $webPath, true);
            $_SERVER['HTTP_REFERER'] = $referer;
        }
    }

    protected function gatekeeper(): GuiGatekeeper
    {
        return new GuiGatekeeper($this->privilegeChecker, $this->config);
    }

    /**
     * What the interface checks of a page answer, by level, the page stopped at the check of `$stopAt`, or at its
     * first check when none is given
     *
     * @param Closure(GuiGatekeeperInterface): mixed $run runs the page with the gatekeeper given
     * @return array<int, bool>
     */
    protected function interfaceChecks(Closure $run, ?AccessLevelEnum $stopAt = null): array
    {
        $real       = $this->gatekeeper();
        $answers    = [];
        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($real->getUser());
        $gatekeeper->method('getUserId')->willReturn($real->getUserId());
        $gatekeeper->method('mayAccess')->willReturnCallback(static function (AccessTypeEnum $type, AccessLevelEnum $level) use ($real, $stopAt, &$answers): bool {
            $answers[$level->value] = $real->mayAccess($type, $level);
            if (!$stopAt instanceof AccessLevelEnum || $level === $stopAt) {
                throw new LogicException('stopped at the check');
            }

            return $answers[$level->value];
        });

        ob_start();
        try {
            $run($gatekeeper);
        } catch (LogicException) {
            // the page stopped at its check
        } finally {
            ob_end_clean();
        }

        return $answers;
    }

    /**
     * The views whose method needs more than the generic probe of viewAnswers(), by `Class::method`, or by the key of
     * the row and `Class::method` for a view that answers several rows
     *
     * @return array<string, Closure(): bool>
     */
    protected function interfaceProbes(): array
    {
        return [];
    }

    /**
     * False when the web action turns the account away, true once it ran to its end
     *
     * @param Closure(): mixed $run runs the action
     */
    protected function isLetThrough(Closure $run): bool
    {
        try {
            $run();
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    /**
     * What the policy Jellyfin hands its clients says of one flag, for the account signed in
     */
    protected function jellyfinPolicySays(string $flag): bool
    {
        return $this->viewer instanceof User && JellyfinUserPolicy::build($this->viewer)[$flag] === true;
    }

    /**
     * Whether a page offers the action, as its first interface check answers; the page is stopped there
     *
     * @param Closure(GuiGatekeeperInterface): mixed $run runs the page with the gatekeeper given
     */
    protected function offersIt(Closure $run): bool
    {
        $answers = $this->interfaceChecks($run);
        if ($answers === []) {
            throw new LogicException('the page made no interface check');
        }

        return reset($answers);
    }

    /**
     * Whether the page of a web action got as far as its header, the action built as viewAnswers() builds a view
     *
     * @param class-string<ApplicationActionInterface> $action
     * @param array<string, mixed> $built constructor arguments by parameter name
     */
    protected function opensThePage(string $action, array $built = []): bool
    {
        return $this->reachesTheHeader(
            fn(UiInterface $ui): ?ResponseInterface => $this->build($action, [...$built, 'ui' => $ui])
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        );
    }

    /**
     * The owner of the item a probe acts on: the viewer in the owner column, someone else otherwise
     */
    protected function ownerId(): int
    {
        $ownerId = self::SOMEONE_ELSE;
        if ($this->role === RightRoleEnum::OWNER) {
            $ownerId = self::VIEWER;
        }

        return $ownerId;
    }

    /**
     * Everything the call prints, with every buffer it leaves open closed, even when it closes one itself as API 3
     * and 4 do
     *
     * @param Closure(): mixed $run
     */
    protected function printed(Closure $run): string
    {
        $level = ob_get_level();
        // the second buffer stands for the one the method closes, which ApiHandler opened
        ob_start();
        ob_start();
        $printed = '';
        try {
            $run();
        } finally {
            while (ob_get_level() > $level) {
                $printed = ob_get_clean() . $printed;
            }
        }

        return $printed;
    }

    /**
     * A probe per right key, answering whether the guard let the current role through
     *
     * @return array<string, Closure(): bool>
     */
    abstract protected function probes(): array;

    /**
     * Hands the models that look services up statically the ones given, every other lookup left as it was
     *
     * No plugin is built: a plugin comes from make(), which hands out none. arrange() puts the container back.
     *
     * @param array<string, object> $services
     */
    protected function provide(array $services): void
    {
        /** @var ContainerInterface $dic */
        $dic      = $GLOBALS['dic'];
        $provider = $this->createStub(Container::class);
        $provider->method('get')->willReturnCallback(static fn(string $id): mixed => $services[$id] ?? $dic->get($id));
        $provider->method('make')->willReturn(null);
        $GLOBALS['dic'] = $provider;
    }

    /**
     * Whether the action asked for its form token: the last thing asked, and only of an account the rule lets through
     *
     * @param Closure(RequestParserInterface): mixed $run runs the action with the request parser given
     */
    protected function reachesTheFormToken(Closure $run): bool
    {
        $asked         = false;
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('verifyForm')->willReturnCallback(static function () use (&$asked): bool {
            $asked = true;

            return false;
        });

        try {
            $run($requestParser);
        } catch (AccessDeniedException) {
            return $asked;
        }

        return $asked;
    }

    /**
     * Whether the page got as far as its header, where it is stopped before anything reads the database
     *
     * @param Closure(UiInterface): mixed $run runs the action with the page output given
     */
    protected function reachesTheHeader(Closure $run): bool
    {
        $reached = false;
        $ui      = $this->createStub(UiInterface::class);
        $ui->method('showHeader')->willReturnCallback(static function () use (&$reached): void {
            $reached = true;

            throw new LogicException('stopped at the header');
        });

        try {
            $run($ui);
        } catch (AccessDeniedException|LogicException) {
            return $reached;
        }

        return $reached;
    }

    /**
     * Whether the action called that method of a service, stopped there; the service is handed to `$run` and to
     * the models that look it up statically
     *
     * @param class-string $service
     * @param Closure(Stub): mixed $run
     */
    protected function reachesTheService(string $service, string $method, Closure $run): bool
    {
        $reached = false;
        $stub    = $this->createStub($service);
        $stub->method($method)->willReturnCallback(static function () use (&$reached): never {
            $reached = true;

            throw new LogicException('stopped past the check');
        });
        $this->provide([$service => $stub]);

        try {
            $run($stub);
        } catch (AccessDeniedException) {
            return $reached;
        } catch (LogicException $error) {
            if (!$reached) {
                throw $error;
            }
        }

        return $reached;
    }

    /**
     * Saves the edit dialog of an item, the way the dialog posts it; true unless it was refused
     *
     * @param array<string, string> $posted
     */
    protected function saveTheEditDialog(string $type, library_item $item, array $posted = []): bool
    {
        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($item);

        $resolver = $this->createStub(UploaderRefilingResolverInterface::class);
        $resolver->method('resolve')->willReturnCallback(
            static fn(Song $song, int $userId, array $requested): array => (isset($requested['artist'])) ? ['artist' => (int) $requested['artist']] : []
        );

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['type' => $type, 'id' => '1']);
        $request->method('getParsedBody')->willReturn(['id' => '1', ...$posted]);

        $factory = new Psr17Factory();

        return new EditObjectAction(
            $this->config,
            $this->createStub(LabelRepositoryInterface::class),
            $loader,
            new NullLogger(),
            $factory,
            $this->createStub(ShareRepositoryInterface::class),
            $this->createStub(BrowseFactoryInterface::class),
            $factory,
            $resolver
        )->run($request, $this->gatekeeper()) !== null;
    }

    protected function tearDown(): void
    {
        foreach ($this->configured as $name) {
            AmpConfig::set($name, null, true);
            database_object::remove_from_cache('get_by_user-' . $name);
        }
    }

    /**
     * The rows whose guard cannot be reached from a unit test; the matrix row says why
     *
     * @return list<string>
     */
    abstract protected static function unprobed(): array;

    /**
     * A request parser whose form token is valid, so that only the rights check can turn the action away
     */
    protected function validForm(): RequestParserInterface&Stub
    {
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('verifyForm')->willReturn(true);

        return $requestParser;
    }

    /**
     * What a view method answers, the view built with the real gatekeeper, checkers and config
     *
     * Anything else the view is built with is a stub, unless `$built` names the parameter; an item it is built with
     * exists and is owned by ownerId().
     *
     * @param array<string, mixed> $built constructor arguments by parameter name
     * @param list<mixed> $given the arguments of the method
     */
    protected function viewAnswers(string $view, array $built = [], array $given = []): bool
    {
        [$class, $method] = explode('::', $view);

        $answer = new ReflectionMethod($class, $method)->invoke($this->build($class, $built), ...$given);
        if (!is_bool($answer)) {
            throw new LogicException($view . ' does not answer yes or no: give it a probe or say why it has none');
        }

        return $answer;
    }

    /**
     * Runs with that row of a table in the object cache, where a model reads it before the database, id 1 unless given
     *
     * The database handle is a stub refusing every query, so that the table name is escaped as with a server and any
     * other row is missing.
     *
     * @template T
     * @param array<string, mixed> $row
     * @param Closure(): T $run
     * @return T
     */
    protected function withRow(string $table, array $row, Closure $run): mixed
    {
        $row    = ['id' => 1, ...$row];
        $handle = $this->createStub(PDO::class);
        $handle->method('quote')->willReturnCallback(static fn(string $value): string => "'" . addslashes($value) . "'");
        $handle->method('prepare')->willThrowException(new PDOException('no database in a unit test'));
        $handle->method('query')->willThrowException(new PDOException('no database in a unit test'));

        $database = AmpConfig::get('database_name');
        AmpConfig::set('database_name', 'probe', true);
        AmpConfig::set('dbh_probe', $handle, true);
        database_object::add_to_cache($table, $row['id'], $row);
        try {
            return $run();
        } finally {
            database_object::remove_from_cache($table, $row['id']);
            AmpConfig::set('dbh_probe', null, true);
            AmpConfig::set('database_name', $database, true);
        }
    }

    /**
     * Signs the role in, puts the settings where both the static and the injected config read them, and
     * registers the real checkers in the container the static `Access` calls go through.
     *
     * @param array<string, string> $values
     */
    private function arrange(RightRoleEnum $role, array $values): void
    {
        foreach ($values as $setting => $value) {
            $name = RightsEvaluator::settingKey($setting);
            AmpConfig::set($name, $value, true);
            $this->configured[] = $name;

            // a guard reading the preference of an account gets the same value, the system one under user -1
            if (!PreferencePrerequisite::isConfigKey($setting)) {
                database_object::add_to_cache('get_by_user-' . $name, self::VIEWER, [$value]);
                database_object::add_to_cache('get_by_user-' . $name, -1, [$value]);
            }
        }

        $this->role   = $role;
        $this->viewer = null;
        if ($role !== RightRoleEnum::ANONYMOUS) {
            $this->viewer           = new User();
            $this->viewer->id       = self::VIEWER;
            $this->viewer->access   = $role->level()->value;
            $this->viewer->username = 'viewer';
        }

        $viewer       = $this->viewer;
        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createUser')->willReturnCallback(
            static fn(?int $userId): User => ($viewer instanceof User && $userId === self::VIEWER) ? $viewer : new User()
        );

        $this->config           = new ConfigContainer([]);
        $this->privilegeChecker = new PrivilegeChecker($this->config, $modelFactory);
        $this->functionChecker  = new FunctionChecker($this->config, new NullLogger());

        $privilegeChecker = $this->privilegeChecker;
        $functionChecker  = $this->functionChecker;
        $dic              = $this->createStub(Container::class);
        // anything else a model looks up statically is a repository, whose rows have no say in the rule
        $dic->method('get')->willReturnCallback(
            fn(string $id): object => match ($id) {
                PrivilegeCheckerInterface::class => $privilegeChecker,
                FunctionCheckerInterface::class => $functionChecker,
                default => $this->createStub($id),
            }
        );
        // no plugin is built: a plugin comes from make()
        $dic->method('make')->willReturn(null);

        $GLOBALS['dic']  = $dic;
        $GLOBALS['user'] = $this->viewer;
    }

    /**
     * The cases each view of the interface gets wrong, by view and row, leaving out the views that get none
     *
     * @return array<string, list<string>>
     */
    private function interfaceReport(): array
    {
        $evaluator = new RightsEvaluator(new ConfigContainer([]), new RightsMatrix());
        $report    = [];
        foreach (new RightsMatrix()->byCategory(static::category()) as $right) {
            foreach ($right->interface as $view) {
                if (array_key_exists($view, static::interfaceUnprobed())) {
                    continue;
                }

                $wrong = [];
                foreach (self::combinations($right) as $values) {
                    foreach (RightRoleEnum::columns() as $role) {
                        $this->arrange($role, $values);
                        $probe    = $this->interfaceProbes()[$right->key() . ' ' . $view] ?? $this->interfaceProbes()[$view] ?? fn(): bool => $this->viewAnswers($view);
                        $expected = $evaluator->refusal($right, $role, $values) === null;
                        if ($probe() !== $expected) {
                            $wrong[] = self::describeCase($role, $values, $expected);
                        }

                        $this->tearDown();
                    }
                }

                if ($wrong !== []) {
                    $report[substr($view, strlen('Ampache\\')) . ' for ' . $right->key()] = $wrong;
                }
            }
        }

        return $report;
    }

    /**
     * What a view is built with for one parameter of its constructor
     */
    private function standIn(ReflectionParameter $parameter): mixed
    {
        // of a union, the first type stands for the others
        $type = $parameter->getType();
        if ($type instanceof ReflectionUnionType) {
            $type = $type->getTypes()[0];
        }

        if (!$type instanceof ReflectionNamedType) {
            throw new LogicException($parameter->getName() . ' has no type a view probe can build');
        }

        $gatekeeperFactory = $this->createStub(GatekeeperFactoryInterface::class);
        $gatekeeperFactory->method('createGuiGatekeeper')->willReturn($this->gatekeeper());

        // whether a type can be zipped is a setting of its own, which the row of batch downloads reads already
        $zipHandler = $this->createStub(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);

        $given = match ($type->getName()) {
            'string' => '',
            'int' => 0,
            'bool' => false,
            'array' => [],
            ConfigContainerInterface::class => $this->config,
            GuiGatekeeperInterface::class => $this->gatekeeper(),
            GatekeeperFactoryInterface::class => $gatekeeperFactory,
            PrivilegeCheckerInterface::class => $this->privilegeChecker,
            FunctionCheckerInterface::class => $this->functionChecker,
            ZipHandlerInterface::class => $zipHandler,
            ResponseFactoryInterface::class, StreamFactoryInterface::class => new Psr17Factory(),
            default => null,
        };
        if ($given !== null || $type->isBuiltin()) {
            return $given;
        }

        if (enum_exists($type->getName())) {
            return $type->getName()::cases()[0];
        }

        $item = $this->createStub($type->getName());
        if (method_exists($item, 'getId')) {
            $item->method('getId')->willReturn(1);
        }
        if (method_exists($item, 'get_user_owner')) {
            $item->method('get_user_owner')->willReturn($this->ownerId());
        }
        if (property_exists($item, 'user')) {
            $item->user = $this->ownerId();
        }

        return $item;
    }

    /**
     * The guards of a probed row its probe has to enter, by `Class::method`, with their file and lines
     *
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    private function watchedGuards(string $key): array
    {
        $watched = [];
        foreach (new RightsMatrix()->byCategory(static::category()) as $right) {
            if ($right->key() !== $key) {
                continue;
            }

            foreach ($right->guards as $guard) {
                if (isset(static::unprobedGuards()[$key][$guard])) {
                    continue;
                }

                [$class, $method] = explode('::', $guard);
                $reflection       = new ReflectionMethod($class, $method);
                $watched[$guard]  = [(string) $reflection->getFileName(), (int) $reflection->getStartLine(), (int) $reflection->getEndLine()];
            }
        }

        return $watched;
    }
}
