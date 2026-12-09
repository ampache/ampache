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
use Ampache\Gui\Preferences\PreferencePrerequisite;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Edit\EditObjectAction;
use Ampache\Module\Api\Method\Exception\AccessDeniedException as ApiAccessDeniedException;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\Check\FunctionChecker;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\Check\PrivilegeChecker;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeper;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Song\UploaderRefilingResolverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepositoryInterface;
use Closure;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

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
     * Every combination of the values the conditions of a row name, plus the other side of each switch
     *
     * @return list<array<string, string>>
     */
    private static function combinations(Right $right): array
    {
        $candidates = [];
        foreach ($right->cells as $cell) {
            foreach ((is_array($cell)) ? $cell : [] as $condition) {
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

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('provideCases')]
    public function testTheGuardDecidesWhatTheMatrixSays(string $key, RightRoleEnum $role, array $values, bool $expected): void
    {
        $this->arrange($role, $values);

        self::assertSame($expected, $this->probes()[$key]());
    }

    /**
     * What the probes of the guards one row names answer, all alike, or a failure naming the row's guards as split
     *
     * @param Closure(): bool ...$probes
     */
    protected function agreeing(Closure ...$probes): bool
    {
        $answers = array_values(array_unique(array_map(static fn(Closure $probe): bool => $probe(), $probes)));
        if (count($answers) > 1) {
            throw new LogicException('the guards of one row disagree: the row has to be split');
        }

        return $answers[0];
    }

    /**
     * True unless the method refuses the account; a missing parameter or an empty result means the rights check was passed
     *
     * @param array<string, mixed> $input
     * @param ?ApiOutputInterface $output for a method that answers a refusal with an error instead of throwing
     */
    protected function callApi(MethodInterface $method, array $input, ?ApiOutputInterface $output = null): bool
    {
        // ApiHandler answers a request without a session before any method is reached
        if (!$this->viewer instanceof User) {
            return false;
        }

        $factory = new Psr17Factory();
        try {
            $method->handle(
                $this->createStub(GatekeeperInterface::class),
                $factory->createResponse(),
                $output ?? $this->createStub(ApiOutputInterface::class),
                $input,
                $this->viewer,
                8
            );
        } catch (AccessFailedException|ApiAccessDeniedException) {
            return false;
        } catch (RequestParamMissingException|ResultEmptyException) {
            return true;
        }

        return true;
    }

    /**
     * False for nobody signed in, whom the Subsonic application answers first, and for an account the handler calls unauthorized
     *
     * Every parameter the handler checks for is given as `1`, an id or a text alike.
     *
     * @param Closure(SubsonicResponseHandlerInterface, User): mixed $run runs the handler for the viewer
     */
    protected function callSubsonic(Closure $run): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $refused         = false;
        $responseHandler = $this->createStub(SubsonicResponseHandlerInterface::class);
        $responseHandler->method('checkParameter')->willReturn('1');
        $responseHandler->method('errorOutput')->willReturnCallback(static function (array $input, int $errorCode) use (&$refused): void {
            if ($errorCode === Subsonic_Api::SSERROR_UNAUTHORIZED) {
                $refused = true;
            }
        });
        $run($responseHandler, $this->viewer);

        return !$refused;
    }

    abstract protected static function category(): RightCategoryEnum;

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
     * The owner of the item a probe acts on: the viewer in the owner column, someone else otherwise
     */
    protected function ownerId(): int
    {
        return ($this->role === RightRoleEnum::OWNER) ? self::VIEWER : self::SOMEONE_ELSE;
    }

    /**
     * A probe per right key, answering whether the guard let the current role through
     *
     * @return array<string, Closure(): bool>
     */
    abstract protected function probes(): array;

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
        $dic              = $this->createStub(ContainerInterface::class);
        // anything else a model looks up statically is a repository, whose rows have no say in the rule
        $dic->method('get')->willReturnCallback(
            fn(string $id): object => match ($id) {
                PrivilegeCheckerInterface::class => $privilegeChecker,
                FunctionCheckerInterface::class => $functionChecker,
                default => $this->createStub($id),
            }
        );

        $GLOBALS['dic']  = $dic;
        $GLOBALS['user'] = $this->viewer;
    }
}
