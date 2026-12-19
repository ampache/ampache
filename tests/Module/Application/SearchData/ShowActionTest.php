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

use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\MoodRepositoryInterface;
use Ampache\Repository\TagRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ServerRequestInterface;

class ShowActionTest extends MockeryTestCase
{
    public function testGenreAndMoodRulesSuggestTheNamesInTheLibrary(): void
    {
        $requestParser = $this->mock(RequestParserInterface::class);
        $requestParser->shouldReceive('getFromRequest')->with('type')->andReturn('song');

        $search = $this->mock(Search::class);
        $search->shouldReceive('get_rule_types')->andReturn([
            ['name' => 'title'],
            ['name' => 'genre'],
            ['name' => 'album_genre'],
            ['name' => 'mood'],
            ['name' => 'no_genre'],
        ]);
        $search->shouldReceive('get_basetypes')->andReturn([]);

        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $modelFactory->shouldReceive('createSearch')->andReturn($search);

        $tagRepository = $this->mock(TagRepositoryInterface::class);
        $tagRepository->shouldReceive('getTags')->once()->with(null, 0, 'name')->andReturn([
            ['id' => 1, 'name' => 'Rock', 'is_hidden' => 0, 'count' => 3],
            ['id' => 2, 'name' => 'Punk', 'is_hidden' => 0, 'count' => 1],
        ]);

        $moodRepository = $this->mock(MoodRepositoryInterface::class);
        $moodRepository->shouldReceive('getMoods')->once()->with(null, 0, 'name')->andReturn([
            ['id' => 1, 'name' => 'calm', 'count' => 2],
        ]);

        $subject = new ShowAction(
            $requestParser,
            new Psr17Factory(),
            new Psr17Factory(),
            $modelFactory,
            $tagRepository,
            $moodRepository,
        );

        $body = (string) $subject->run(
            $this->mock(ServerRequestInterface::class),
            $this->mock(GuiGatekeeperInterface::class)
        )->getBody();

        $this->assertStringContainsString('suggestionRules = {"genre":"tag","album_genre":"tag","mood":"mood"};', $body);
        $this->assertStringContainsString('suggestionLists = {"tag":["Rock","Punk"],"mood":["calm"]};', $body);
    }

    /**
     * `search.js`'s `SearchRow.addGroup()` builds its operator `<select>` and "add rule" link from these
     * globals -- if `run()` stops emitting one, a reconstructed group silently loses its label or its link
     */
    public function testRunEmitsTheGroupUiGlobalsAlongsideTheExistingOnes(): void
    {
        // 'label' keeps _get_types_*() to plain text/numeric rules, with no Playlist/Access lookup to mock
        $requestParser = $this->mock(RequestParserInterface::class);
        $requestParser->shouldReceive('getFromRequest')->with('type')->andReturn('label');

        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $modelFactory->shouldReceive('createSearch')->andReturn(new Search(0, 'label'));

        $subject = new ShowAction(
            $requestParser,
            new Psr17Factory(),
            new Psr17Factory(),
            $modelFactory,
            $this->mock(TagRepositoryInterface::class),
            $this->mock(MoodRepositoryInterface::class),
        );

        $body = (string) $subject->run(
            $this->mock(ServerRequestInterface::class),
            $this->mock(GuiGatekeeperInterface::class)
        )->getBody();

        $this->assertStringContainsString('var types = ', $body);
        $this->assertStringContainsString('removeIcon = ', $body);
        $this->assertStringContainsString('addRuleIcon = ', $body);
        $this->assertStringContainsString('matchLabel = ', $body);
        $this->assertStringContainsString('matchAllLabel = ', $body);
        $this->assertStringContainsString('matchAnyLabel = ', $body);
        // a label search has no genre or mood rule, so neither list is read
        $this->assertStringContainsString('suggestionRules = {};', $body);
        $this->assertStringContainsString('suggestionLists = {};', $body);
    }
}
