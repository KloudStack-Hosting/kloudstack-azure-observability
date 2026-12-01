<?php

declare(strict_types=1);

namespace KloudStack\Observability\Tests\Unit;

use KloudStack\Observability\Collector\RequestCollector;
use PHPUnit\Framework\TestCase;

/**
 * Operation names must never contain regex syntax.
 *
 * A live site produced the operation name "GET /{x}{x})?" from the rewrite rule
 * "(.?.+?)(?:/([0-9]+))?/?$" — a single-pass group collapse consumed the inner group and left the
 * outer ")?" stranded. Meaningless as a name, and it leaks regex into Azure Monitor where it
 * fragments the operation-name dimension.
 *
 * @covers \KloudStack\Observability\Collector\RequestCollector::readableRule
 * @covers \KloudStack\Observability\Collector\RequestCollector::readableRestRoute
 * @covers \KloudStack\Observability\Collector\RequestCollector::segmentNames
 */
final class RouteNormalisationTest extends TestCase
{
    /**
     * @dataProvider rewriteRules
     */
    public function testRewriteRulesProduceCleanNames(string $rule, string $expected): void
    {
        self::assertSame($expected, RequestCollector::readableRule($rule));
    }

    /**
     * Real WordPress rewrite rules.
     *
     * @return array<string, array{string, string}>
     */
    public static function rewriteRules(): array
    {
        return [
            'nested group (the live failure)' => ['(.?.+?)(?:/([0-9]+))?/?$', '/{x}'],
            // Three separated segments stay three. Collapsing them would destroy the route's
            // shape — /2026/07/some-post and /shop/cat/item are not the same route.
            'date archive'                    => ['([0-9]{4})/([0-9]{1,2})/([^/]+)/?$', '/{x}/{x}/{x}'],
            'category'                        => ['category/(.+?)/?$', '/category/{x}'],
            'woocommerce product'             => ['shop/(.+?)/?$', '/shop/{x}'],
            // Live as "GET /page/?{x}": the optional slash before the group leaked its "?".
            'paged home'                      => ['page/?([0-9]{1,})/?$', '/page/{x}'],
            'paged category'                  => ['category/(.+?)/page/?([0-9]{1,})/?$', '/category/{x}/page/{x}'],
            'no groups'                       => ['sitemap\.xml$', ''],
            'trailing slash only'             => ['/?$', '/'],
        ];
    }

    /**
     * @dataProvider rewriteRules
     */
    public function testNoOutputEverContainsRegexSyntax(string $rule): void
    {
        $name = RequestCollector::readableRule($rule);

        self::assertDoesNotMatchRegularExpression(
            '/[()\[\]|\\?$^]/',
            $name,
            'Operation name "' . $name . '" leaks regex syntax from rule "' . $rule . '".'
        );
    }

    public function testAlternationIsRejectedRatherThanMangled(): void
    {
        // "feed/(feed|rdf|rss|rss2|atom)/?$" — an alternation of literals. Rather than emit
        // something half-parsed, reject it so the caller falls back to path-based naming.
        $name = RequestCollector::readableRule('feed/(feed|rdf|rss|rss2|atom)/?$');

        self::assertDoesNotMatchRegularExpression('/[()|]/', $name);
    }

    public function testAdjacentPlaceholdersCollapse(): void
    {
        // "{x}{x}" reads as one unknown segment, not two.
        self::assertSame('/{x}', RequestCollector::readableRule('([0-9]+)([a-z]+)$'));
    }

    public function testMalformedRuleDoesNotHang(): void
    {
        // A rule that cannot be fully collapsed must terminate and be rejected, not spin.
        $start = microtime(true);
        $name  = RequestCollector::readableRule(str_repeat('((((', 50) . 'x');

        self::assertLessThan(1.0, microtime(true) - $start, 'Normalisation must be bounded.');
        self::assertSame('', $name);
    }

    /**
     * A REST request is named by its registered pattern, never by the requested path.
     *
     * Naming by path made "GET /elementor/v1/globals/colors/df81881" and 335 separate
     * "/wp/v2/posts/<id>" names on one site in a week.
     *
     * @dataProvider restRoutes
     */
    public function testRestRoutesUseTheirSegmentNames(string $route, string $expected): void
    {
        self::assertSame($expected, RequestCollector::readableRestRoute($route));
    }

