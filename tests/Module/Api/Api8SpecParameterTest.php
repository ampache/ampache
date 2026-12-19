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

namespace Ampache\Module\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Every parameter an API8 method documents has to be documented by one of the spec operations that serve it.
 *
 * `docs/openapi.json` is hand-maintained for parameters, so a parameter added to a method docblock and never to the
 * spec is invisible to anyone reading the spec or generating a client from it.
 */
class Api8SpecParameterTest extends TestCase
{
    /**
     * RPC names for the object `filter` addresses. The REST paths carry that value as the path parameter.
     *
     * @var list<string>
     */
    private const array FILTER_ALIASES = ['id', 'catalog', 'oid', 'username', 'url'];

    /**
     * Docblock parameters that belong to a shared parent class rather than to this action.
     *
     * @var array<string, list<string>>
     */
    private const array INHERITED = [
        // the docblock comes from AbstractPlaylistRemoveMethod; the spec documents these on /playlists/{playlist_id}/remove
        'playlist_remove_song' => ['clear', 'object_type', 'type'],
        // `type` is the RPC alias of `filter`, which the path /search/{search_type}/groups carries
        'search_group' => ['type'],
    ];
    private const string SPEC = __DIR__ . '/../../../docs/openapi.json';

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function actionProvider(): array
    {
        $cases = [];
        foreach (Api::METHOD_LIST as $action => $class) {
            $params = self::docblockParameters($class);
            // an action with no operation of its own is a REST alias; Api8SpecCoverageTest covers those
            if ($params !== [] && isset(self::specParameters()[$action])) {
                $cases[$action] = [$action, $params];
            }
        }

        return $cases;
    }

    /**
     * @return list<string>
     */
    private static function docblockParameters(mixed $class): array
    {
        if (!is_string($class) || !method_exists($class, 'handle')) {
            return [];
        }

        $names = [];
        foreach (explode("\n", (new ReflectionMethod($class, 'handle'))->getDocComment() ?: '') as $line) {
            if (preg_match('/^\s*\*\s+(\w+)\s*=\s*\(/', $line, $match) === 1) {
                $names[] = $match[1];
            }
        }

        return $names;
    }

    /**
     * @return array<string, list<string>> action => parameter names across every operation mapped to it
     */
    private static function specParameters(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $spec    = json_decode((string) file_get_contents(self::SPEC), true);
        $shared  = $spec['components']['parameters'] ?? [];
        $schemas = $spec['components']['schemas'] ?? [];
        $found   = [];

        foreach ($spec['x-rpc-mappings'] as $route => $rpc) {
            if (preg_match('/action=(\w+)/', (string) $rpc, $action) !== 1) {
                continue;
            }
            $parts     = explode(' ', (string) $route, 2);
            $verb      = strtolower(count($parts) === 2 ? $parts[0] : 'get');
            $operation = $spec['paths'][end($parts)][$verb] ?? null;
            if ($operation === null) {
                continue;
            }

            $names = [];
            if (preg_match_all('/(\w+)=/', (string) $rpc, $mapped) > 0) {
                $names = $mapped[1];
            }
            foreach ($operation['parameters'] ?? [] as $parameter) {
                if (isset($parameter['$ref'])) {
                    $parameter = $shared[basename($parameter['$ref'])] ?? [];
                }
                $names[] = (string) ($parameter['name'] ?? '');
            }
            foreach ($operation['requestBody']['content'] ?? [] as $content) {
                $schema = $content['schema'] ?? [];
                if (isset($schema['$ref'])) {
                    $schema = $schemas[basename($schema['$ref'])] ?? [];
                }
                $names = [...$names, ...array_keys($schema['properties'] ?? [])];
            }

            $found[$action[1]] = [...($found[$action[1]] ?? []), ...$names];
        }

        return $cache = array_map(static fn(array $names): array => array_values(array_unique($names)), $found);
    }

    /**
     * @param list<string> $params
     */
    #[DataProvider('actionProvider')]
    public function testEveryDocumentedParameterIsInTheSpec(string $action, array $params): void
    {
        $documented = self::specParameters()[$action];

        $missing = array_values(array_diff(
            $params,
            $documented,
            self::FILTER_ALIASES,
            self::INHERITED[$action] ?? [],
            ['auth', 'api_format', 'version'],
        ));

        self::assertSame([], $missing, sprintf('`%s` documents %s but no spec operation for it does', $action, implode(', ', $missing)));
    }
}
