<?php

namespace DDTrace\Integrations\Slim;

use DDTrace\Integrations\Integration;
use DDTrace\SpanData;
use DDTrace\SpanKind;
use DDTrace\Tag;
use DDTrace\Type;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;

class SlimIntegration extends Integration
{
    const NAME = 'slim';

    /**
     * Slim 4's configured base path (RouteCollector::getBasePath), captured at
     * dispatch so Route::prepare can strip it from REQUEST_URI before replay.
     * Slim matches the base-path-stripped path; without this the replay regex
     * fails and the normalizer silently falls back on mounted applications.
     */
    public static $slim4BasePath = null;

    /**
     * Add instrumentation to Slim requests
     */
    public static function init(): int
    {
        \DDTrace\hook_method(
            'Slim\App',
            '__construct',
            null,
            function ($app) {
                $majorVersion = substr($app::VERSION, 0, 1);
                if ('3' !== $majorVersion && '4' !== $majorVersion) {
                    return;
                }

                // Overwrite root span info
                $rootSpan = \DDTrace\root_span();
                $rootSpan->name = 'slim.request';
                $rootSpan->service = \dd_trace_env_config('DD_SERVICE') ?: SlimIntegration::NAME;
                Integration::tagFrameworkServiceSource($rootSpan, SlimIntegration::NAME);
                $rootSpan->spanKind = SpanKind::SERVER;
                $rootSpan->component = SlimIntegration::NAME;

                if ('4' === $majorVersion) {
                    \DDTrace\hook_method('Slim\\MiddlewareDispatcher', 'addMiddleware', function ($This, $self, $args) {
                        if (isset($args[0]) && \is_object($args[0])) {
                            $name = \get_class($args[0]);
                            $closure = function (SpanData $span) {
                                $span->name = 'slim.middleware';
                                $span->resource = \get_class($this);
                                $span->type = Type::WEB_SERVLET;
                                Integration::setComponentMetadata($span, SlimIntegration::NAME);
                            };
                            \DDTrace\trace_method($name, 'process', $closure);
                        }
                    });

                    /* Blocked: https://datadoghq.atlassian.net/browse/APMPHP-553
                    \DDTrace\hook_method(
                        'Slim\\Middleware\\ErrorMiddleware',
                        'handleException',
                        static function ($errorMiddleware, $self, $args) use ($rootSpan, $integration) {
                            if (isset($args[1])) {
                                $throwable = $args[1];
                                if ($throwable instanceof \Throwable) {
                                    $integration->setError($rootSpan);
                                }
                            }
                        }
                    );
                     */
                }

                if ('3' === $majorVersion) {
                    // Hook into the router to extract the proper route name
                    \DDTrace\hook_method(
                        'Slim\\Router',
                        'lookupRoute',
                        null,
                        static function ($router, $scope, $args, $return) use ($rootSpan) {
                            /** @var \Slim\Interfaces\RouteInterface $return */
                            $rootSpan->attributes[Tag::HTTP_ROUTE] = $return->getPattern();

                            if (dd_trace_env_config("DD_HTTP_SERVER_ROUTE_BASED_NAMING")) {
                                $rootSpan->resource =
                                    $_SERVER['REQUEST_METHOD'] . ' ' . ($return->getName() ?: $return->getPattern());
                            }

                            SlimIntegration::registerSlimEndpoints($router, 3);
                        }
                    );

                    // Slim 3: Route::prepare(ServerRequestInterface $request, array $arguments) receives the
                    // URL-decoded arguments captured by the router for the matched route.
                    \DDTrace\hook_method(
                        'Slim\\Route',
                        'prepare',
                        static function ($route, $scope, $args) use ($rootSpan) {
                            $arguments = isset($args[1]) && \is_array($args[1]) ? $args[1] : [];

                            // Set the normalized route before pushing path params: a WAF
                            // match inside push_addresses bails out via E_ERROR, so code
                            // after the push does not run on blocked requests.
                            if (SlimIntegration::apiSecurityEnabled() && \is_object($route)
                                && \method_exists($route, 'getPattern')
                                && isset($args[0]) && \is_object($args[0])
                                && \method_exists($args[0], 'getUri')) {
                                SlimIntegration::setNormalizedRoute(
                                    $rootSpan,
                                    $route->getPattern(),
                                    $arguments,
                                    (string) $args[0]->getUri()->getPath(),
                                    3
                                );
                            }

                            SlimIntegration::pushPathParams($arguments);
                        }
                    );
                }
                else if ('4' === $majorVersion) {
                    \DDTrace\hook_method(
                        'Slim\\Routing\\RouteCollector',
                        'lookupRoute',
                        null,
                        static function ($router, $scope, $args, $return) use ($rootSpan) {
                            /** @var \Slim\Interfaces\RouteInterface $route */
                            $route = $return;
                            $rootSpan->attributes[Tag::HTTP_ROUTE] = $route->getPattern();

                            if (\method_exists($router, 'getBasePath')) {
                                SlimIntegration::$slim4BasePath = (string) $router->getBasePath();
                            }

                            SlimIntegration::registerSlimEndpoints($router, 4);
                        }
                    );

                    // Slim 4: Route::prepare(array $arguments) receives the URL-decoded arguments
                    // captured by the routing results for the matched route.
                    \DDTrace\hook_method(
                        'Slim\\Routing\\Route',
                        'prepare',
                        static function ($route, $scope, $args) use ($rootSpan) {
                            $arguments = isset($args[0]) && \is_array($args[0]) ? $args[0] : [];

                            // Set the normalized route before pushing path params: a WAF
                            // match inside push_addresses bails out via E_ERROR, so code
                            // after the push does not run on blocked requests.
                            if (SlimIntegration::apiSecurityEnabled() && \is_object($route)
                                && \method_exists($route, 'getPattern')) {
                                $requestPath = SlimIntegration::requestPathFromServer();
                                if ($requestPath !== null) {
                                    // Slim 4's RouteResolver::computeRoutingResults rawurldecodes
                                    // the URI before dispatching to FastRoute, so the normalizer
                                    // must replay on the decoded path to see the same subject.
                                    $requestPath = \rawurldecode(
                                        SlimIntegration::stripSlim4BasePath($requestPath)
                                    );
                                    SlimIntegration::setNormalizedRoute(
                                        $rootSpan,
                                        $route->getPattern(),
                                        $arguments,
                                        $requestPath,
                                        4
                                    );
                                }
                            }

                            SlimIntegration::pushPathParams($arguments);
                        }
                    );
                }

                // Providing info about the controller
                $traceControllers = static function (SpanData $span, $args) use ($rootSpan, $majorVersion) {
                    $callable = $args[0];
                    $callableName = '{unknown callable}';
                    \is_callable($callable, false, $callableName);

                    // PHP 8.5 changed closure naming format; normalize to Closure::__invoke
                    if ($callable instanceof \Closure) {
                        $callableName = 'Closure::__invoke';
                    }

                    $span->resource = $callableName ?: 'controller';
                    $span->type = Type::WEB_SERVLET;
                    Integration::setComponentMetadata($span, SlimIntegration::NAME);

                    /** @var ServerRequestInterface $request */
                    $request = $args[1];

                    if (!Integration::hasTag($rootSpan, Tag::HTTP_URL)) {
                        $rootSpan->attributes[Tag::HTTP_URL] =
                                \DDTrace\Util\Normalizer::urlSanitize((string) $request->getUri());
                    }

                    if ('4' === $majorVersion) {
                        $span->name = 'slim.route';
                        $rootSpan->attributes['slim.route.handler'] = $callableName;

                        $route = $request->getAttribute(RouteContext::ROUTE);
                        if ($route && $route instanceof \Slim\Interfaces\RouteInterface) {
                            $routeName = $route->getName();
                            if ($routeName) {
                                $span->attributes['slim.route.name'] = $routeName;
                                $rootSpan->attributes['slim.route.name'] = $routeName;
                            }
                        }
                    } else {
                        $rootSpan->attributes['slim.route.controller'] = $callableName;
                        $span->name = 'slim.route.controller';
                    }
                };

                // If the tracer ever supports tracing an interface, we should trace the following:
                // Slim\Interfaces\InvocationStrategyInterface::__invoke
                \DDTrace\trace_method('Slim\Handlers\Strategies\RequestResponse', '__invoke', [
                    'prehook' => $traceControllers,
                ]);
                \DDTrace\trace_method('Slim\Handlers\Strategies\RequestResponseArgs', '__invoke', [
                    'prehook' => $traceControllers,
                ]);

                // Handling Twig views
                \DDTrace\trace_method('Slim\Views\Twig', 'render', static function (SpanData $span, $args) {
                    $span->name = 'slim.view';
                    $span->service = \dd_trace_env_config('DD_SERVICE') ?: SlimIntegration::NAME;
                    Integration::tagFrameworkServiceSource($span, SlimIntegration::NAME);
                    $span->type = Type::WEB_SERVLET;
                    $template = $args[1];
                    $span->resource = $template;
                    $span->attributes['slim.view'] = $template;
                    $span->component = SlimIntegration::NAME;
                });
            }
        );

        return Integration::LOADED;
    }

