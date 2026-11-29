<?php

declare(strict_types=1);

namespace KloudStack\Observability;

use KloudStack\Observability\Client\SnippetInjector;
use KloudStack\Observability\Collector\ExceptionCollector;
use KloudStack\Observability\Collector\RequestCollector;
use KloudStack\Observability\Context\AzureContext;
use KloudStack\Observability\Context\Correlation;
use KloudStack\Observability\Context\WordPressContext;
use KloudStack\Observability\Support\Guard;
use KloudStack\Observability\Support\Log;
use KloudStack\Observability\Telemetry\Buffer;
use KloudStack\Observability\Telemetry\Envelope;
use KloudStack\Observability\Telemetry\Privacy;
use KloudStack\Observability\Telemetry\Reporter;
use KloudStack\Observability\Telemetry\Sampler;
use KloudStack\Observability\Transport\CircuitBreaker;
use KloudStack\Observability\Transport\ResponseRelease;
use KloudStack\Observability\Transport\Transport;

defined('ABSPATH') || exit;

/**
 * Plugin container and wiring.
 *
 * Boot is ordered so that an unconfigured site costs almost nothing: configuration is resolved
 * first, and if the plugin has no credentials no collector is registered at all.
 */
final class Plugin
{
    public const MODE_MU       = 'mu';
    public const MODE_STANDARD = 'standard';

    /** @var Config */
    private $config;

    /** @var Settings */
    private $settings;

    /** @var Reporter|null */
    private $reporter = null;

    /** @var bool */
    private $booted = false;

