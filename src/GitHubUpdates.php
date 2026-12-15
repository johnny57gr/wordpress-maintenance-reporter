<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter;

use YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api;
use YahnisElsts\PluginUpdateChecker\v6p0\Vcs\GitHubApi;
use YahnisElsts\PluginUpdateChecker\v6p0\Vcs\PluginUpdateChecker;

final class GitHubUpdates
{
    public const REPOSITORY = 'https://github.com/johnny57gr/wordpress-maintenance-reporter';
    public const SLUG = 'maintenance-reporter';
    private static ?PluginUpdateChecker $checker = null;

    public static function allowsPrereleases(string $installed): bool
    {
        // A deployment constant overrides the automatic RC/stable channel; no settings mutation.
        return defined('MAINTENANCE_REPORTER_PRERELEASE_UPDATES')
            ? MAINTENANCE_REPORTER_PRERELEASE_UPDATES === true
            : preg_match('/-(?:alpha|beta|rc)[.\d]/i', $installed) === 1;
    }

    public static function configure(GitHubApi $api, string $installed, bool $prereleases): void
    {
        $api->enableReleaseAssets('/^maintenance-reporter-[0-9]+\.[0-9]+\.[0-9]+(?:-rc\.[0-9]+(?:\.[0-9]+)*)?\.zip$/D', Api::REQUIRE_RELEASE_ASSETS);
        $api->setReleaseFilter(static function ($version, $release) use ($api, $installed, $prereleases): bool {
            if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+(?:-rc\.\d+(?:\.\d+)*)?$/D', $version)
                || (!$prereleases && str_contains($version, '-'))
                || !version_compare($version, $installed, '>')) { return false; }
            $expected = 'maintenance-reporter-' . $version . '.zip';
            $url = self::REPOSITORY . '/releases/download/' . $release->tag_name . '/' . $expected;
            $matches = array_filter($release->assets ?? [], static fn($asset): bool =>
                ($asset->name ?? '') === $expected && ($asset->browser_download_url ?? '') === $url
                && ($asset->state ?? '') === 'uploaded' && ($asset->size ?? 0) > 0);
            // Ambiguous or absent packages must never trigger a source-archive fallback.
            if (count($matches) !== 1) { return false; }
            $api->enableReleaseAssets('/^' . preg_quote($expected, '/') . '$/D', Api::REQUIRE_RELEASE_ASSETS);
            return true;
        }, $prereleases ? Api::RELEASE_FILTER_ALL : Api::RELEASE_FILTER_SKIP_PRERELEASE, 100);
    }

    public static function register(string $file): void
    {
        if (self::$checker !== null) { return; }
        require_once __DIR__ . '/Vendor/PluginUpdateChecker/plugin-update-checker.php';
        $prereleases = self::allowsPrereleases(Bootstrap::VERSION);
        $api = new GitHubApi(self::REPOSITORY);
        self::configure($api, Bootstrap::VERSION, $prereleases);
        self::$checker = new class($api, $file, self::SLUG, 12,
            'mr_github_updates_' . ($prereleases ? 'qa' : 'stable')) extends PluginUpdateChecker {
            public function checkForUpdates() {
                global $wpdb;
                $key = 'mrgithub:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 48);
                if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $key)) !== 1) { return $this->getUpdate(); }
                try {
                    // Refresh PUC's own persistent state under the lock, including stale concurrent requests.
                    wp_cache_delete($this->optionName, 'options');
                    wp_cache_delete('alloptions', 'options'); wp_cache_delete('notoptions', 'options');
                    $this->updateState = new \YahnisElsts\PluginUpdateChecker\v6p0\StateStore($this->optionName);
                    if ($this->getUpdateState()->timeSinceLastCheck() < 60) { return $this->getUpdate(); }
                    return parent::checkForUpdates();
                } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key)); }
            }
        };
        self::$checker->setBranch('main');
        // PUC normally tries tags/branches after a failed release lookup. Never do that here.
        add_filter(self::$checker->getUniqueName('vcs_update_detection_strategies'),
            static fn($strategies): array => [Api::STRATEGY_LATEST_RELEASE => [$api, 'getLatestRelease']]);
        // Remote headers must agree with the release/package version (also protects stable caches).
        $validate = static function ($info) use ($prereleases) {
            if (!$info || !is_string($info->version ?? null)
                || (!$prereleases && str_contains($info->version, '-'))) { return null; }
            $version = preg_quote($info->version, '~');
            return preg_match('~^' . preg_quote(self::REPOSITORY, '~')
                . '/releases/download/v?' . $version . '/maintenance-reporter-' . $version . '\.zip$~D',
                $info->download_url ?? '') === 1 ? $info : null;
        };
        add_filter(self::$checker->getUniqueName('request_info_result'), $validate);
        add_filter('site_transient_update_plugins', static function ($updates) use ($file) {
            $plugin = plugin_basename($file);
            foreach (['response', 'no_update'] as $bucket) {
                if (isset($updates->{$bucket}[$plugin]) && is_object($updates->{$bucket}[$plugin])) {
                    $updates->{$bucket}[$plugin]->icons = ['svg' => plugins_url('assets/icon.svg', $file)];
                }
            }
            return $updates;
        });
    }
}