    /**
     * Patterns as core and common plugins register them.
     *
     * @return array<string, array{string, string}>
     */
    public static function restRoutes(): array
    {
        return [
            'no parameters'        => ['/wp/v2/posts', '/wp/v2/posts'],
            'core post by id'      => ['/wp/v2/posts/(?P<id>[\d]+)', '/wp/v2/posts/{id}'],
            'two named segments'   => [
                '/wp/v2/posts/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)',
                '/wp/v2/posts/{parent}/revisions/{id}',
            ],
            'elementor global'     => [
                '/elementor/v1/globals/colors/(?P<id>[\w\-]+)',
                '/elementor/v1/globals/colors/{id}',
            ],
            'named without P'      => ['/wc/v3/orders/(?<id>[\d]+)', '/wc/v3/orders/{id}'],
            // A named group with a group inside cannot take its name; it still must not leak regex.
            'nested inside named'  => [
                '/wp/v2/templates/(?P<id>([^\/:<>\*\?"\|]+(?:\/[^\/:<>\*\?"\|]+)?)[\/\w%-]+)',
                '/wp/v2/templates/{x}',
            ],
            'root namespace index' => ['/', '/'],
        ];
    }

    /**
     * Rewrite rules take their segment names from the rule's own query template.
     *
     * @dataProvider namedRewriteRules
     */
    public function testRewriteRulesUseTheirQueryVarNames(string $rule, string $template, string $expected): void
    {
        self::assertSame($expected, RequestCollector::readableRule($rule, RequestCollector::segmentNames($template)));
    }

    /**
     * Rule => query template pairs as WordPress core and WooCommerce generate them.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function namedRewriteRules(): array
    {
        return [
            // The optional page number is a variant of the route, not part of its name.
            'page'                 => [
                '(.?.+?)(?:/([0-9]+))?/?$',
                'index.php?pagename=$matches[1]&page=$matches[2]',
                '/{pagename}',
            ],
            'date permalink'       => [
                '([0-9]{4})/([0-9]{1,2})/([0-9]{1,2})/([^/]+)(?:/([0-9]+))?/?$',
                'index.php?year=$matches[1]&monthnum=$matches[2]&day=$matches[3]&name=$matches[4]&page=$matches[5]',
                '/{year}/{monthnum}/{day}/{name}',
            ],
            'paged category'       => [
                'category/(.+?)/page/?([0-9]{1,})/?$',
                'index.php?category_name=$matches[1]&paged=$matches[2]',
                '/category/{category_name}/page/{paged}',
            ],
            // An alternation is unreadable as regex but perfectly readable once named.
            'category feed'        => [
                'category/(.+?)/(feed|rdf|rss|rss2|atom)/?$',
                'index.php?category_name=$matches[1]&feed=$matches[2]',
                '/category/{category_name}/{feed}',
            ],
            'paged home'           => ['page/?([0-9]{1,})/?$', 'index.php?&paged=$matches[1]', '/page/{paged}'],
            'woocommerce product'  => ['product/([^/]+)/?$', 'index.php?product=$matches[1]', '/product/{product}'],
            // A parenthesis inside a character class is not a group and must not shift numbering.
            'class with parens'    => [
                'shop/([^()/]+)/([0-9]+)/?$',
                'index.php?product_cat=$matches[1]&paged=$matches[2]',
                '/shop/{product_cat}/{paged}',
            ],
            'unnamed group stays'  => [
                'tag/([^/]+)/([^/]+)/?$',
                'index.php?tag=$matches[1]',
                '/tag/{tag}/{x}',
            ],
        ];
    }

    /**
     * @dataProvider namedRewriteRules
     */
    public function testNamedRewriteRulesNeverContainRegexSyntax(string $rule, string $template): void
    {
        $name = RequestCollector::readableRule($rule, RequestCollector::segmentNames($template));

        self::assertDoesNotMatchRegularExpression('/[()\[\]|\\\\?$^<>]/', $name);
    }

    /**
     * @dataProvider restRoutes
     */
    public function testRestRouteNamesNeverContainRegexSyntax(string $route): void
    {
        $name = RequestCollector::readableRestRoute($route);

        self::assertDoesNotMatchRegularExpression(
            '/[()\[\]|\\\\?$^<>]/',
            $name,
            'Operation name "' . $name . '" leaks regex syntax from route "' . $route . '".'
        );
    }
}
