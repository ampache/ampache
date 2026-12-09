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

namespace Ampache\Plugin;

use Ahc\Cli\Input\Command;
use Ahc\Cli\IO\Interactor;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Slskd\SearchTerms;
use Ampache\Module\Slskd\SlskdClientFactoryInterface;
use Ampache\Module\Slskd\SlskdConfig;
use Ampache\Module\Slskd\SlskdConfigLoaderInterface;
use Ampache\Module\Slskd\SlskdDownloaderInterface;
use Ampache\Module\Slskd\SlskdException;
use Ampache\Module\Slskd\SlskdFolderSelector;
use Ampache\Module\System\Plugin\Plugin;
use Ampache\Module\System\Preference;
use Ampache\Module\Wanted\WantedCleanerInterface;
use Ampache\Module\Wanted\WantedTrackCountResolverInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\UserRepositoryInterface;
use Override;

class AmpacheSlskd extends AmpachePlugin implements PluginCliInterface, PluginProcessWantedInterface
{
    #[Override]
    public string $categories = 'wanted';

    #[Override]
    public string $description = 'Download accepted Wanted List albums through a slskd server, the Soulseek network daemon';

    #[Override]
    public string $max_ampache = '999999';

    #[Override]
    public string $min_ampache = '860001';

    #[Override]
    public string $name = 'slskd';

    #[Override]
    public string $url = 'https://github.com/slskd/slskd';

    #[Override]
    public string $version = '000003';

    private ?User $user = null;

    public function __construct()
    {
        $this->description = T_('Download accepted Wanted List albums through a slskd server, the Soulseek network daemon');
    }

    /**
     * get_cli_commands
     * The `plugin:slskd:process` command follows the downloads and `plugin:slskd:search` only shows what it would use
     *
     * @return list<Command>
     */
    public function get_cli_commands(): array
    {
        $process = new Command('plugin:slskd:process', T_('Search for and download the accepted wanted albums with slskd'));
        $process->usage(
            '<bold>  plugin:slskd:process</end> <comment> ## ' . T_('Skip owned albums, then search and follow downloads (run it from cron)') . '</end><eol/>'
            . '<bold>  plugin:slskd:process -l 0</end> <comment> ## ' . T_('Search for every pending album') . '</end><eol/>'
        );
        $process
            ->option('-l|--limit', T_('Most slskd searches in one run, 0 for no limit'), 'intval', 20)
            ->action(function (int $limit): void {
                global $dic;

                $io      = new Interactor();
                $cleaned = $dic->get(WantedCleanerInterface::class)->clean();
                $io->green(
                    sprintf(
                        /* HINT: count of wanted albums */
                        nT_('%d wanted album the library already holds was skipped', '%d wanted albums the library already holds were skipped', $cleaned),
                        $cleaned
                    ),
                    true
                );

                $summary = $dic->get(SlskdDownloaderInterface::class)->process(
                    static function (string $line) use ($io): void {
                        $io->white($line, true);
                    },
                    ($limit > 0) ? $limit : null
                );

                $io->green(sprintf(T_('Checked: %d'), $summary['checked']), true);
                $io->green(sprintf(T_('Completed: %d'), $summary['completed']), true);
                $io->green(sprintf(T_('Failed: %d'), $summary['failed']), true);
                $io->green(sprintf(T_('Not Found: %d'), $summary['not_found']), true);
                if ($summary['deferred'] > 0) {
                    $io->warn(
                        sprintf(
                            /* HINT: count of albums */
                            nT_('%d album is left for the next run', '%d albums are left for the next run', $summary['deferred']),
                            $summary['deferred']
                        ),
                        true
                    );
                }
            });

        $search_command = new Command('plugin:slskd:search', T_('Show how slskd results for an album are judged, without downloading anything'));
        $search_command->usage(
            '<bold>  plugin:slskd:search "Some Artist" "Some Album"</end> <comment> ## ' . T_('List every folder slskd found and why it is or is not used') . '</end><eol/>'
            . '<bold>  plugin:slskd:search "Some Artist" "Some Album" -m RELEASE_GROUP_ID</end> <comment> ## ' . T_('Also judge the track count') . '</end><eol/>'
        );
        $search_command
            ->argument('<artist>', T_('Artist name'))
            ->argument('<album>', T_('Album title'))
            ->option('-m|--mbid', T_('MusicBrainz release group id, to judge folders by its track count'), 'strval', '')
            ->option('-s|--search', T_('Search text to send to slskd instead of the artist and album'), 'strval', '')
            ->option('-u|--user', T_('Use the slskd settings of this username'), 'strval', '')
            ->option('-l|--limit', T_('Most folders to list, 0 for all'), 'intval', 15)
            ->action(function (string $artist, string $album, string $mbid, string $search, string $user, int $limit): void {
                global $dic;

                $io      = new Interactor();
                $users   = $dic->get(UserRepositoryInterface::class);
                $loader  = $dic->get(SlskdConfigLoaderInterface::class);
                $config  = null;
                $userIds = ($user !== '') ? [$users->findByUsername($user)?->getId()] : $users->getAllIds();
                foreach ($userIds as $id) {
                    $candidate = ($id !== null) ? $users->findById((int) $id) : null;
                    $config    = ($candidate instanceof User) ? $loader->forUser($candidate) : null;
                    if ($config instanceof SlskdConfig) {
                        break;
                    }
                }

                if (!$config instanceof SlskdConfig) {
                    $io->error(T_('Set the slskd URL and API key first'), true);

                    return;
                }

                $text     = ($search !== '') ? $search : SearchTerms::variants($artist, $album)[0]['text'];
                $tracks   = ($mbid !== '') ? $dic->get(WantedTrackCountResolverInterface::class)->forRelease($mbid) : null;
                $selector = $dic->get(SlskdFolderSelector::class);

                $io->white(sprintf(T_('Searching for "%s"'), $text), true);

                try {
                    $responses = $dic->get(SlskdClientFactoryInterface::class)->create($config)->search($text);
                } catch (SlskdException $slskdException) {
                    $io->error($slskdException->getMessage(), true);

                    return;
                }

                $rows = $selector->review($responses, $album, $artist, $tracks);
                $io->white($selector->explain($responses, $album, $artist, $tracks), true);
                if ($rows === []) {
                    return;
                }

                $table = [];
                foreach (($limit > 0) ? array_slice($rows, 0, $limit) : $rows as $row) {
                    $table[] = [
                        T_('Used') => $row['accepted'] ? '*' : '',
                        T_('User') => $row['username'],
                        T_('Folder') => mb_strimwidth(str_replace('\\', '/', $row['directory']), -70, 70, '...'),
                        T_('Files') => (string) $row['files'],
                        T_('Format') => $row['format'],
                        T_('Verdict') => $row['verdict'],
                    ];
                }

                $io->table($table, ['head' => 'boldGreen']);
            });

        return [$process, $search_command];
    }

