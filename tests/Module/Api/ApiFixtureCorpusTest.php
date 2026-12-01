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
use SimpleXMLElement;

/**
 * Checks the committed RPC response corpus of the schema-validated API versions offline: it parses, is anonymized, and covers every action.
 *
 * The corpus is captured by `python/build_all8.py` against the seeded test server, so a gap here is a gap in the harness.
 * Each `KNOWN_*` entry is asserted to still hold, so the lists cannot rot; remove an entry once its cause is fixed.
 */
class ApiFixtureCorpusTest extends TestCase
{
    /**
     * Captures where one format succeeded and the other failed, keyed `version:stem`.
     *
     * @var array<string, string>
     */
    private const array KNOWN_FORMAT_DISAGREEMENT = [
    ];

    /**
     * Fixtures whose error state is not explained by their name, an unserved action or a deprecation, keyed `version:stem` or `version:format/stem`.
     *
     * @var array<string, string>
     */
    private const array KNOWN_MISLABELLED = [
    ];

    /**
     * Captures that do not conform to their documented schema, keyed `version:stem`.
     *
     * @var array<string, string>
     */
    private const array KNOWN_SCHEMA_DEVIATIONS = [
    ];

    /**
     * Actions with no fixture, keyed `version:action`, with the reason.
     *
     * @var array<string, string>
     */
    private const array KNOWN_UNCAPTURED = [
        '6:system_update' => 'applies a software update when one exists, so the harness does not call it',
        '8:system_update' => 'applies a software update when one exists, so the harness does not call it',
        '6:download' => 'binary response; the harness cannot save it as a document',
        '6:get_art' => 'binary response; the harness cannot save it as a document',
        '6:stream' => 'binary response; the harness cannot save it as a document',
        '8:download' => 'binary response; the harness cannot save it as a document',
        '8:get_art' => 'binary response; the harness cannot save it as a document',
        '8:random' => '302 redirect to a binary stream',
        '8:stream' => 'binary response; the harness cannot save it as a document',
        '8:upload' => 'needs a multipart body the harness does not send',
    ];

    /**
     * Captures labelled differently in the two passes so they cannot be paired, keyed `version:stem`.
     *
     * @var array<string, string>
     */
    private const array KNOWN_UNPAIRED = [
    ];

    /**
     * Captures that are not a parseable document, keyed `version:format/stem`.
     *
     * @var array<string, string>
     */
    private const array KNOWN_UNPARSEABLE = [
    ];
    private const string ROOT = __DIR__ . '/../../Fixtures/Api';

