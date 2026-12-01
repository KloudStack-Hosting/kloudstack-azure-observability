<?php

declare(strict_types=1);

namespace KloudStack\Observability\Collector;

use KloudStack\Observability\Context\Correlation;
use KloudStack\Observability\Context\WordPressContext;
use KloudStack\Observability\Settings;
use KloudStack\Observability\Support\Guard;
use KloudStack\Observability\Telemetry\Privacy;
use KloudStack\Observability\Telemetry\Reporter;

defined('ABSPATH') || exit;

/**
 * Request telemetry.
 *
 * Registers a shutdown handler at construction time so it fires for every request, including
 * those that end before WordPress finishes initialising — a fatal during plugin load still
 * produces a request item.
 *
 * The exclusion rules matter more than the collection does. Cron, heartbeat and health checks are
 * high-volume and low-value: including them inflates the customer's ingestion bill and drags
 * every performance percentile toward background work that no visitor is waiting on.
 */
final class RequestCollector
{
    /**
     * Paths excluded regardless of settings.
     *
     * These are machine traffic. A site owner who wants them can add them back through the
     * kloudstack_obs_exclude_request filter.
     */
    private const ALWAYS_EXCLUDE = [
        '#/wp-cron\.php#',
        '#/xmlrpc\.php#',
        '#/wp-admin/admin-ajax\.php.*action=heartbeat#',

        /*
         * Platform health probes. A hosting provider's uptime check runs every few seconds and is
         * not the site's traffic, but it looks exactly like it: on a quiet site it can be over 99%
         * of recorded requests, which both drowns the real data — "slowest routes" ranks the probe
         * — and bills the owner for storing it. Measured on one stack: 1,929 of 1,939 requests in
         * 24 hours were the probe.
         */
        // Matched WITHOUT the /wp-json prefix on purpose. The target is path + query string, and a
        // site on plain permalinks reaches the same route as /?rest_route=/custom/v1/healthcheck,
        // which a /wp-json-anchored pattern would miss entirely — so the probe would go on being
        // recorded on exactly the sites least likely to notice.
        '#/custom/v1/healthcheck#',

        // The hosting platform's own management API — status, plugin and theme inventory,
        // self-update, MU-plugin push. Same argument as the probe above: it is the host calling
        // the site, not the site's traffic. It is low volume, so this is not about cost; it is
        // that these calls are slow by nature (they do real work) and were topping "slowest
        // routes" at five seconds, making the panel describe US rather than the customer's site.
        '#/kloudstack/v1/#',
    ];

    /**
     * The route name for a page WordPress answered as not found.
     *
     * A 404 matches whichever rewrite rule its path happens to fit — a request for "/.env" fits
     * the page rule — so naming it by that rule files scanner traffic under a real route. On one
     * site 170 of the 179 requests named "GET /{x}" were 404s from scanners, each a full themed
     * page render, and they made every page look slow. One name of their own keeps the routes
     * honest and makes that traffic visible as what it is.
     */
    public const NOT_FOUND = '(not found)';

    /** @var Reporter */
    private $reporter;

    /** @var Settings */
    private $settings;

    /** @var Privacy */
    private $privacy;

    /** @var float */
    private $startTime;

    /** @var bool */
    private $registered = false;

    public function __construct(Reporter $reporter, Settings $settings, Privacy $privacy)
    {
        $this->reporter  = $reporter;
        $this->settings  = $settings;
        $this->privacy   = $privacy;
        $this->startTime = self::requestStart();
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;

        register_shutdown_function(Guard::wrap([$this, 'onShutdown'], 'request.shutdown'));
    }

    /**
     * Collect the request and flush.
     *
     * Always flushes, even when this request is excluded: an exception collected earlier in the
     * same request still needs transmitting, and the response still needs releasing.
     */
    public function onShutdown(): void
    {
        if (!$this->isExcluded()) {
            $this->collect();
        }

        $this->reporter->flush();
    }

    private function collect(): void
    {
        $method     = self::method();
        $path       = self::path();
        $url        = $this->privacy->scrubUrl(self::url());
        $status     = self::responseCode();
        $durationMs = (microtime(true) - $this->startTime) * 1000;

        $name = self::routeName($method, $path);

        // Passed as a tag rather than a dimension: ai.location.ip is what Azure's Users,
        // Sessions and Location views read. It is already anonymised by Privacy.
        $clientIp = $this->privacy->clientIp();

        $this->reporter->trackRequest($name, $url, $durationMs, $status, [], $clientIp);
    }