    /**
     * Sends the route path parameters to the WAF. Static routes (no parameters) send nothing.
     *
     * @param mixed $arguments The arguments captured from the URL by the router.
     */
    public static function pushPathParams($arguments)
    {
        if (!\function_exists('datadog\appsec\push_addresses') || !\is_array($arguments) || empty($arguments)) {
            return;
        }

        \datadog\appsec\push_addresses(["server.request.path_params" => $arguments]);
    }

    /**
     * Publishes every registered route to telemetry as an app-endpoint. Both
     * Slim 3 (Slim\Router) and Slim 4 (Slim\Routing\RouteCollector) expose a
     * matching getRoutes()/getPattern()/getMethods() shape; group prefixes are
     * already folded into getPattern() by Slim at registration time.
     *
     * @param \Slim\Router|\Slim\Routing\RouteCollector $router
     * @param int $majorVersion Slim major version (3 or 4), forwarded to the
     *                          normalizer so per-version percent-escape rules apply.
     */
    public static function registerSlimEndpoints($router, int $majorVersion = 4)
    {
        if (\DDTrace\are_endpoints_collected()) {
            return;
        }

        foreach ($router->getRoutes() as $route) {
            $pattern = $route->getPattern();
            $expansions = \DDTrace\Util\RouteNormalizer::expandSlimPattern($pattern, $majorVersion);
            if (!$expansions) {
                // Pattern we cannot parse; fall back to the raw pattern so the
                // route still shows up in telemetry.
                $expansions = [$pattern];
            }
            foreach ($route->getMethods() as $method) {
                foreach ($expansions as $expanded) {
                    \DDTrace\add_endpoint(
                        $expanded,
                        'http.request',
                        $method . ' ' . $expanded,
                        $method
                    );
                }
            }
        }

        \DDTrace\flush_endpoints();
    }