    /**
     * install
     * Inserts plugin preferences into Ampache
     */
    public function install(): bool
    {
        return Preference::insert('slsk_url', T_('slskd URL'), '', AccessLevelEnum::MANAGER->value, 'string', 'plugins', $this->name)
            && Preference::insert('slsk_api_key', T_('slskd API Key'), '', AccessLevelEnum::MANAGER->value, 'string', 'plugins', $this->name)
            && Preference::insert('slsk_prefer_flac', T_('slskd Prefer FLAC'), '1', AccessLevelEnum::USER->value, 'boolean', 'plugins', $this->name);
    }

    /**
     * load
     * Keeps the user the downloads are for, and says whether slskd is set up for them
     */
    public function load(User $user): bool
    {
        global $dic;

        $this->user = $user;

        if (!$dic->get(SlskdConfigLoaderInterface::class)->forUser($user)) {
            debug_event(self::class, 'No slskd url or api key, slskd download skipped', 3);

            return false;
        }

        return true;
    }

    /**
     * process_wanted
     * Records the release for `plugin:slskd:process`, which does the searching and downloading
     */
    public function process_wanted(Wanted $wanted): bool
    {
        global $dic;

        // the message and the wanted row belong to whoever asked for the album, not to the manager who accepted it
        $requester = ($wanted->user !== null) ? new User($wanted->user) : $this->user;
        if (!$requester instanceof User || $requester->isNew()) {
            return false;
        }

        return $dic->get(SlskdDownloaderInterface::class)->request(
            $requester,
            ($wanted->id !== 0) ? $wanted->id : null,
            (string) $wanted->mbid,
            $wanted->artist,
            $wanted->get_parent_fullname(),
            (string) $wanted->name
        );
    }

    /**
     * uninstall
     * Removes our preferences from the database returning it to its original form
     */
    public function uninstall(): bool
    {
        return (
            Preference::delete('slsk_url')
            && Preference::delete('slsk_api_key')
            && Preference::delete('slsk_prefer_flac')
        );
    }

    /**
     * upgrade
     * This is a recommended plugin function
     */
    public function upgrade(): bool
    {
        $from_version = Plugin::get_plugin_version($this->name);
        if ($from_version === 0) {
            return false;
        }

        if ($from_version < 3) {
            Preference::insert('slsk_prefer_flac', T_('slskd Prefer FLAC'), '1', AccessLevelEnum::USER->value, 'boolean', 'plugins', $this->name);
        }

        return true;
    }
}
