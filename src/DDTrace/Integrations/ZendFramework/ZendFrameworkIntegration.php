<?php

namespace DDTrace\Integrations\ZendFramework;

use DDTrace\Tag;
use DDTrace\Integrations\Integration;
use DDTrace\SpanData;
use DDTrace\SpanKind;
use DDTrace\Util\Runtime;
use Zend_Controller_Front;

/**
 * Zend framework integration loader.
 */
class ZendFrameworkIntegration extends Integration
{
    const NAME = 'zendframework';

    /**
     * Loads the zend framework integration.
     *
     * @return int
     */
    public static function init(): int
    {
        // Some frameworks, e.g. Yii registers autoloaders that fails with non-psr4 classes. For this reason the
        // Zend framework integration is not compatible with some of them
        if (Runtime::isAutoloaderRegistered('YiiBase', 'autoload')) {
            return self::NOT_AVAILABLE;
        }

        \DDTrace\hook_method(
            'Zend_Controller_Plugin_Broker',
            'preDispatch',
            static function ($broker, $scope, $args) {
                $rootSpan = \DDTrace\root_span();
                if (null === $rootSpan) {
                    return;
                }

                try {
                    /** @var Zend_Controller_Request_Abstract $request */
                    list($request) = $args;
                    $rootSpan->name = self::getOperationName();
                    // For backward compatibility with the legacy API we are not using the integration
                    // name 'zendframework', we are instead using the 'zf1' prefix.
                    $rootSpan->service = \dd_trace_env_config('DD_SERVICE') ?: 'zf1';
                    Integration::tagFrameworkServiceSource($rootSpan, 'zf1');
                    $controller = $request->getControllerName();
                    $action = $request->getActionName();
                    $route = Zend_Controller_Front::getInstance()->getRouter()->getCurrentRouteName();
                    $rootSpan->attributes['zf1.controller'] = $controller;
                    $rootSpan->attributes['zf1.action'] = $action;
                    $rootSpan->attributes['zf1.route_name'] = $route;
                    if (dd_trace_env_config("DD_HTTP_SERVER_ROUTE_BASED_NAMING")) {
                        $rootSpan->resource = $controller . '@' . $action . ' ' . $route;
                    }
                    $rootSpan->attributes[Tag::HTTP_METHOD] = $request->getMethod();
                    $rootSpan->spanKind = SpanKind::SERVER;
                    $rootSpan->component = self::NAME;

                    if (!Integration::hasTag($rootSpan, Tag::HTTP_URL)) {
                        $rootSpan->attributes[Tag::HTTP_URL] = \DDTrace\Util\Normalizer::urlSanitize(
                            $request->getScheme() . '://' .
                            $request->getHttpHost() .
                            $request->getRequestUri()
                        );
                    }
                } catch (\Exception $e) {
                }
            }
        );

        // The exception is attached once the dispatch loop is over, because only then the final response code is
        // known. Zend_Controller_Plugin_ErrorHandler turns exceptions such as an invalid controller or action into a
        // 404 response by forwarding to the error controller, but the original exception remains on the response.
        // Those exceptions have been handled and should not mark the request as failed.
        \DDTrace\hook_method('Zend_Controller_Plugin_Broker', 'dispatchLoopShutdown', null, static function ($broker) {
            $rootSpan = \DDTrace\root_span();
            if (null === $rootSpan) {
                return;
            }

            $response = $broker->getResponse();
            if ($exceptions = $response->getException()) {
                $code = $response->getHttpResponseCode();
                if ($code >= 400 && $code < 500) {
                    return;
                }
                $rootSpan->exception = reset($exceptions);
            }
        });

        return Integration::LOADED;
    }

    /**
     * @return string
     */
    public static function getOperationName()
    {
        $contextName = 'cli' === PHP_SAPI ? 'command' : 'request';
        // For backward compatibility with the legacy API we are not using the integration
        // name 'zendframework', we are instead using the 'zf1' prefix.
        return 'zf1' . '.' . $contextName;
    }
}