    /**
     * Per version: the formats captured, its action list and the OpenAPI document that describes it, if any.
     *
     * @var array<string, array{formats: list<string>, methods: array<string, mixed>, spec: ?string}>
     */
    private const array VERSIONS = [
        '6' => ['formats' => ['json', 'xml'], 'methods' => Api6::METHOD_LIST, 'spec' => __DIR__ . '/../../../docs/openapi-6.json'],
        '8' => ['formats' => ['json', 'xml'], 'methods' => Api::METHOD_LIST, 'spec' => __DIR__ . '/../../../docs/openapi.json'],
    ];

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function fixtureProvider(): array
    {
        $cases = [];
        foreach (self::VERSIONS as $key => $config) {
            $version = (string) $key;
            foreach ($config['formats'] as $format) {
                foreach (glob(self::dir($version, $format) . '/*.' . $format) ?: [] as $file) {
                    $cases[sprintf('v%s %s/%s', $version, $format, basename($file))] = [$version, $format, $file];
                }
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pairedVersionProvider(): array
    {
        return array_filter(
            self::versionProvider(),
            static fn(array $case): bool => count(self::VERSIONS[$case[0]]['formats']) > 1
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
     */
    public static function schemaFixtureProvider(): array
    {
        $cases = [];
        foreach (self::VERSIONS as $key => $config) {
            $version = (string) $key;
            if ($config['spec'] === null) {
                continue;
            }
            $schemas = self::schemasByAction($config['spec']);
            foreach (self::stems((string) $version, 'json') as $stem) {
                $action = explode(' (', $stem)[0];
                $file   = self::dir((string) $version, 'json') . '/' . $stem . '.json';
                if (isset($schemas[$action]) && !self::isError('json', $file)) {
                    $cases[sprintf('v%s %s', $version, $stem)] = [(string) $version, $stem, $file, array_values($schemas[$action])];
                }
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function stemProvider(): array
    {
        $cases = [];
        foreach (self::VERSIONS as $key => $config) {
            $version = (string) $key;
            if (count($config['formats']) < 2) {
                continue;
            }
            foreach (self::stems($version, 'json') as $stem) {
                $cases[sprintf('v%s %s', $version, $stem)] = [$version, $stem];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function versionProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::VERSIONS) as $version) {
            $cases['v' . $version] = [(string) $version];
        }

        return $cases;
    }

    private static function dir(string $version, string $format): string
    {
        return self::ROOT . '/ampache' . $version . '/' . $format;
    }

    private static function errorMessage(string $format, string $file): string
    {
        $body = (string) file_get_contents($file);

        if ($format === 'json') {
            $error = (json_decode($body, true) ?? [])['error'] ?? [];

            return (string) (is_array($error) ? ($error['errorMessage'] ?? $error['message'] ?? '') : $error);
        }

        $xml = simplexml_load_string($body);

        return $xml instanceof SimpleXMLElement ? (string) ($xml->error->errorMessage ?? $xml->error ?? '') : '';
    }

    /**
     * @param list<string> $stems
     */
    private static function hasFixture(array $stems, string $action): bool
    {
        foreach ($stems as $stem) {
            if ($stem === $action || str_starts_with($stem, $action . ' (')) {
                return true;
            }
        }

        return false;
    }

    private static function isError(string $format, string $file): bool
    {
        $body = (string) file_get_contents($file);

        if ($format === 'json') {
            $data = json_decode($body, true);

            return is_array($data) && array_key_exists('error', $data);
        }

        $xml = simplexml_load_string($body);

        return $xml instanceof SimpleXMLElement && isset($xml->error);
    }

    /**
     * Actions served under their own name; a REST_ACTION alias is captured through its primary action.
     *
     * @param array<string, mixed> $methods
     * @return list<string>
     */
    private static function primaryActions(array $methods): array
    {
        $actions = [];
        foreach ($methods as $action => $class) {
            $alias = is_string($class) && defined($class . '::REST_ACTION') && $class::REST_ACTION === $action
                && (!defined($class . '::ACTION') || $class::ACTION !== $action);
            if (!$alias) {
                $actions[] = (string) $action;
            }
        }

        return $actions;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function schemasByAction(string $specPath): array
    {
        $spec = json_decode((string) file_get_contents($specPath), true);
        $map  = [];

        foreach ($spec['x-rpc-mappings'] as $route => $call) {
            if (preg_match('/action=([a-z_0-9]+)/', (string) $call, $action) !== 1) {
                continue;
            }
            $parts  = explode(' ', (string) $route, 2);
            $verb   = strtolower(count($parts) === 2 ? $parts[0] : 'get');
            $path   = count($parts) === 2 ? $parts[1] : $parts[0];
            $schema = $spec['paths'][$path][$verb]['responses'][200]['content']['application/json']['schema']['$ref'] ?? null;
            if (is_string($schema)) {
                $map[$action[1]][] = basename($schema);
            }
        }

        return array_map(array_unique(...), $map);
    }

    /**
     * @return list<string>
     */
    private static function stems(string $version, string $format): array
    {
        $stems = [];
        foreach (glob(self::dir($version, $format) . '/*.' . $format) ?: [] as $file) {
            $stems[] = basename($file, '.' . $format);
        }
        sort($stems);

        return $stems;
    }

    /**
     * An error fixture is named for one, rejects an action the version does not serve, or reports a deprecation.
     */
    #[DataProvider('fixtureProvider')]
    public function testErrorFixturesAreExplained(string $version, string $format, string $file): void
    {
        $stem    = basename($file, '.' . $format);
        $isError = self::isError($format, $file);
        $named   = str_contains($stem, 'error');
        $served  = array_key_exists(explode(' (', $stem)[0], self::VERSIONS[$version]['methods']);
        $matches = $isError === $named
            || ($isError && (!$served || stripos(self::errorMessage($format, $file), 'deprecated') !== false));
        // a capture named for an error that succeeded is a harness bug and is never excusable
        $known   = $isError && (array_key_exists($version . ':' . $stem, self::KNOWN_MISLABELLED)
            || array_key_exists($version . ':' . $format . '/' . $stem, self::KNOWN_MISLABELLED));

        if ($known) {
            self::assertFalse($matches, $stem . ' is explained now; remove it from KNOWN_MISLABELLED');

            return;
        }

        self::assertTrue($matches, $stem . ($isError ? ' is an unexplained error' : ' is named as an error but succeeded'));
    }

    /**
     * Every served action needs at least one captured response.
     */
    #[DataProvider('versionProvider')]
    public function testEveryActionHasAFixture(string $version): void
    {
        $stems   = self::stems($version, self::VERSIONS[$version]['formats'][0]);
        $missing = [];

        foreach (self::primaryActions(self::VERSIONS[$version]['methods']) as $action) {
            if (!self::hasFixture($stems, $action) && !array_key_exists($version . ':' . $action, self::KNOWN_UNCAPTURED)) {
                $missing[] = $action;
            }
        }

        sort($missing);
        self::assertSame([], $missing, 'API' . $version . ' actions with no captured response; add them to python/build_all8.py');
    }

    #[DataProvider('pairedVersionProvider')]
    public function testEveryXmlFixtureHasAJsonPair(string $version): void
    {
        $unpaired = array_filter(
            self::stems($version, 'xml'),
            static fn(string $stem): bool => !array_key_exists($version . ':' . $stem, self::KNOWN_UNPAIRED)
        );

        self::assertSame([], array_values(array_diff($unpaired, self::stems($version, 'json'))));
    }

    #[DataProvider('fixtureProvider')]
    public function testFixtureIsAnonymized(string $version, string $format, string $file): void
    {
        $body = (string) file_get_contents($file);

        self::assertDoesNotMatchRegularExpression('~localhost|127\.0\.0\.1|:8989~', $body, basename($file));
        self::assertDoesNotMatchRegularExpression('~(?:auth|ssid)=(?!eeb9f1b6056246a7d563f479f518bb34|cfj3f237d563f479f5223k23189dbb34)[a-z0-9]{8,}~', $body, basename($file));
        self::assertDoesNotMatchRegularExpression('~(?:"auth": "|<auth><!\[CDATA\[)(?!eeb9f1b6056246a7d563f479f518bb34)[0-9a-f]{20,}~', $body, basename($file));
    }

    #[DataProvider('fixtureProvider')]
    public function testFixtureParses(string $version, string $format, string $file): void
    {
        $body  = (string) file_get_contents($file);
        $known = array_key_exists($version . ':' . $format . '/' . basename($file, '.' . $format), self::KNOWN_UNPARSEABLE);
        $valid = $format === 'json'
            ? is_array(json_decode($body, true))
            : @simplexml_load_string($body) instanceof SimpleXMLElement;

        self::assertSame($known, !$valid, basename($file) . ($known ? ' now parses; remove it from KNOWN_UNPARSEABLE' : ' is not a valid ' . $format . ' document'));
    }

    /**
     * Both formats of one capture must agree on whether the call succeeded.
     */
    #[DataProvider('stemProvider')]
    public function testJsonAndXmlAgreeOnOutcome(string $version, string $stem): void
    {
        $xml = self::dir($version, 'xml') . '/' . $stem . '.xml';

        if (array_key_exists($version . ':' . $stem, self::KNOWN_UNPAIRED)) {
            self::assertFileDoesNotExist($xml, $stem . ' now has an XML pair; remove it from KNOWN_UNPAIRED');

            return;
        }

        self::assertFileExists($xml, $stem . ' has a JSON fixture but no XML one');

        $agree = self::isError('json', self::dir($version, 'json') . '/' . $stem . '.json') === self::isError('xml', $xml);

        if (array_key_exists($version . ':' . $stem, self::KNOWN_FORMAT_DISAGREEMENT)) {
            self::assertFalse($agree, $stem . ' now agrees; remove it from KNOWN_FORMAT_DISAGREEMENT');

            return;
        }

        self::assertTrue($agree, $stem . ': JSON and XML disagree on success or error');
    }

    /**
     * A successful response must satisfy at least one schema the spec declares for its action.
     *
     * @param list<string> $candidates
     */
    #[DataProvider('schemaFixtureProvider')]
    public function testJsonFixtureMatchesSpecSchema(string $version, string $stem, string $file, array $candidates): void
    {
        $spec      = json_decode((string) file_get_contents((string) self::VERSIONS[$version]['spec']), true);
        $validator = new OpenApiResponseValidator($spec);
        $body      = (string) file_get_contents($file);
        $known     = array_key_exists($version . ':' . $stem, self::KNOWN_SCHEMA_DEVIATIONS);
        $problems  = [];

        foreach ($candidates as $schema) {
            $errors = $validator->validate($body, $schema);
            if ($errors === []) {
                self::assertFalse($known, $stem . ' now conforms; remove it from KNOWN_SCHEMA_DEVIATIONS');

                return;
            }
            $problems[] = $schema . ":\n    - " . implode("\n    - ", array_slice($errors, 0, 5));
        }

        if ($known) {
            self::assertNotEmpty($problems);

            return;
        }

        self::fail('API' . $version . ' ' . $stem . " matches none of its documented schemas:\n  " . implode("\n  ", $problems));
    }

    #[DataProvider('versionProvider')]
    public function testKnownUncapturedActionsAreStillUncaptured(string $version): void
    {
        $stems = self::stems($version, self::VERSIONS[$version]['formats'][0]);
        $now   = [];

        foreach (array_keys(self::KNOWN_UNCAPTURED) as $key) {
            [$knownVersion, $action] = explode(':', $key, 2);
            if ($knownVersion === $version && self::hasFixture($stems, $action)) {
                $now[] = $action;
            }
        }

        self::assertSame([], $now, 'these now have a fixture; remove them from KNOWN_UNCAPTURED');
    }
}