    /**
     * Whether this request should produce telemetry.
     */
    public function isExcluded(): bool
    {
        // Non-web contexts never produce request telemetry. WP-CLI in particular would otherwise
        // report every command as a request with a nonsensical duration.
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return true;
        }

        $context = WordPressContext::requestContext();

        if ($context === WordPressContext::CONTEXT_CLI) {
            return true;
        }

        if ($context === WordPressContext::CONTEXT_CRON && !$this->settings->bool('track_cron')) {
            return true;
        }

        if (
            !$this->settings->bool('track_admin')
            && in_array($context, [WordPressContext::CONTEXT_ADMIN, WordPressContext::CONTEXT_AJAX], true)
        ) {
            return true;
        }

        $target = self::path() . '?' . self::queryString();

        foreach (self::ALWAYS_EXCLUDE as $pattern) {
            if (preg_match($pattern, $target) === 1) {
                return true;
            }
        }

        foreach ($this->settings->stringList('excluded_paths') as $pattern) {
            if (self::matchesUserPattern($pattern, $target)) {
                return true;
            }
        }

        return (bool) apply_filters('kloudstack_obs_exclude_request', false, $target, $context);
    }

    /**
     * Match a user-supplied exclusion pattern.
     *
     * Patterns are treated as substrings unless delimited as a regular expression. An invalid
     * regular expression from the settings page must not produce a PHP warning on every request,
     * so the match is attempted defensively and a failure means "does not match" rather than an
     * error.
     */
    private static function matchesUserPattern(string $pattern, string $target): bool
    {
        if ($pattern === '') {
            return false;
        }

        $isRegex = strlen($pattern) > 2
            && $pattern[0] === '#'
            && substr($pattern, -1) === '#';

        if (!$isRegex) {
            return strpos($target, $pattern) !== false;
        }

        $result = @preg_match($pattern, $target); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        return $result === 1;
    }

    /**
     * The request start time.
     *
     * REQUEST_TIME_FLOAT is set by PHP when the request began, which is earlier and more accurate
     * than anything this plugin could observe — it predates WordPress loading at all.
     */
    private static function requestStart(): float
    {
        if (isset($_SERVER['REQUEST_TIME_FLOAT']) && is_numeric($_SERVER['REQUEST_TIME_FLOAT'])) {
            return (float) $_SERVER['REQUEST_TIME_FLOAT'];
        }

        return microtime(true);
    }

    private static function responseCode(): int
    {
        $code = http_response_code();

        return is_int($code) && $code > 0 ? $code : 200;
    }

    private static function method(): string
    {
        return strtoupper(self::server('REQUEST_METHOD')) ?: 'GET';
    }

    private static function url(): string
    {
        $scheme = self::isHttps() ? 'https' : 'http';
        $host   = self::server('HTTP_HOST') ?: 'unknown';
        $uri    = self::server('REQUEST_URI') ?: '/';

        return $scheme . '://' . $host . $uri;
    }

    private static function path(): string
    {
        $uri  = self::server('REQUEST_URI') ?: '/';
        $path = wp_parse_url($uri, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    private static function queryString(): string
    {
        return self::server('QUERY_STRING');
    }

    /**
     * Whether the request reached the site over TLS.
     *
     * Behind Front Door and App Service the connection to PHP is plain HTTP, so the forwarded
     * protocol header is authoritative for what the visitor actually used.
     */
    private static function isHttps(): bool
    {
        $forwarded = strtolower(self::server('HTTP_X_FORWARDED_PROTO'));

        if ($forwarded !== '') {
            return $forwarded === 'https';
        }

        $https = strtolower(self::server('HTTPS'));

        return $https !== '' && $https !== 'off';
    }

    /**
     * A route template from WordPress, when one is available.
     *
     * REST routes are authoritative; rewrite rules are the next best thing. Both are far better
     * than inferring structure from the URL.
     */
    private static function matchedRoute(): string
    {
        if (isset($GLOBALS['kloudstack_obs_rest_route']) && is_string($GLOBALS['kloudstack_obs_rest_route'])) {
            return self::readableRestRoute($GLOBALS['kloudstack_obs_rest_route']);
        }

        // A REST request that never reached a route (no match, or refused before dispatch) has no
        // pattern to report. Its rewrite rule is "^wp-json/(.*)?", which would fold every such
        // request into one meaningless name, so the path is genericised instead.
        if (defined('REST_REQUEST') && constant('REST_REQUEST')) {
            return '';
        }

        if (isset($GLOBALS['wp']) && is_object($GLOBALS['wp'])) {
            $wp = $GLOBALS['wp'];

            if (isset($wp->matched_rule) && is_string($wp->matched_rule) && $wp->matched_rule !== '') {
                return self::readableRule($wp->matched_rule, self::ruleSegmentNames($wp->matched_rule));
            }
        }

        return '';
    }

    /**
     * The operation name for the request that is finishing, from what WordPress decided about it.
     */
    public static function routeName(string $method, string $path): string
    {
        if (self::isNotFound()) {
            return strtoupper($method) . ' ' . self::NOT_FOUND;
        }

        return Correlation::operationName($method, $path, self::matchedRoute());
    }

    /**
     * Whether WordPress answered this front-end request as not found.
     *
     * Read from the main query's is_404 property rather than is_404(), which raises a "doing it
     * wrong" notice when the query never ran — as it does not when a request dies early.
     */
    private static function isNotFound(): bool
    {
        if (defined('REST_REQUEST') && constant('REST_REQUEST')) {
            return false;
        }

        return isset($GLOBALS['wp_query']) && is_object($GLOBALS['wp_query'])
            && isset($GLOBALS['wp_query']->is_404) && $GLOBALS['wp_query']->is_404 === true;
    }

    /**
     * What each capture group in a rewrite rule stands for, by group number.
     *
     * Every rule maps to a query template such as
     * "index.php?year=$matches[1]&monthnum=$matches[2]", which names its groups for us. The rules
     * are already loaded by the time a request finishes, so this costs no query.
     *
     * @return array<int, string>
     */
    private static function ruleSegmentNames(string $rule): array
    {
        if (!isset($GLOBALS['wp_rewrite']) || !is_object($GLOBALS['wp_rewrite'])) {
            return [];
        }

        $rewrite = $GLOBALS['wp_rewrite'];

        if (!method_exists($rewrite, 'wp_rewrite_rules')) {
            return [];
        }

        $rules = $rewrite->wp_rewrite_rules();

        if (!is_array($rules) || !isset($rules[$rule]) || !is_string($rules[$rule])) {
            return [];
        }

        return self::segmentNames($rules[$rule]);
    }

    /**
     * Group numbers and names from a rewrite rule's query template.
     *
     * @return array<int, string>
     */
    public static function segmentNames(string $queryTemplate): array
    {
        preg_match_all('/[?&]([A-Za-z_][\w-]*)=\$matches\[(\d+)\]/', $queryTemplate, $found, PREG_SET_ORDER);

        $names = [];

        foreach ($found as $match) {
            $names[(int) $match[2]] = $match[1];
        }

        return $names;
    }

    /**
     * Turn a rewrite rule into something readable.
     *
     * WordPress rewrite rules are regular expressions such as
     * "([0-9]{4})/([0-9]{1,2})/([^/]+)/?$". As an operation name that is accurate but unreadable,
     * so capture groups become placeholders.
     *
     * Collapsing groups needs to be iterative. A single pass over "\([^)]*\)" cannot handle nested
     * groups such as "(?:/([0-9]+))?" — it consumes the inner group and leaves the outer closing
     * ")?" stranded. A live site produced the operation name "GET /{x}{x})?" that way, which is
     * both meaningless and leaks regex syntax into Azure Monitor.
     *
     * Groups whose meaning is known — from the rule's query template, see segmentNames() — take
     * that name, so a date permalink reads "/{year}/{monthnum}/{day}/{name}" rather than
     * "/{x}/{x}/{x}/{x}". An optional trailing part, such as the page number on a post, is dropped:
     * the name describes the route, not which of its variants was requested.
     *
     * @param array<int, string> $names Capture group number => name.
     */
    public static function readableRule(string $rule, array $names = []): string
    {
        if ($names !== []) {
            $rule = self::nameGroups($rule, $names);
        }

        // Collapse innermost groups repeatedly until none remain. Bounded because each pass must
        // shorten the string, and a malformed rule must not spin.
        for ($pass = 0; $pass < 10; ++$pass) {
            $collapsed = preg_replace(
                [
                    '/\(\?:[^()]*\)\?/',
                    '/\((?:\?[:=!][^()]*|[^()]*)\)(?:\{[\d,]+\}|[*+?])?/',
                ],
                ['', '{x}'],
                $rule
            );

            if (!is_string($collapsed) || $collapsed === $rule) {
                break;
            }

            $rule = $collapsed;
        }

        // Strip regex anchors and quantifiers that survive at the edges, and make optional slashes
        // plain ones: core's "page/?([0-9]{1,})/?$" otherwise names itself "/page/?{x}".
        $rule = str_replace(['/?', '?$', '$', '^'], ['/', '', '', ''], $rule);

        // Collapse runs of adjacent placeholders: "{x}{x}" reads as one unknown segment, not two.
        $rule = (string) preg_replace('/(\{x\})+/', '{x}', $rule);

        // Anything still carrying regex punctuation is not usable as a name. Better to report a
        // generic route than a malformed one that fragments the operation-name dimension.
        if (preg_match('/[()\[\]|\\\\?]/', $rule) === 1) {
            return '';
        }

        $rule = trim($rule, '/');

        return $rule === '' ? '/' : '/' . $rule;
    }

    /**
     * Replace each named capture group, with any quantifier after it, by "{name}".
     *
     * Capture groups are numbered by their opening parenthesis, skipping escaped ones, those
     * inside a character class and non-capturing "(?" groups — the numbering $matches[n] uses.
     * When a named group sits inside another named group, the outer one wins.
     *
     * @param array<int, string> $names
     */
    private static function nameGroups(string $rule, array $names): string
    {
        $spans  = [];
        $open   = [];
        $number = 0;
        $length = strlen($rule);

        for ($i = 0; $i < $length; ++$i) {
            $char = $rule[$i];

            if ($char === '\\') {
                ++$i;
            } elseif ($char === '[') {
                // Skip the class: a parenthesis inside "[^()]" is not a group.
                for (++$i; $i < $length && $rule[$i] !== ']'; ++$i) {
                    if ($rule[$i] === '\\') {
                        ++$i;
                    }
                }
            } elseif ($char === '(') {
                $open[] = [$i, ($rule[$i + 1] ?? '') === '?' ? 0 : ++$number];
            } elseif ($char === ')' && $open !== []) {
                [$start, $group] = array_pop($open);

                if ($group > 0 && isset($names[$group])) {
                    $end = $i + 1;

                    if (preg_match('/\G(?:\{[\d,]+\}|[*+?])/', $rule, $quantifier, 0, $end) === 1) {
                        $end += strlen($quantifier[0]);
                    }

                    $spans[$start] = [$end, $names[$group]];
                }
            }
        }

        ksort($spans);

        $named = '';
        $from  = 0;

        foreach ($spans as $start => [$end, $name]) {
            if ($start < $from) {
                continue;
            }

            $named .= substr($rule, $from, $start - $from) . '{' . $name . '}';
            $from   = $end;
        }

        return $named . substr($rule, $from);
    }

    /**
     * Turn a registered REST route pattern into something readable.
     *
     * REST patterns name their segments, as in "/wp/v2/posts/(?P<id>[\d]+)", so a named group
     * becomes that name: "/wp/v2/posts/{id}". Anything left over is handled as a rewrite rule.
     */
    public static function readableRestRoute(string $route): string
    {
        // Bounded for the same reason as readableRule(): each pass must shorten the string.
        for ($pass = 0; $pass < 10; ++$pass) {
            $named = preg_replace('/\(\?P?<([A-Za-z_]\w*)>[^()]*\)/', '{$1}', $route);

            if (!is_string($named) || $named === $route) {
                break;
            }

            $route = $named;
        }

        return self::readableRule($route);
    }

    private static function server(string $key): string
    {
        if (!isset($_SERVER[$key]) || !is_string($_SERVER[$key])) {
            return '';
        }

        return trim(sanitize_text_field(wp_unslash($_SERVER[$key])));
    }
}
