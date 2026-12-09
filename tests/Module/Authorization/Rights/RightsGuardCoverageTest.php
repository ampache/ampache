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

use Ampache\Gui\Preferences\PreferenceCollector;
use Ampache\Module\Api\Api;
use Ampache\Module\Api\Api4;
use Ampache\Module\Api\Api5;
use Ampache\Module\Api\Api6;
use Ampache\Module\Api\ApiMessage;
use Ampache\Module\Api\Method\PreferenceItemBuilder;
use Ampache\Module\Authorization\Check\PrivilegeChecker;
use Ampache\Module\Authorization\GuiGatekeeper;
use Ampache\Module\Cli\AdminUpdateUserCommand;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;

/**
 * The other way round from the probes: every method of the code that checks a level or a function names a row of
 * the matrix, so a new guarded action, page or button cannot be added without saying which right it serves.
 */
class RightsGuardCoverageTest extends TestCase
{
    /** what a level read straight off `$user->access` is compared with */
    private const array COMPARISONS = ['<', '>', T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL];
    /** what the gatekeepers are called by, after an object operator */
    private const array GATEKEEPER_CALLS = ['mayAccess', 'mayAdminister', 'mayEditUpload'];

    /**
     * Each guard cited for an action or the interface, also under the class or trait declaring it, where the scan finds it
     *
     * @return list<string>
     */
    private static function citedMethods(): array
    {
        $cited = [];
        foreach (new RightsMatrix()->all() as $right) {
            foreach ([...$right->guards, ...$right->interface] as $guard) {
                [$class, $method] = explode('::', $guard);
                $reflection       = new ReflectionMethod($class, $method);
                $declaring        = $reflection->getDeclaringClass();

                $cited[] = $guard;
                $cited[] = $declaring->getName() . '::' . $method;
                foreach ($declaring->getTraits() as $trait) {
                    if ($trait->hasMethod($method) && $trait->getMethod($method)->getFileName() === $reflection->getFileName()) {
                        $cited[] = $trait->getName() . '::' . $method;
                    }
                }
            }
        }

        return array_values(array_unique($cited));
    }

    /**
     * Every `Class::method` of src/ calling a gatekeeper, `Access::check()`, `Access::check_function()`, an API
     * `check_access()`, the privilege or function checker, `has_access()` with a level, or comparing `->access`.
     *
     * @return array<string, true>
     */
    private static function guardedMethods(): array
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../../src'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                static fn(array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ));
            foreach (self::methodsCallingAGuard($tokens) as $method) {
                $found[$method] = true;
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<string>
     */
    private static function methodsCallingAGuard(array $tokens): array
    {
        $found     = [];
        $namespace = '';
        $class     = null;
        $method    = null;
        $depth     = 0;
        $classAt   = 0;
        $methodAt  = 0;
        $text      = static fn(int $at): string => is_array($tokens[$at] ?? null) ? $tokens[$at][1] : (string) ($tokens[$at] ?? '');
        $kind      = static fn(int $at): int|string => is_array($tokens[$at] ?? null) ? $tokens[$at][0] : (string) ($tokens[$at] ?? '');
        foreach (array_keys($tokens) as $at) {
            $token = $kind($at);
            if ($token === T_NAMESPACE) {
                $namespace = $text($at + 1);
            } elseif (in_array($token, [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true) && $class === null && $kind($at - 1) !== T_DOUBLE_COLON && $kind($at + 1) === T_STRING) {
                $class   = $namespace . '\\' . $text($at + 1);
                $classAt = $depth;
            } elseif ($token === T_FUNCTION && $class !== null && $method === null && $depth === $classAt + 1) {
                $method   = $text($at + 1) === '&' ? $text($at + 2) : $text($at + 1);
                $methodAt = $depth;
            } elseif ($token === ';' && $method !== null && $depth === $methodAt) {
                // an abstract or interface method has no body: the next method would be read as part of it
                $method = null;
            } elseif (in_array($token, ['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                ++$depth;
            } elseif ($token === '}') {
                --$depth;
                if ($method !== null && $depth === $methodAt) {
                    $method = null;
                }
                if ($class !== null && $depth === $classAt) {
                    $class = null;
                }
            } elseif ($method !== null && $token === T_OBJECT_OPERATOR && $text($at + 1) === 'access' && (in_array($kind($at + 2), self::COMPARISONS, true) || in_array($kind($at - 2), self::COMPARISONS, true))) {
                $found[] = ltrim($class ?? '', '\\') . '::' . $method;
            } elseif ($method !== null && ($kind($at + 2) === '(' || $kind($at + 3) === '(')) {
                $isGuard = match (true) {
                    $token === T_OBJECT_OPERATOR => in_array($text($at + 1), self::GATEKEEPER_CALLS, true)
                        || ($text($at + 1) === 'has_access' && $text($at + 3) === 'AccessLevelEnum'),
                    $token === T_STRING && $kind($at + 1) === T_DOUBLE_COLON => ($text($at) === 'Access' && in_array($text($at + 2), ['check', 'check_function'], true))
                        || (preg_match('/^Api\d*$/', $text($at)) === 1 && $text($at + 2) === 'check_access'),
                    in_array($token, [T_STRING, T_VARIABLE], true) => in_array(ltrim($text($at), '$'), ['privilegeChecker', 'functionChecker'], true)
                        && $kind($at + 1) === T_OBJECT_OPERATOR
                        && $text($at + 2) === 'check',
                    default => false,
                };
                if ($isGuard) {
                    $found[] = ltrim($class ?? '', '\\') . '::' . $method;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The checks every guard is built on, which hold no right of their own.
     *
     * @return array<string, string>
     */
    private static function notARight(): array
    {
        $apiCheck        = 'the check every API method calls with its own level';
        $preferenceLevel = 'the level each preference is stored with, which its own row reads';

        return [
            Api::class . '::check_access' => $apiCheck,
            Api4::class . '::check_access' => $apiCheck,
            Api5::class . '::check_access' => $apiCheck,
            Api6::class . '::check_access' => $apiCheck,
            ApiMessage::class . '::checkAccess' => 'hands the check to the API version that asked',
            GuiGatekeeper::class . '::mayAccess' => 'the gatekeeper itself',
            GuiGatekeeper::class . '::mayAdminister' => 'the gatekeeper itself',
            PrivilegeChecker::class . '::check' => 'the privilege checker itself',
            User::class . '::has_access' => 'the level check itself',
            User::class . '::delete' => 'keeps the last admin, a check on the account deleted rather than on the one asking',
            Podcast_Episode::class . '::update_file' => 'internal write, called after the caller checked',
            Preference::class . '::has_access' => $preferenceLevel,
            PreferenceCollector::class . '::collect' => $preferenceLevel,
            PreferenceCollector::class . '::collectTab' => $preferenceLevel,
            PreferenceItemBuilder::class . '::build' => $preferenceLevel,
            AdminUpdateUserCommand::class . '::execute' => 'the command line, run by whoever runs the server',
        ];
    }

    public function testEveryGuardOfTheCodeIsCitedInTheMatrix(): void
    {
        $missing = array_diff(
            array_keys(self::guardedMethods()),
            self::citedMethods(),
            array_keys(self::notARight())
        );

        self::assertSame(
            [],
            array_values($missing),
            'These methods check a level or a function, but no row of the matrix names them'
        );
    }

    public function testEveryMethodSaidNotToBeARightStillChecksSomething(): void
    {
        self::assertSame([], array_values(array_diff(array_keys(self::notARight()), array_keys(self::guardedMethods()))));
    }
}