    public function __construct(?Config $config = null, ?Settings $settings = null)
    {
        $this->config   = $config ?? new Config();
        $this->settings = $settings ?? new Settings();
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    /**
     * The active reporter, or null when telemetry is not running.
     *
     * Exposed so the diagnostics self-test can send a test item through exactly the same path
     * production telemetry takes, rather than a parallel implementation that could pass while the
     * real one is broken.
     */
    public function reporter(): ?Reporter
    {
        return $this->reporter;
    }

    /**
     * How the plugin was loaded.
     *
     * MU mode loads before regular plugins and therefore captures fatal errors raised while they
     * load; standard mode cannot. This is the only behavioural difference between the two, and
     * it is why KloudStack managed stacks keep the MU-loader. Reported in diagnostics.
     */
    public function loadMode(): string
    {
        return defined('KLOUDSTACK_OBS_DEFER_BOOT') ? self::MODE_MU : self::MODE_STANDARD;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        Guard::run(function (): void {
            // Runs before any setting is read. Materialises defaults into the options table so the
            // database — not a constant in this file — decides what an existing install does. This
            // is the only hook that works for both load modes: activation hooks do not fire on
            // update, and never fire at all for a must-use plugin.
            Upgrade::maybeRun();

            // Bridge the saved 'debug_log' option to the filter Log::enabled() reads. This MUST run
            // before anything logs, because Log memoises enabled() on first use — without it the
            // "Debug log" settings toggle writes its option but never actually enables logging.
            add_filter('kloudstack_obs_debug_log', fn (): bool => $this->settings->bool('debug_log'));

            $this->registerAdmin();
            $this->registerOptInNotice();

            if (!$this->config->isConfigured()) {
                $this->registerUnconfiguredNotice();

                return;
            }

            if (!$this->isTelemetryEnabled()) {
                Log::debug('Telemetry disabled by setting; collectors not registered.');

                return;
            }

            $this->registerCollectors();
        }, 'plugin.boot');
    }

    /**
     * Master kill switch, independent of whether credentials are present.
     */
    private function isTelemetryEnabled(): bool
    {
        return $this->settings->bool('enabled');
    }

    /**
     * Build the telemetry pipeline and register the collectors.
     *
     * Object construction here is cheap and allocation-only — no network, no database, no
     * filesystem. The expensive work happens after the response has been released.
     */
    private function registerCollectors(): void
    {
        $credentials = $this->config->credentials();

        if ($credentials === null) {
            return;
        }

        $azure = new AzureContext(
            $this->settings->string('cloud_role'),
            self::siteHost()
        );

        $wordpress = new WordPressContext(
            SCHEMA_VERSION,
            VERSION,
            $this->loadMode(),
            $this->config->isManaged()
        );

        $correlation = new Correlation();

        $privacy = new Privacy(
            $this->settings->bool('anonymise_ip'),
            $this->settings->queryAllowlist(),
            $this->settings->bool('header_tracking')
        );

        $this->reporter = new Reporter(
            new Envelope($credentials['ikey'], 'php:kloudstack_' . VERSION),
            new Buffer(),
            new Sampler($this->settings->samplingRate()),
            new Transport($credentials['endpoint'], new CircuitBreaker()),
            new ResponseRelease(),
            $azure,
            $wordpress,
            $correlation
        );

        // The exception collector registers first so its shutdown handler runs before the
        // request collector's. That ordering matters: a fatal must be recorded into the buffer
        // before the request collector flushes it, or the fatal is collected and then thrown away
        // with nothing to send it.
        (new ExceptionCollector($this->reporter))->register();
        (new RequestCollector($this->reporter, $this->settings, $privacy))->register();

        // REST routes are the authoritative operation name when a request is a REST call.
        //
        // rest_dispatch_request is the filter that carries the registered route pattern, such as
        // "/wp/v2/posts/(?P<id>[\d]+)". The requested path ("/wp/v2/posts/9145") would make every
        // post its own operation name. Only a genuine REST request is named this way, and only by
        // its first route: a page render that calls rest_do_request() internally (Elementor does,
        // for its global colours) must keep its own name, and a batch request is "/batch/v1"
        // rather than whichever sub-request ran last.
        add_filter('rest_dispatch_request', Guard::wrap(
            static function ($result, $request, $route) {
                if (
                    defined('REST_REQUEST') && constant('REST_REQUEST')
                    && !isset($GLOBALS['kloudstack_obs_rest_route'])
                    && is_string($route)
                ) {
                    $GLOBALS['kloudstack_obs_rest_route'] = $route;
                }

                return $result;
            },
            'rest.route_capture'
        ), 10, 3);

        if (!is_admin()) {
            (new SnippetInjector($this->config, $this->settings, $correlation, $azure))->register();
        }

        Log::debug('Telemetry collectors registered.', [
            'source'    => $this->config->source(),
            'load_mode' => $this->loadMode(),
            'role'      => $azure->role(),
        ]);
    }

    /**
     * The site's host, used as a cloud role fallback when Azure metadata is unavailable.
     */
    private static function siteHost(): string
    {
        if (!function_exists('home_url')) {
            return '';
        }

        $host = wp_parse_url((string) home_url(), PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /**
     * Admin surface.
     *
     * Phase E of the implementation plan.
     */
    private function registerAdmin(): void
    {
        if (!is_admin()) {
            return;
        }

        // Registered even when the plugin is unconfigured — that is precisely when an
        // administrator needs the settings page and the self-test.
        (new Admin\SettingsPage($this->config, $this->settings, $this))->register();
        (new Admin\SiteHealth($this->config, $this->settings, $this))->register();
    }

    /**
     * Tell administrators why nothing is being collected.
     *
     * Only shown to users who could actually fix it, and suppressed on managed stacks where the
     * connection string arrives from the environment and an empty value means a provisioning
     * problem rather than a configuration one.
     */
    /**
     * Tell the owner when an upgrade left telemetry off without them ever choosing that.
     *
     * v2.0.1 flipped the telemetry defaults to false for WordPress.org guidelines 7 and 9. On any
     * install that had never saved the settings page, nothing was stored, so that flip stopped
     * telemetry silently. Turning it back on automatically would recreate exactly what the review
     * objected to, so the plugin says so instead and leaves the choice where it belongs.
     *
     * Dismissible, and dismissal is remembered — a notice that returns on every page load is a
     * notice people learn to ignore.
     */
    private function registerOptInNotice(): void
    {
        if (!is_admin() || !Upgrade::noticeIsPending()) {
            return;
        }

        add_action('admin_init', Guard::wrap(static function (): void {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only; check_admin_referer() below is the actual verification.
            if (!isset($_GET[PREFIX . 'dismiss_notice']) || !current_user_can('manage_options')) {
                return;
            }

            check_admin_referer(PREFIX . 'dismiss_notice');
            Upgrade::dismissNotice();

            wp_safe_redirect(remove_query_arg([PREFIX . 'dismiss_notice', '_wpnonce']));
            exit;
        }, 'admin.optin_notice_dismiss'));

        add_action('admin_notices', Guard::wrap(static function (): void {
            if (!current_user_can('manage_options')) {
                return;
            }

            $dismiss = wp_nonce_url(
                add_query_arg(PREFIX . 'dismiss_notice', '1'),
                PREFIX . 'dismiss_notice'
            );

            printf(
                '<div class="notice notice-warning"><p>%s</p>'
                    . '<p><a href="%s" class="button button-primary">%s</a> <a href="%s">%s</a></p></div>',
                esc_html__(
                    'KloudStack Observability for Azure now requires telemetry to be switched on explicitly, so it is currently off on this site. Earlier versions defaulted it on, which WordPress.org guidelines do not allow. Nothing is being collected until you enable it.',
                    'kloudstack-azure-observability'
                ),
                esc_url(Admin\SettingsPage::pageUrl()),
                esc_html__('Review telemetry settings', 'kloudstack-azure-observability'),
                esc_url($dismiss),
                esc_html__('Dismiss', 'kloudstack-azure-observability')
            );
        }, 'admin.optin_notice'));
    }

    private function registerUnconfiguredNotice(): void
    {
        if ($this->config->isManaged()) {
            return;
        }

        add_action('admin_notices', Guard::wrap(static function (): void {
            if (!current_user_can('manage_options')) {
                return;
            }

            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__(
                    'KloudStack Observability for Azure is active but has no Application Insights connection string, so no telemetry is being collected.',
                    'kloudstack-azure-observability'
                )
            );
        }, 'admin.unconfigured_notice'));
    }
}
