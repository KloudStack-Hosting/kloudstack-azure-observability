<?php

declare(strict_types=1);

namespace KloudStack\Observability\Tests\Unit;

use KloudStack\Observability\Collector\RequestCollector;
use PHPUnit\Framework\TestCase;

/**
 * The operation name a finished request gets, from the globals WordPress leaves behind.
 *
 * @covers \KloudStack\Observability\Collector\RequestCollector::routeName
 */
final class RouteNameTest extends TestCase
{
    private const PAGE_RULE = '(.?.+?)(?:/([0-9]+))?/?$';

    protected function setUp(): void
    {
        parent::setUp();
        unset($GLOBALS['wp'], $GLOBALS['wp_query'], $GLOBALS['wp_rewrite'], $GLOBALS['kloudstack_obs_rest_route']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp'], $GLOBALS['wp_query'], $GLOBALS['wp_rewrite'], $GLOBALS['kloudstack_obs_rest_route']);
        parent::tearDown();
    }

    public function testAPageIsNamedByItsRulesQueryVars(): void
    {
        $this->matched(self::PAGE_RULE, 'index.php?pagename=$matches[1]&page=$matches[2]', false);

        self::assertSame('GET /{pagename}', RequestCollector::routeName('GET', '/about-us/'));
    }

    /**
     * Scanner traffic: "/.env" fits the page rule, but WordPress found nothing to serve.
     */
    public function testANotFoundRequestIsNotNamedByTheRuleItHappenedToMatch(): void
    {
        $this->matched(self::PAGE_RULE, 'index.php?pagename=$matches[1]&page=$matches[2]', true);

        self::assertSame('GET (not found)', RequestCollector::routeName('get', '/.env'));
    }

    public function testWithoutTheRewriteRulesTheGroupsStayGeneric(): void
    {
        $this->matched(self::PAGE_RULE, null, false);

        self::assertSame('GET /{x}', RequestCollector::routeName('GET', '/about-us/'));
    }

    /**
     * A request that died before the main query ran has no 404 verdict to read.
     */
    public function testNoQueryMeansNotA404(): void
    {
        self::assertSame('GET /{id}', RequestCollector::routeName('GET', '/9145'));
    }

    /**
     * Runs isolated because it defines REST_REQUEST, and a constant cannot be undefined once set.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testARestRequestKeepsItsRouteEvenWhenTheMainQueryIsA404(): void
    {
        define('REST_REQUEST', true);
        $GLOBALS['kloudstack_obs_rest_route'] = '/wp/v2/posts/(?P<id>[\d]+)';
        $this->matched(self::PAGE_RULE, null, true);

        self::assertSame('GET /wp/v2/posts/{id}', RequestCollector::routeName('GET', '/wp-json/wp/v2/posts/9'));
    }

    private function matched(string $rule, ?string $template, bool $notFound): void
    {
        $wp               = new \stdClass();
        $wp->matched_rule = $rule;
        $GLOBALS['wp']    = $wp;

        $query                = new \stdClass();
        $query->is_404        = $notFound;
        $GLOBALS['wp_query']  = $query;

        if ($template !== null) {
            $GLOBALS['wp_rewrite'] = new class ($rule, $template) {
                /** @var array<string, string> */
                private $rules;

                public function __construct(string $rule, string $template)
                {
                    $this->rules = [$rule => $template];
                }

                /**
                 * @return array<string, string>
                 */
                public function wp_rewrite_rules(): array // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps
                {
                    return $this->rules;
                }
            };
        }
    }
}
