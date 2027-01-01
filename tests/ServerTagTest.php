<?php

namespace AdUnblock\ServerTagLaravel\Tests;

use AdUnblock\ServerTagLaravel\ServerTagServiceProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;

class ServerTagTest extends TestCase
{
    private const SOURCES = 'https://sources.example/api/vendor_scripts';
    private const SCRIPT_1 = 'https://one.example/a.js';
    private const SCRIPT_2 = 'https://two.example/b.js';

    /** @var callable the answer of SOURCES/outage, given the request's options */
    private $answer;

    protected function getPackageProviders($app)
    {
        return [ServerTagServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([
            'sources.example/api/vendor_scripts/empty*' => Http::response([]),
            'sources.example/api/vendor_scripts/outage*' => function ($request, $options) {
                return ($this->answer)($options);
            },
            '*' => Http::response([self::SCRIPT_1, self::SCRIPT_2]),
        ]);
    }

    private function visit(string $url): void
    {
        $this->app->instance('request', Request::create($url));
    }

    /** @return array<int, string|null> the domain each sources request named */
    private function requestedDomains(): array
    {
        return Http::recorded()->map(function ($pair) {
            /** @var ClientRequest $request */
            $request = $pair[0];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            return $query['domain'] ?? null;
        })->all();
    }

    public function testDefaultTagOrderAndFirstUrlOnly(): void
    {
        $this->assertSame(
            '<script data-cfasync="false" nowprocket src="' . self::SCRIPT_1 . '" async></script>',
            server_tag(self::SOURCES)
        );
    }

    public function testScriptAttributesComeAfterSrc(): void
    {
        $this->assertSame(
            '<script data-cfasync="false" nowprocket src="' . self::SCRIPT_1 . '" async data-code="12345678"></script>',
            server_tag(self::SOURCES, 300, null, ['data-code' => '12345678'])
        );
    }

    public function testCallerDataCfasyncStaysAheadOnceAndDefaultsCanBeDropped(): void
    {
        $this->assertSame(
            '<script data-cfasync="false" nowprocket src="' . self::SCRIPT_1 . '" async data-code="1"></script>',
            server_tag(self::SOURCES, 300, null, ['data-cfasync' => 'false', 'data-code' => '1'])
        );
        $this->assertSame(
            '<script src="' . self::SCRIPT_1 . '"></script>',
            server_tag(self::SOURCES, 300, null, ['data-cfasync' => false, 'nowprocket' => false, 'async' => false])
        );
    }

    public function testRenderScriptStillGetsEveryUrl(): void
    {
        $seen = null;
        $html = server_tag(self::SOURCES, 300, function ($scripts) use (&$seen) {
            $seen = $scripts;
            return 'custom';
        });
        $this->assertSame([self::SCRIPT_1, self::SCRIPT_2], $seen);
        $this->assertSame('custom', $html);
    }

    public function testEmptyListRendersNothing(): void
    {
        $this->assertSame('', server_tag(self::SOURCES . '/empty'));
    }

    public function testDomainDefaultsToTheRequestHost(): void
    {
        $this->visit('http://www.publisher.com:8080/page');
        server_tag(self::SOURCES);
        $this->assertSame(['www.publisher.com'], $this->requestedDomains());
    }

    public function testDomainArgumentWins(): void
    {
        $this->visit('http://other.com/');
        server_tag(self::SOURCES, 300, null, null, 'chosen.com');
        $this->assertSame(['chosen.com'], $this->requestedDomains());
    }

    public function testDomainAlreadyInUrlIsKept(): void
    {
        $this->visit('http://other.com/');
        server_tag(self::SOURCES . '?domain=fixed.com');
        $this->assertSame(['fixed.com'], $this->requestedDomains());
    }

    public function testCacheIsPerDomain(): void
    {
        server_tag(self::SOURCES, 300, null, null, 'a.com');
        server_tag(self::SOURCES, 300, null, null, 'a.com');
        server_tag(self::SOURCES, 300, null, null, 'b.com');
        $this->assertSame(['a.com', 'b.com'], $this->requestedDomains());
    }

    private function outageUrls(): array
    {
        $seen = [];
        server_tag(self::SOURCES . '/outage', 300, function ($scripts) use (&$seen) {
            $seen = $scripts;
            return '';
        });
        return $seen;
    }

    public function testFailedLookupIsTriedAgainOnlyAfterFiveMinutes(): void
    {
        $timeouts = [];
        $this->answer = function ($options) use (&$timeouts) {
            $timeouts[] = $options['timeout'];
            throw new ConnectionException('timed out');
        };
        $this->assertSame([], $this->outageUrls());
        $this->travel(4)->minutes();
        $this->assertSame([], $this->outageUrls());
        $this->assertSame([3], $timeouts);

        $this->answer = function () {
            return Http::response([self::SCRIPT_1]);
        };
        $this->travel(2)->minutes();
        $this->assertSame([self::SCRIPT_1], $this->outageUrls());
    }

    public function testLastGoodListIsKeptForADay(): void
    {
        $this->answer = function () {
            return Http::response([self::SCRIPT_1]);
        };
        $this->assertSame([self::SCRIPT_1], $this->outageUrls());

        $lookups = 0;
        $this->answer = function () use (&$lookups) {
            $lookups++;
            return Http::response('down', 500);
        };
        $this->travel(6)->minutes();
        $this->assertSame([self::SCRIPT_1], $this->outageUrls());
        $this->travel(4)->minutes();
        $this->assertSame([self::SCRIPT_1], $this->outageUrls());
        $this->assertSame(1, $lookups);

        $this->travel(23)->hours();
        $this->assertSame([self::SCRIPT_1], $this->outageUrls());
        $this->travel(1)->hours();
        $this->assertSame([], $this->outageUrls());
    }

    public function testOnePageWaitsForANewListAndTheOthersUseTheOldOne(): void
    {
        $this->answer = function () {
            return Http::response([self::SCRIPT_1]);
        };
        $this->outageUrls();
        $this->travel(6)->minutes();

        $meanwhile = null;
        $this->answer = function () use (&$meanwhile) {
            $meanwhile = $this->outageUrls();
            return Http::response([self::SCRIPT_2]);
        };
        $this->assertSame([self::SCRIPT_2], $this->outageUrls());
        $this->assertSame([self::SCRIPT_1], $meanwhile);
        $this->assertSame([self::SCRIPT_2], $this->outageUrls());
    }

    public function testWithDomainEncodesAndKeepsTheQuery(): void
    {
        $this->assertSame(
            self::SOURCES . '/v1?x=1&domain=my%20site.com',
            server_tag_with_domain(self::SOURCES . '/v1?x=1', 'my site.com')
        );
        $this->assertSame(self::SOURCES, server_tag_with_domain(self::SOURCES, null));
        $this->assertSame(self::SOURCES, server_tag_with_domain(self::SOURCES, ''));
    }
}
