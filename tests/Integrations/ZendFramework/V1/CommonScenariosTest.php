<?php

namespace DDTrace\Tests\Integrations\ZendFramework\V1;

use DDTrace\Tag;
use DDTrace\Tests\Common\SpanAssertion;
use DDTrace\Tests\Common\WebFrameworkTestCase;
use DDTrace\Tests\Frameworks\Util\Request\GetSpec;
use DDTrace\Tests\Frameworks\Util\Request\RequestSpec;

class CommonScenariosTest extends WebFrameworkTestCase
{
    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../../Frameworks/ZendFramework/Version_1_12/public/index.php';
    }

    protected static function getEnvs()
    {
        return array_merge(parent::getEnvs(), [
	        'DD_TRACE_AGENT_FLUSH_AFTER_N_REQUESTS' => 1,
        ]);
    }

    public static function getTestedLibrary()
    {
        return 'zendframework/zf1';
    }

    protected static function getTestedVersion($testedLibrary)
    {
        return '1.12.20';
    }

    /**
     * @dataProvider provideSpecs
     * @param RequestSpec $spec
     * @param array $spanExpectations
     * @throws \Exception
     */
    public function testScenario(RequestSpec $spec, array $spanExpectations)
    {
	    $this->resetRequestDumper();

        $traces = $this->tracesFromWebRequest(function () use ($spec) {
            $this->call($spec);
        });

        $this->assertFlameGraph($traces, $spanExpectations);
    }

    /**
     * A request for a non-existent controller is turned into a 404 by Zend_Controller_Plugin_ErrorHandler.
     * It is handled, so the root span must not be flagged as an error.
     */
    public function testMissingRouteIsNotAnError()
    {
        $this->resetRequestDumper();

        $spec = GetSpec::create('A GET request to a missing route', '/does_not_exist?key=value&pwd=should_redact')
            ->expectStatusCode(404);

        $traces = $this->tracesFromWebRequest(function () use ($spec) {
            $this->call($spec);
        });

        $this->assertFlameGraph($traces, [
            SpanAssertion::build('zf1.request', 'zf1', 'web', 'error@error default')
                ->withExactAttributes([
                    'zf1.controller' => 'error',
                    'zf1.action' => 'error',
                    'zf1.route_name' => 'default',
                    'http.method' => 'GET',
                    'http.url' => 'http://localhost/does_not_exist?key=value&<redacted>',
                    'http.status_code' => '404',
                    Tag::SPAN_KIND => "server",
                    Tag::COMPONENT => "zendframework",
                    '_dd.svc_src' => 'zf1',
                ]),
        ]);
    }

    /**
     * An error action may send its response and exit (e.g. through the JSON action helper), so that the dispatch loop
     * never finishes. A real server error must still carry its original exception.
     */
    public function testServerErrorSentByExitingErrorActionKeepsException()
    {
        $this->resetRequestDumper();

        $spec = GetSpec::create('A GET request with an exception sent as JSON', '/error?json=1')
            ->expectStatusCode(500);

        $traces = $this->tracesFromWebRequest(function () use ($spec) {
            $this->call($spec);
        });

        $this->assertFlameGraph($traces, [
            SpanAssertion::build('zf1.request', 'zf1', 'web', 'error@error default')
                ->withExactAttributes([
                    'zf1.controller' => 'error',
                    'zf1.action' => 'error',
                    'zf1.route_name' => 'default',
                    'http.method' => 'GET',
                    'http.url' => 'http://localhost/error?json=1',
                    'http.status_code' => '500',
                    Tag::SPAN_KIND => "server",
                    Tag::COMPONENT => "zendframework",
                    '_dd.svc_src' => 'zf1',
                ])->setError('Exception', 'Controller error', true),
        ]);
    }

    /**
     * Same as above, but for a missing route: still a handled 404, not an error.
     */
    public function testMissingRouteSentByExitingErrorActionIsNotAnError()
    {
        $this->resetRequestDumper();

        $spec = GetSpec::create('A GET request to a missing route sent as JSON', '/does_not_exist?json=1')
            ->expectStatusCode(404);

        $traces = $this->tracesFromWebRequest(function () use ($spec) {
            $this->call($spec);
        });

        $this->assertFlameGraph($traces, [
            SpanAssertion::build('zf1.request', 'zf1', 'web', 'error@error default')
                ->withExactAttributes([
                    'zf1.controller' => 'error',
                    'zf1.action' => 'error',
                    'zf1.route_name' => 'default',
                    'http.method' => 'GET',
                    'http.url' => 'http://localhost/does_not_exist?json=1',
                    'http.status_code' => '404',
                    Tag::SPAN_KIND => "server",
                    Tag::COMPONENT => "zendframework",
                    '_dd.svc_src' => 'zf1',
                ]),
        ]);
    }

    /**
     * ZF1 classifies the exception, but the application decides the response status. When the error action answers
     * with a 5xx for an exception ZF1 treats as "not found", the request is a real server error.
     *
     * @dataProvider provideApplicationDecidedServerErrors
     * @param string $uri
     */
    public function testNotFoundExceptionAnsweredWithServerErrorStaysAnError($uri)
    {
        $this->resetRequestDumper();

        $spec = GetSpec::create('A GET request to a missing route answered with a 500', $uri)
            ->expectStatusCode(500);

        $traces = $this->tracesFromWebRequest(function () use ($spec) {
            $this->call($spec);
        });

        $this->assertFlameGraph($traces, [
            SpanAssertion::build('zf1.request', 'zf1', 'web', 'error@error default')
                ->withExactAttributes([
                    'zf1.controller' => 'error',
                    'zf1.action' => 'error',
                    'zf1.route_name' => 'default',
                    'http.method' => 'GET',
                    'http.url' => 'http://localhost' . $uri,
                    'http.status_code' => '500',
                    Tag::SPAN_KIND => "server",
                    Tag::COMPONENT => "zendframework",
                    '_dd.svc_src' => 'zf1',
                ])->setError(
                    'Zend_Controller_Dispatcher_Exception',
                    'Invalid controller specified (does_not_exist)',
                    true
                ),
        ]);
    }

    public function provideApplicationDecidedServerErrors()
    {
        return [
            'regular response' => ['/does_not_exist?status=500'],
            'error action sends the response and exits' => ['/does_not_exist?status=500&json=1'],
        ];
    }

    public function provideSpecs()
    {
        $specs = [
            'A simple GET request returning a string' => [
                SpanAssertion::build('zf1.request', 'zf1', 'web', 'simple@index default')
                    ->withExactAttributes([
                        'zf1.controller' => 'simple',
                        'zf1.action' => 'index',
                        'zf1.route_name' => 'default',
                        'http.method' => 'GET',
                        'http.url' => 'http://localhost/simple?key=value&<redacted>',
                        'http.status_code' => '200',
                        Tag::SPAN_KIND => "server",
                        Tag::COMPONENT => "zendframework",
                        '_dd.svc_src' => 'zf1',
                    ]),
            ],
            'A simple GET request with a view' => [
                SpanAssertion::build('zf1.request', 'zf1', 'web', 'simple@view my_simple_view_route')
                    ->withExactAttributes([
                        'zf1.controller' => 'simple',
                        'zf1.action' => 'view',
                        'zf1.route_name' => 'my_simple_view_route',
                        'http.method' => 'GET',
                        'http.url' => 'http://localhost/simple_view?key=value&<redacted>',
                        'http.status_code' => '200',
                        Tag::SPAN_KIND => "server",
                        Tag::COMPONENT => "zendframework",
                        '_dd.svc_src' => 'zf1',
                    ]),
            ],
            'A GET request with an exception' => [
                SpanAssertion::build('zf1.request', 'zf1', 'web', 'error@error default')
                    ->withExactAttributes([
                        'zf1.controller' => 'error',
                        'zf1.action' => 'error',
                        'zf1.route_name' => 'default',
                        'http.method' => 'GET',
                        'http.url' => 'http://localhost/error?key=value&<redacted>',
                        'http.status_code' => '500',
                        Tag::SPAN_KIND => "server",
                        Tag::COMPONENT => "zendframework",
                        '_dd.svc_src' => 'zf1',
                    ])->setError('Exception', 'Controller error', true),
            ],
        ];

        return $this->buildDataProvider($specs);
    }
}
