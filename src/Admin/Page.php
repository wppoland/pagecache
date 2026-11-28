<?php
/**
 * Settings > Rapida: cache status, Clear cache, Preload now and the cache and preload settings.
 * Admin bar: "Clear cache" and "Clear this page".
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida\Admin;

use Rapida\Cache\DropIn;
use Rapida\Cache\Purger;
use Rapida\Contract\HasHooks;
use Rapida\Preload\Preloader;
use Rapida\Settings;

defined('ABSPATH') || exit;

final class Page implements HasHooks
{
    private const SLUG = 'rapida';

    /** Files counted at most for the status line. */
    private const WALK_CAP = 20000;

    public function registerHooks(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_filter('plugin_action_links_' . plugin_basename(RAPIDA_DIR . 'rapida.php'), [$this, 'actionLinks']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_post_rapida', [$this, 'handle']);
        add_action('admin_bar_menu', [$this, 'adminBar'], 90);
        add_action('admin_notices', [$this, 'notices']);
    }

    public static function url(): string
    {
        return admin_url('options-general.php?page=' . self::SLUG);
    }

    /**
     * @param array<int|string, string> $links
     * @return array<int|string, string>
     */
    public function actionLinks(array $links): array
    {
        array_unshift($links, sprintf('<a href="%s">%s</a>', esc_url(self::url()), esc_html__('Settings', 'rapida')));
        return $links;
    }

    public function menu(): void
    {
        add_options_page(__('Rapida', 'rapida'), __('Rapida', 'rapida'), 'manage_options', self::SLUG, [$this, 'render']);
    }

    public function assets(string $hook): void
    {
        if ($hook !== 'settings_page_' . self::SLUG) {
            return;
        }
        wp_enqueue_style('rapida-admin', RAPIDA_URL . 'assets/css/admin.css', [], RAPIDA_VERSION);
    }

    /**
     * Section id => [title, intro, fields]. Field: key => [type, label, help]. Types: bool, list, number, select.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, array{0: string, 1: string, 2: string}>}>
     */
    public static function sections(): array
    {
        return [
            'cache'   => [__('Page cache', 'rapida'), __('Pages are stored as static files and served before WordPress loads. Cart, checkout, account and visitors with something in the cart always get a fresh page.', 'rapida'), [
                'cache_mobile'            => ['bool', __('Cache pages for phones', 'rapida'), ''],
                'do_caching_mobile_files' => ['bool', __('Keep a separate copy for phones', 'rapida'), __('Needed when the theme prints different HTML on phones.', 'rapida')],
                'cache_logged_user'       => ['bool', __('Cache for logged-in users', 'rapida'), __('One private copy per login session. Leave off unless members browse a lot.', 'rapida')],
                'purge_cron_interval'     => ['number', __('Rebuild cached pages after', 'rapida'), __('0 keeps pages until content changes. Expired pages are warmed again from the sitemap.', 'rapida')],
                'purge_cron_unit'         => ['select', __('Unit', 'rapida'), ''],
                'cache_reject_uri'        => ['list', __('Never cache these URLs', 'rapida'), __('One path or pattern per line, for example /promo/(.*)', 'rapida')],
                'cache_reject_cookies'    => ['list', __('Never cache when these cookies are set', 'rapida'), __('Cookie name or the start of it.', 'rapida')],
                'cache_reject_ua'         => ['list', __('Never cache for these browsers', 'rapida'), __('Part of the user agent, for example a monitoring bot.', 'rapida')],
                'cache_query_strings'     => ['list', __('Cache these query parameters separately', 'rapida'), __('Any other parameter skips the cache. Tracking parameters (utm_, gclid, fbclid) are ignored.', 'rapida')],
                'cache_dynamic_cookies'   => ['list', __('Keep a separate copy per value of these cookies', 'rapida'), __('Exact cookie name, for example a currency or language cookie.', 'rapida')],
                'cache_mandatory_cookies' => ['list', __('Cache only for visitors with these cookies', 'rapida'), __('Exact cookie name. Visitors without it always get a fresh page.', 'rapida')],
                'cache_search'            => ['bool', __('Cache search results', 'rapida'), __('Short searches of letters and numbers only. Cleared whenever the home page is.', 'rapida')],
                'cache_purge_pages'       => ['list', __('Also clear these URLs when any post changes', 'rapida'), __('For example a page that lists the latest posts. Use (.*) for any path, for example /blog/(.*).', 'rapida')],
                'htaccess_rules'          => ['bool', __('Browser caching and compression rules', 'rapida'), __('Writes a marked block to .htaccess on Apache and LiteSpeed. Nothing is written on nginx.', 'rapida')],
            ]],
            'preload' => [__('Preload', 'rapida'), __('Pages are cached before the first visitor asks for them.', 'rapida'), [
                'manual_preload'       => ['bool', __('Warm the cache from the sitemap', 'rapida'), __('After a full clear and when pages expire.', 'rapida')],
                'preload_excluded_uri' => ['list', __('Never warm these URLs', 'rapida'), ''],
                'preload_sitemaps'     => ['list', __('Also warm the pages of these sitemaps', 'rapida'), __('One sitemap URL per line. The usual sitemap addresses are found without this.', 'rapida')],
                'preload_speed'        => ['number', __('Pages warmed per minute', 'rapida'), __('Lower it on small hosting. Warming also pauses while the server is busy.', 'rapida')],
                'preload_schedule'     => ['select', __('Warm the whole site again', 'rapida'), __('Catches pages added without a clear.', 'rapida')],
            ]],
        ];
    }

    /** @return array<string, string> Labels of a select setting's values. */
    private static function choices(string $key): array
    {
        $labels = [
            'HOUR_IN_SECONDS'   => __('hours', 'rapida'),
            'MINUTE_IN_SECONDS' => __('minutes', 'rapida'),
            'DAY_IN_SECONDS'    => __('days', 'rapida'),
            'disable'           => __('never', 'rapida'),
            'daily'             => __('daily', 'rapida'),
            'weekly'            => __('weekly', 'rapida'),
        ];
        return array_intersect_key($labels, array_flip(Settings::CHOICES[$key] ?? []));
    }

    public function adminBar(\WP_Admin_Bar $bar): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        $bar->add_node(['id' => 'rapida', 'title' => __('Rapida', 'rapida'), 'href' => self::url()]);
        $bar->add_node(['parent' => 'rapida', 'id' => 'rapida-clear', 'title' => __('Clear cache', 'rapida'), 'href' => self::action('clear')]);
        if (! is_admin()) {
            $bar->add_node(['parent' => 'rapida', 'id' => 'rapida-clear-url', 'title' => __('Clear this page', 'rapida'), 'href' => self::action('clear_url', ['url' => rawurlencode(home_url(add_query_arg([])))])]);
        }
    }

    /** @param array<string, string> $args */
    private static function action(string $do, array $args = []): string
    {
        return wp_nonce_url(add_query_arg(['action' => 'rapida', 'do' => $do] + $args, admin_url('admin-post.php')), 'rapida_' . $do);
    }

    public function handle(): void
    {
        $do = sanitize_key(wp_unslash((string) ($_REQUEST['do'] ?? ''))); // phpcs:ignore WordPress.Security.NonceVerification -- checked on the next line.
        if (! current_user_can('manage_options') || ! check_admin_referer('rapida_' . $do)) {
            wp_die(esc_html__('Not allowed.', 'rapida'), 403);
        }
        $message = '';
        switch ($do) {
            case 'save':
                $posted = (array) wp_unslash($_POST['rapida'] ?? []); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Settings::clean() sanitises every key by type.
                Settings::save($posted);
                $error = DropIn::install();
                if ($error === '') {
                    delete_transient('rapida_install_error');
                }
                $message = $error !== '' ? $error : __('Settings saved. Pages are rebuilt where the change affects them.', 'rapida');
                break;
            case 'clear':
                Purger::all();
                $message = Settings::on('manual_preload') ? __('Cache cleared. Preloading has started.', 'rapida') : __('Cache cleared.', 'rapida');
                break;
            case 'clear_url':
                $url = esc_url_raw(rawurldecode(sanitize_text_field(wp_unslash((string) ($_GET['url'] ?? '')))));
                Purger::url($url);
                wp_safe_redirect($url !== '' ? $url : home_url('/'));
                exit;
            case 'preload':
                $message = sprintf(
                    /* translators: %d: number of pages waiting to be warmed */
                    __('Preload started: %d pages queued.', 'rapida'),
                    (new Preloader())->crawlSitemap()
                );
                break;
            case 'preload_stop':
                Preloader::stop();
                $message = __('Preload stopped.', 'rapida');
                break;
            default:
                wp_die(esc_html__('Not allowed.', 'rapida'), 400);
        }
        set_transient('rapida_notice_' . get_current_user_id(), $message, 60);
        wp_safe_redirect(in_array($do, ['save', 'preload', 'preload_stop'], true) ? self::url() : (wp_get_referer() ? wp_get_referer() : self::url()));
        exit;
    }

    public function notices(): void
    {
        $notice = get_transient('rapida_notice_' . get_current_user_id());
        if (is_string($notice) && $notice !== '') {
            delete_transient('rapida_notice_' . get_current_user_id());
            printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($notice));
        }
        $error = get_transient('rapida_install_error');
        if (is_string($error) && $error !== '' && current_user_can('manage_options')) {
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html(sprintf(
                /* translators: %s: what stopped the page cache from being switched on */
                __('Rapida: %s', 'rapida'),
                $error
            )));
        }
    }

    /** Cached HTML files for this host, counted up to WALK_CAP. */
    private static function cachedPages(): string
    {
        $dir = DropIn::cacheDir() . '/' . DropIn::host();
        if (! is_dir($dir)) {
            return '0';
        }
        $count = 0;
        $seen  = 0;
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (++$seen > self::WALK_CAP) {
                    return number_format_i18n($count) . '+';
                }
                $count += str_ends_with($file->getFilename(), '.html') ? 1 : 0;
            }
        } catch (\UnexpectedValueException $e) {
            // A purge removed part of the tree while it was counted: the number is a lower bound.
            return number_format_i18n($count) . '+';
        }
        return number_format_i18n($count);
    }

    public function render(): void
    {
        $on      = defined('WP_CACHE') && WP_CACHE && is_file(WP_CONTENT_DIR . '/advanced-cache.php') && DropIn::config() !== [];
        $purged  = @filemtime(Purger::marker());
        $preload = Preloader::status();
        $values  = Settings::all();
        ?>
        <div class="wrap rapida">
            <h1><?php esc_html_e('Rapida', 'rapida'); ?></h1>

            <section class="rapida-card" aria-labelledby="rapida-status">
                <h2 id="rapida-status"><?php esc_html_e('Status', 'rapida'); ?></h2>
                <dl class="rapida-facts">
                    <div><dt><?php esc_html_e('Page cache', 'rapida'); ?></dt><dd class="<?php echo $on ? 'is-on' : 'is-off'; ?>"><?php echo $on ? esc_html__('On', 'rapida') : esc_html__('Off', 'rapida'); ?></dd></div>
                    <div><dt><?php esc_html_e('Cached pages', 'rapida'); ?></dt><dd><?php echo esc_html(self::cachedPages()); ?></dd></div>
                    <div><dt><?php esc_html_e('Last clear', 'rapida'); ?></dt><dd>
                        <?php
                        echo esc_html(false !== $purged
                            /* translators: %s: time since the cache was last cleared, for example "5 mins" */
                            ? sprintf(__('%s ago', 'rapida'), human_time_diff($purged))
                            : __('never', 'rapida'));
                        ?>
                    </dd></div>
                    <div><dt><?php esc_html_e('Preload waiting', 'rapida'); ?></dt><dd><?php echo esc_html(number_format_i18n($preload['queued'])); ?></dd></div>
                    <div><dt><?php esc_html_e('Warmed in this run', 'rapida'); ?></dt><dd><?php echo esc_html(number_format_i18n($preload['done'])); ?></dd></div>
                </dl>
                <?php if ($preload['busy'] > 0) : ?>
                    <p><?php esc_html_e('Preload is paused while the server is busy and goes on once the load drops.', 'rapida'); ?></p>
                <?php endif; ?>
                <p class="rapida-actions">
                    <a class="button button-primary" href="<?php echo esc_url(self::action('clear')); ?>"><?php esc_html_e('Clear cache', 'rapida'); ?></a>
                    <a class="button" href="<?php echo esc_url(self::action('preload')); ?>"><?php esc_html_e('Preload now', 'rapida'); ?></a>
                    <?php if ($preload['queued'] > 0) : ?>
                        <a class="button" href="<?php echo esc_url(self::action('preload_stop')); ?>"><?php esc_html_e('Stop preload', 'rapida'); ?></a>
                    <?php endif; ?>
                </p>
                <?php if ($preload['failed'] !== []) : ?>
                    <details>
                        <summary><?php echo esc_html(sprintf(
                            /* translators: %d: number of pages */
                            _n('%d page was not cached by the last preload', '%d pages were not cached by the last preload', count($preload['failed']), 'rapida'),
                            count($preload['failed'])
                        )); ?></summary>
                        <p><?php esc_html_e('Status 200 means the page loaded but was not stored: an exclusion rule or the page itself prevents caching. 0 means no answer in time.', 'rapida'); ?></p>
                        <ul>
                            <?php foreach ($preload['failed'] as $url => $code) : ?>
                                <li><code><?php echo (int) $code; ?></code> <a href="<?php echo esc_url((string) $url); ?>"><?php echo esc_html((string) $url); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>
            </section>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="rapida">
                <input type="hidden" name="do" value="save">
                <?php wp_nonce_field('rapida_save'); ?>
                <?php foreach (self::sections() as $id => [$title, $intro, $fields]) : ?>
                    <section class="rapida-card" aria-labelledby="rapida-<?php echo esc_attr($id); ?>">
                        <h2 id="rapida-<?php echo esc_attr($id); ?>"><?php echo esc_html($title); ?></h2>
                        <p class="rapida-intro"><?php echo esc_html($intro); ?></p>
                        <table class="form-table" role="presentation">
                            <?php foreach ($fields as $key => [$type, $label, $help]) : ?>
                                <?php self::field($key, $type, $label, $help, $values[$key] ?? null); ?>
                            <?php endforeach; ?>
                        </table>
                    </section>
                <?php endforeach; ?>
                <?php submit_button(__('Save settings', 'rapida')); ?>
            </form>
        </div>
        <?php
    }

    /** @param mixed $value */
    private static function field(string $key, string $type, string $label, string $help, $value): void
    {
        $id   = 'rapida-' . str_replace('_', '-', $key);
        $name = 'rapida[' . $key . ']';
        $desc = $help !== '' ? $id . '-help' : '';
        ?>
        <tr>
            <th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <?php if ($type === 'bool') : ?>
                    <input type="checkbox" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="1" <?php checked(! empty($value)); ?> <?php echo $desc !== '' ? 'aria-describedby="' . esc_attr($desc) . '"' : ''; ?>>
                <?php elseif ($type === 'number') : ?>
                    <input type="number" min="0" class="small-text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr((string) (int) $value); ?>" <?php echo $desc !== '' ? 'aria-describedby="' . esc_attr($desc) . '"' : ''; ?>>
                <?php elseif ($type === 'select') : ?>
                    <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" <?php echo $desc !== '' ? 'aria-describedby="' . esc_attr($desc) . '"' : ''; ?>>
                        <?php foreach (self::choices($key) as $choice => $choiceLabel) : ?>
                            <option value="<?php echo esc_attr($choice); ?>" <?php selected((string) $value, $choice); ?>><?php echo esc_html($choiceLabel); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else : ?>
                    <textarea class="large-text code" rows="3" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" <?php echo $desc !== '' ? 'aria-describedby="' . esc_attr($desc) . '"' : ''; ?>><?php echo esc_textarea(implode("\n", array_map('strval', (array) $value))); ?></textarea>
                <?php endif; ?>
                <?php if ($desc !== '') : ?>
                    <p class="description" id="<?php echo esc_attr($desc); ?>"><?php echo esc_html($help); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }
}