    /**
     * Resolve the normalized route per RFC-1125 from the Slim pattern, the
     * arguments the router bound and the request path, and set it on the root
     * span when non-null. API-Security-gated by the caller.
     *
     * @param \DDTrace\RootSpanData $rootSpan
     * @param int                   $majorVersion Slim major version (3 or 4),
     *                                            forwarded to the normalizer.
     */
    public static function setNormalizedRoute($rootSpan, string $pattern, array $arguments, string $requestPath, int $majorVersion = 4)
    {
        $normalized = \DDTrace\Util\RouteNormalizer::normalizeFromSlim($pattern, $arguments, $requestPath, $majorVersion);
        if ($normalized !== null) {
            $rootSpan->attributes[Tag::APPSEC_NORMALIZED_ROUTE] = $normalized;
        }
    }

    /**
     * Current request path, without the query string. Slim 4's Route::prepare
     * does not receive the request, so we read $_SERVER['REQUEST_URI'] which
     * every SAPI the project exercises (FPM, apache2handler, cli-server,
     * cgi-fcgi) populates with the dispatched path.
     */
    public static function requestPathFromServer()
    {
        $uri = $_SERVER['REQUEST_URI'] ?? null;
        if (!\is_string($uri) || $uri === '') {
            return null;
        }
        $q = strpos($uri, '?');
        return $q === false ? $uri : substr($uri, 0, $q);
    }

    /**
     * Strip the Slim 4 application's configured base path from a request
     * path. Slim matches the base-path-stripped path; REQUEST_URI keeps the
     * prefix.
     */
    public static function stripSlim4BasePath(string $path): string
    {
        $basePath = self::$slim4BasePath;
        if (!\is_string($basePath) || $basePath === '' || $basePath === '/') {
            return $path;
        }
        if (\strpos($path, $basePath) !== 0) {
            return $path;
        }
        $stripped = \substr($path, \strlen($basePath));
        return $stripped === '' ? '/' : $stripped;
    }

    public static function apiSecurityEnabled(): bool
    {
        return \function_exists('\datadog\appsec\is_enabled') && \datadog\appsec\is_enabled()
            && \dd_trace_env_config("DD_API_SECURITY_ENABLED");
    }
}
