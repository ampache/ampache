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

use Ampache\Config\Init\InitializationHandlerConfig;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Gui\Rights\RightsView;

/**
 * Writes `docs/RIGHTS.md` and `docs/rights.html` from the rights matrix, for `composer rights:docs`
 *
 * A test compares both files with what this writes, so a matrix changed without running it fails the build.
 */
final readonly class RightsDocumentation
{
    /** The generated files, in the docs folder */
    public const array FILES = ['RIGHTS.md', 'rights.html'];

    private const string DOCS_PATH = __DIR__ . '/../../../../docs/';

    /** The colors of ampache.org, light and dark, so the page can sit on the website as it is */
    private const string PAGE_STYLE = <<<'CSS'
        :root { --bg: #ffffff; --fg: #1c1e21; --muted: #606770; --line: #dadde1; --stripe: #f5f6f7; --bar: #0b333f; --accent: #ff8300; --accent-soft: #f8ac4c; --yes: #1e7e34; --no: #c62828; color-scheme: light dark; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #1b1b1d; --fg: #e3e3e3; --muted: #a8a8a8; --line: #3a3b3c; --stripe: #242526; --bar: #242526; --yes: #5fd38d; --no: #ff7b72; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--fg); font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, Ubuntu, Cantarell, "Noto Sans", sans-serif; }
        header { display: flex; align-items: center; gap: 0.8em; padding: 0.8em 1.5em; background: var(--bar); color: #fff; }
        header a { color: #fff; font-weight: 700; font-size: 1.15em; text-decoration: none; }
        header span { opacity: 0.7; }
        main { margin: 0 auto; padding: 1.5em; }
        h1 { margin: 0 0 0.2em; }
        h3 { margin-top: 2em; }
        a { color: var(--accent); }
        a:hover { color: var(--accent-soft); }
        code { font-size: 0.9em; }
        .rights_stamp { margin-top: 0; color: var(--muted); font-size: 0.85em; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 1em; }
        th, td { border-bottom: 1px solid var(--line); padding: 0.5em 0.6em; text-align: left; vertical-align: top; }
        th { border-bottom: 2px solid var(--line); font-weight: 600; }
        #rights #tabs_content .tab_content { overflow: auto; max-height: 80vh; border: 1px solid var(--line); }
        #rights table { margin-bottom: 0; }
        #rights thead th { position: sticky; top: 0; z-index: 2; background: var(--bg); box-shadow: 0 2px 0 var(--line); }
        #rights td:first-child, #rights th:first-child { position: sticky; left: 0; z-index: 1; background: var(--bg); box-shadow: 2px 0 0 var(--line); }
        #rights th:first-child { z-index: 3; }
        tbody tr:nth-child(even) td, #rights tbody tr:nth-child(even) td:first-child { background-color: var(--stripe); }
        #tabs { display: flex; flex-wrap: wrap; gap: 0.3em; list-style: none; margin: 1em 0; padding: 0; border-bottom: 1px solid var(--line); }
        #tabs li a { display: block; padding: 0.5em 1em; color: var(--muted); text-decoration: none; border-bottom: 3px solid transparent; }
        #tabs li.tab_active a { color: var(--accent); border-bottom-color: var(--accent); font-weight: 600; }
        .tab_content { display: none; }
        #rights .rights_yes { color: var(--yes); }
        #rights .rights_no { color: var(--no); }
        .rights_search input { padding: 0.4em 1.8em 0.4em 0.6em; border: 1px solid var(--line); border-radius: 4px; background: var(--bg); color: var(--fg); font: inherit; }
        CSS;

    public function __construct(
        private RightsMatrix $rightsMatrix,
        private RightsEvaluator $rightsEvaluator,
        private PreferenceHelpCatalog $preferenceHelpCatalog,
        private string $docsPath = self::DOCS_PATH,
    ) {}

    /**
     * The stamp a generated file carries, or an empty string for a file that has none
     */
    public static function readStamp(string $content): string
    {
        if (preg_match('/Generated \d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC from Ampache [0-9A-Za-z.+-]+(?:~dev, branch [^,\s]+, commit [0-9a-f]+)?/', $content, $matches) === 1) {
            return $matches[0];
        }

        return '';
    }

    /**
     * One of the generated files, `RIGHTS.md` or `rights.html`, carrying that stamp
     */
    public function render(string $name, string $stamp): string
    {
        if ($name === 'RIGHTS.md') {
            return $this->renderMarkdown($stamp);
        }

        return $this->renderHtml($stamp);
    }

    /**
     * Rewrites the files whose content changed; one that did not keeps its stamp, so a run alone never makes a diff
     *
     * @return list<string> the files written
     */
    public function write(): array
    {
        $stamp   = $this->stamp();
        $written = [];
        foreach (self::FILES as $name) {
            $current = '';
            if (is_file($this->docsPath . $name)) {
                $current = (string) file_get_contents($this->docsPath . $name);
            }

            if ($this->render($name, self::readStamp($current)) !== $current) {
                file_put_contents($this->docsPath . $name, $this->render($name, $stamp));
                $written[] = $name;
            }
        }

        return $written;
    }

    private function createView(): RightsView
    {
        return new RightsView(
            $this->rightsMatrix,
            $this->rightsEvaluator,
            $this->preferenceHelpCatalog,
            $this->rightsEvaluator->defaults(),
            false
        );
    }

    /**
     * @return list<string>
     */
    private function introduction(): array
    {
        return [
            'Who may do what on a new install, by access level. This matrix states the intended rights; a failing probe test marks where Ampache does not enforce them yet. A cell reads ✓ (always), ✗ (never) or the settings it depends on.',
            'The Owner column is a user acting on something of their own: a song, album or artist they uploaded, or a playlist they created. API rows assume the API version the client asks for is enabled (api_enable_N), Jellyfin, DAAP and UPnP rows that their backend is on. Demo mode is assumed off: on the web it refuses most changes, while through the API it lets any account past most level checks.',
            'A row marked Untested has no probe test, since its guard cannot be reached from a unit test; unfold the mark for the reason.',
            "Each signed-in user finds the same table for their own account under Preferences > Rights, and admins see it with this server's settings under Server Config > Rights.",
            'To change a right or add one, read the comment at the top of the RightsMatrix class: it lists the rows, tests and lists to update.',
        ];
    }

    /**
     * A page standing on its own, with the tabs and the search of the app inlined
     */
    private function renderHtml(string $stamp): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<title>Ampache rights</title>\n"
            . "<style>\n" . self::PAGE_STYLE . "</style>\n</head>\n<body>\n"
            . "<header><a href=\"https://ampache.org/\">Ampache</a><span>Rights</span></header>\n<main>\n<h1>Ampache rights</h1>\n"
            . '<p class="rights_stamp">' . htmlspecialchars($stamp, ENT_QUOTES, 'UTF-8') . "</p>\n"
            . '<p>' . implode("</p>\n<p>", array_map(static fn(string $line): string => htmlspecialchars($line, ENT_QUOTES, 'UTF-8'), $this->introduction())) . "</p>\n"
            . $this->createView()->render()
            . "<script>\n"
            . "document.querySelectorAll(\"#tabs a\").forEach(function (link) {\n"
            . "    link.addEventListener(\"click\", function (event) {\n"
            . "        event.preventDefault();\n"
            . "        document.querySelectorAll(\"#tabs li\").forEach(function (tab) { tab.classList.remove(\"tab_active\"); });\n"
            . "        document.querySelectorAll(\".tab_content\").forEach(function (panel) { panel.style.display = \"none\"; });\n"
            . "        link.parentNode.classList.add(\"tab_active\");\n"
            . "        document.querySelector(link.getAttribute(\"href\")).style.display = \"block\";\n"
            . "    });\n"
            . "});\n"
            . "</script>\n</main>\n</body>\n</html>\n";
    }

    /**
     * One table per category, then the notes and guards of each row, then the settings with their shipped values
     */
    private function renderMarkdown(string $stamp): string
    {
        $view   = $this->createView();
        $roles  = RightRoleEnum::columns();
        $output = "<!-- Generated by `composer rights:docs` from src/Module/Authorization/Rights/RightsMatrix.php: edit the matrix, not this file. -->\n\n"
            . "# Ampache rights\n\n"
            . '_' . $stamp . "_\n\n"
            . implode("\n\n", $this->introduction()) . "\n";

        foreach ($view->getCategories() as $category) {
            $header = ['Action', 'Entry'];
            foreach ($roles as $role) {
                $header[] = $role->label();
            }

            $output .= "\n## " . $category->label() . "\n\n"
                . '| ' . implode(' | ', $header) . " |\n"
                . '|' . str_repeat(' --- |', count($header)) . "\n";

            $notes = '';
            foreach ($view->getRows($category) as $row) {
                $label = $row['right']->label;
                if ($row['right']->untested !== '') {
                    $label .= ' *(untested)*';
                }

                $cells = [$label, $row['entries']];
                foreach ($roles as $role) {
                    $cells[] = $view->describeCell($row['right'], $role)['text'];
                }

                $output .= '| ' . implode(' | ', $cells) . " |\n";

                $notes .= sprintf("- %s (%s)\n", $row['right']->label, $row['entries']);
                if ($row['right']->help !== '') {
                    $notes .= '  - ' . $row['right']->help . "\n";
                }

                if ($row['right']->untested !== '') {
                    $notes .= '  - Not checked by a test: ' . $row['right']->untested . "\n";
                }

                $notes .= "  - Checked in:\n";
                foreach ($row['guards'] as $guard) {
                    $notes .= '    - `' . $guard . "`\n";
                }

                if ($row['interface'] !== []) {
                    $notes .= "    - Interface:\n";
                }

                foreach ($row['interface'] as $shown) {
                    $notes .= '      - `' . $shown . "`\n";
                }
            }

            $output .= "\n" . $notes;
        }

        $output .= "\n## Settings\n\n| Setting | Description | Default |\n| --- | --- | --- |\n";
        foreach ($view->getSettings() as $setting) {
            $output .= sprintf("| `%s` | %s | %s |\n", $setting['name'], $setting['description'], $setting['value']);
        }

        return $output;
    }

    private function stamp(): string
    {
        return sprintf('Generated %s UTC from Ampache %s', gmdate('Y-m-d H:i'), InitializationHandlerConfig::VERSION);
    }
}
