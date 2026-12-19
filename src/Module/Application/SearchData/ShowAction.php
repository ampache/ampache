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

namespace Ampache\Module\Application\SearchData;

use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\Ui;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\MoodRepositoryInterface;
use Ampache\Repository\TagRepositoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class ShowAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'show';

    public function __construct(
        private RequestParserInterface $requestParser,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private ModelFactoryInterface $modelFactory,
        private TagRepositoryInterface $tagRepository,
        private MoodRepositoryInterface $moodRepository,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ResponseInterface
    {
        $search = $this->modelFactory->createSearch(
            null,
            $this->requestParser->getFromRequest('type')
        );

        $ruleTypes = $search->get_rule_types();

        $content = 'var types = ';
        $content .= $this->arrayToJSON($ruleTypes) . ";\n";
        $content .= $this->suggestions($ruleTypes);
        $content .= 'var basetypes = ';
        $content .= $this->arrayToJSON($search->get_basetypes(true)) . ";\n";
        // a rule and a group share one bin; the rule's label only shows where it has a line of its own
        $content .= 'removeIcon = ' . json_encode(sprintf(
            '<a href="javascript:void(0)" class="search-remove" title="%1$s">%2$s <span class="search-remove-label">%1$s</span></a>',
            scrub_out(T_('Remove')),
            Ui::get_material_symbol('delete', T_('Remove'))
        )) . ";\n";
        // spelled out at the foot of the group: a bare icon beside its "match" select read as clearing it
        $content .= 'removeGroupIcon = ' . json_encode(sprintf(
            '<a href="javascript:void(0)" class="search-remove">%s %s</a>',
            Ui::get_material_symbol('delete', T_('Remove Group')),
            scrub_out(T_('Remove Group'))
        )) . ";\n";
        // a group's own "add rule" link, built client-side so it survives both a fresh group and a reloaded one
        $content .= 'addRuleIcon = ' . json_encode(sprintf(
            '<a href="javascript:void(0)">%s %s</a>',
            Ui::get_material_symbol('add_circle', T_('Add Another Rule')),
            scrub_out(T_('Add Another Rule'))
        )) . ";\n";
        $content .= 'matchLabel = ' . json_encode(T_('Match')) . ";\n";
        $content .= 'matchAllLabel = ' . json_encode(T_('all rules')) . ";\n";
        $content .= 'matchAnyLabel = ' . json_encode(T_('any rule')) . ';';

        return $this->responseFactory
            ->createResponse()
            ->withHeader(
                'Content-Type',
                'application/x-javascript'
            )
            ->withBody(
                $this->streamFactory->createStream($content)
            );
    }

    /**
     * @param array<array-key, mixed> $array
     */
    private function arrayToJSON(array $array): string
    {
        if (function_exists('json_encode') && is_string(json_encode($array))) {
            return json_encode($array) ?: '';
        }

        $json = '{ ';
        foreach ($array as $key => $value) {
            $json .= '"' . $key . '" : ';
            if (is_array($value)) {
                $json .= $this->arrayToJSON($value);
            } else {
                // Make sure to strip backslashes and convert things to
                // entities in our output
                $json .= '"' . scrub_out(str_replace(['"', '\\'], '', $value)) . '"';
            }

            $json .= ' , ';
        }

        $json = rtrim($json, ', ');

        return $json . ' }';
    }

    /**
     * Genre and mood inputs suggest the names already in the library, so a typo does not silently match nothing.
     *
     * @param array<array{name: string}> $ruleTypes
     */
    private function suggestions(array $ruleTypes): string
    {
        $rules = [];
        foreach ($ruleTypes as $ruleType) {
            $kind = match ($ruleType['name']) {
                'genre', 'song_genre', 'album_genre', 'artist_genre' => 'tag',
                'mood' => 'mood',
                default => null,
            };
            if ($kind !== null) {
                $rules[$ruleType['name']] = $kind;
            }
        }

        $lists = [];
        if (in_array('tag', $rules, true)) {
            $lists['tag'] = array_column($this->tagRepository->getTags(null, 0, 'name'), 'name');
        }

        if (in_array('mood', $rules, true)) {
            $lists['mood'] = array_column($this->moodRepository->getMoods(null, 0, 'name'), 'name');
        }

        return 'suggestionRules = ' . json_encode((object) $rules) . ";\n"
            . 'suggestionLists = ' . json_encode((object) $lists) . ";\n";
    }
}
