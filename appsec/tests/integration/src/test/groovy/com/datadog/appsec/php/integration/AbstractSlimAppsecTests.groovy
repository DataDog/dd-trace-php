package com.datadog.appsec.php.integration

import com.datadog.appsec.php.model.Span
import org.junit.jupiter.api.Order
import org.junit.jupiter.api.Test

import java.net.http.HttpRequest
import java.net.http.HttpResponse

import static java.net.http.HttpResponse.BodyHandlers.ofString

/**
 * Shared AppSec tests for the Slim fixtures under {@code tests/Frameworks/Slim}.
 * Concrete subclasses supply the {@code @Container} static field and the
 * {@code expectedVersion} flag, and override {@link #getExpectedEndpoints} to
 * enumerate every route their fixture ships. Endpoint-collection tests come
 * from {@link AbstractFrameworkAppsecTests}.
 */
abstract class AbstractSlimAppsecTests extends AbstractFrameworkAppsecTests {

    /**
     * The WAF rule {@code path-params-tests} (src/test/waf/recommended.json)
     * blocks any request whose path parameters include a parameter *named*
     * {@code param01}, whatever its value.
     */
    @Test
    @Order(7)
    void 'path params trigger WAF block'() {
        HttpRequest req = container.buildReq('/dynamic-path/someValue').GET().build()
        def trace = container.traceFromRequest(req, ofString()) { HttpResponse<String> re ->
            assert re.statusCode() == 403
            assert re.body().contains('Sorry, you cannot access this page. Please contact the customer service team.')
            assert re.body().contains('Security provided by Datadog')
        }

        Span span = trace.first()
        assert span.metrics.'_dd.appsec.enabled' == 1.0d
        assert span.metrics.'_dd.appsec.waf.duration' > 0.0d
        assert span.meta.'_dd.appsec.event_rules.version' != ''
        assert span.meta.'appsec.blocked' == 'true'
        assert span.meta.'http.route' == '/dynamic-path/{param01}'
        // Route::prepare runs before the WAF check, so the normalized route
        // reaches the root span even on blocked requests.
        assert span.meta.'_dd.appsec.normalized_route' == '/dynamic-path/{param01}'

        def parameters = span.parsedAppsecJson.triggers[0].rule_matches[0].parameters[0]
        assert parameters.address == 'server.request.path_params'
        assert parameters.key_path == ['param01']
        assert parameters.value == 'param01'
    }

    @Test
    @Order(8)
    void 'optional path params are sent to the WAF and trigger a block'() {
        HttpRequest req = container.buildReq('/dynamic_route/someValue').GET().build()
        def trace = container.traceFromRequest(req, ofString()) { HttpResponse<String> re ->
            assert re.statusCode() == 403
            assert re.body().contains('Sorry, you cannot access this page. Please contact the customer service team.')
            assert re.body().contains('Security provided by Datadog')
        }

        Span span = trace.first()
        assert span.meta.'appsec.blocked' == 'true'
        assert span.meta.'http.route' == '/dynamic_route/{param01}[/static/{param02}]'
        // Optional segment absent: the longest expansion matching the URL is
        // /dynamic_route/{param01}.
        assert span.meta.'_dd.appsec.normalized_route' == '/dynamic_route/{param01}'

        def parameters = span.parsedAppsecJson.triggers[0].rule_matches[0].parameters[0]
        assert parameters.address == 'server.request.path_params'
        assert parameters.key_path == ['param01']
        assert parameters.value == 'param01'
    }

    @Test
    @Order(9)
    void 'optional path params present produce the longer normalized route'() {
        HttpRequest req = container.buildReq('/dynamic_route/x/static/y').GET().build()
        def trace = container.traceFromRequest(req, ofString()) { HttpResponse<String> re ->
            // The request still triggers the WAF (param01 is a key), but the
            // tag is set before the block fires.
            assert re.statusCode() == 403
        }

        Span span = trace.first()
        assert span.meta.'_dd.appsec.normalized_route' == '/dynamic_route/{param01}/static/{param02}'
    }

    @Test
    @Order(10)
    void 'static route has a normalized route equal to the pattern'() {
        HttpRequest req = container.buildReq('/simple').GET().build()
        def trace = container.traceFromRequest(req, ofString()) { HttpResponse<String> re ->
            assert re.statusCode() == 200
        }

        Span span = trace.first()
        assert span.meta.'_dd.appsec.normalized_route' == '/simple'
    }

    @Test
    @Order(11)
    void 'required parameter route emits the pattern template as normalized route'() {
        HttpRequest req = container.buildReq('/parameterized/someValue').GET().build()
        def trace = container.traceFromRequest(req, ofString()) { HttpResponse<String> re ->
            assert re.statusCode() == 200
        }

        Span span = trace.first()
        assert span.meta.'_dd.appsec.normalized_route' == '/parameterized/{value}'
    }

    /**
     * Requests hitting the fixture's catch-all route ({@code OPTIONS
     * /{routes:.*}} on the Slim 4 fixtures). Slim 3 overrides it.
     */
    List<List<String>> getCatchAllRequests() {
        [['OPTIONS', '/a/b'], ['OPTIONS', '/']]
    }

    /**
     * As for Laravel, Symfony and Laminas, the endpoint catalog lists each
     * route by the template reported as http.route, so every request's
     * http.route and method is an endpoint row ({@link #getExpectedEndpoints}
     * is the exact catalog, checked by 'Endpoints are sent').
     */
    @Test
    @Order(12)
    void 'http route of every fixture request is in the endpoint catalog'() {
        List<List<String>> requests = [
                ['GET', '/simple'],
                ['GET', '/parameterized/v'],
                ['GET', '/dynamic_route/x'],
                ['GET', '/dynamic_route/x/static/y'],
                ['GET', '/multi-method'],
                ['POST', '/multi-method'],
        ] + catchAllRequests
        requests.each { List<String> r ->
            HttpRequest req = container.buildReq(r[1])
                    .method(r[0], HttpRequest.BodyPublishers.noBody()).build()
            def trace = container.traceFromRequest(req, ofString()) { HttpResponse<String> re -> }
            Span span = trace.first()
            String route = span.meta.'http.route'
            assert route != null, "No http.route for ${r[0]} ${r[1]}"
            assert expectedEndpoints.find { it[0] == route && it[1] == r[0] } != null,
                    "http.route ${route} of ${r[0]} ${r[1]} is not an endpoint"
            assert span.meta.'_dd.appsec.normalized_route' != null, "No normalized route for ${r[0]} ${r[1]}"
        }
    }
}
