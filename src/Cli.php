<?php
/**
 * wp rapida purge [--url=<url>] | preload [--stop] | config | status
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida;

use Rapida\Cache\DropIn;
use Rapida\Cache\Purger;
use Rapida\Preload\Preloader;

defined('ABSPATH') || exit;

final class Cli
{
    /**
     * Clear the whole cache, or one URL.
     *
     * [--url=<url>]
     * : Only this page.
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assoc
     */
    public function purge(array $args, array $assoc): void
    {
        isset($assoc['url']) ? Purger::url($assoc['url']) : Purger::all();
        (new Purger())->flush();
        \WP_CLI::success('Purged.');
    }

    /**
     * Queue the whole site for warming (sitemaps, or home page links), or stop a running preload.
     *
     * [--stop]
     * : Empty the queue instead.
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assoc
     */
    public function preload(array $args, array $assoc): void
    {
        if (isset($assoc['stop'])) {
            Preloader::stop();
            \WP_CLI::success('Preload stopped.');
            return;
        }
        \WP_CLI::success(sprintf('%d URLs queued.', (new Preloader())->crawlSitemap()));
    }


    /**
     * Rewrite the cache config, the drop-in and .htaccess from the saved settings.
     */
    public function config(): void
    {
        $error = DropIn::install();
        $error === '' ? \WP_CLI::success('Cache config written: ' . DropIn::configFile()) : \WP_CLI::warning($error);
    }



    /** Drop-in, WP_CACHE, config and cached page count. */
    public function status(): void
    {
        $dir   = DropIn::cacheDir() . '/' . DropIn::host();
        $pages = is_dir($dir) ? iterator_count(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS))) : 0;
        \WP_CLI::log('WP_CACHE: ' . (defined('WP_CACHE') && WP_CACHE ? 'on' : 'off'));
        \WP_CLI::log('drop-in: ' . (is_file(WP_CONTENT_DIR . '/advanced-cache.php') ? 'present' : 'missing'));
        \WP_CLI::log('config: ' . (DropIn::config() !== [] ? DropIn::configFile() : 'missing'));
        \WP_CLI::log("cached files: $pages");
        $preload = Preloader::status();
        \WP_CLI::log(sprintf('preload: %d waiting, %d cached, %d not cached%s', $preload['queued'], $preload['done'], count($preload['failed']), $preload['busy'] > 0 ? ', paused (server busy)' : ''));
        foreach ($preload['failed'] as $url => $code) {
            \WP_CLI::log("  $code $url");
        }
    }
}
