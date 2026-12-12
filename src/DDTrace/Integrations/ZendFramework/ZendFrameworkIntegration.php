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

        // The exception is captured right after the dispatch that threw it, i.e. before the forwarded error action
        // runs. An error action may send its response and exit (e.g. Zend_Controller_Action_Helper_Json::sendJson()),
        // in which case no later postDispatch nor dispatchLoopShutdown is reached, so deferring the capture would lose
        // the exception of genuine server errors.
        \DDTrace\hook_method('Zend_Controller_Plugin_Broker', 'postDispatch', null, static function ($broker) {
            $rootSpan = \DDTrace\root_span();
            if (null === $rootSpan) {
                return;
            }

            if ($exceptions = $broker->getResponse()->getException()) {
                $rootSpan->exception = reset($exceptions);
            }
        });

        // Zend_Controller_Plugin_ErrorHandler forwards exceptions (e.g. an invalid controller or action) to the error
        // controller, which decides the response status. When that is a 4xx, the exception has been handled and must
        // not mark the request as failed. The status is final once the response is being sent, which is the case
        // both for the regular end of the dispatch loop and for an error action that sends the response and exits.
        $dropHandledException = static function ($response) {
            $rootSpan = \DDTrace\root_span();
            if (null === $rootSpan) {
                return;
            }

            $exceptions = $response->getException();
            if (!$exceptions) {
                return;
            }

            $code = $response->getHttpResponseCode();
            // The property is typed, so it is cleared with null (unset would leave it uninitialized and unreadable).
            if ($code >= 400 && $code < 500 && isset($rootSpan->exception)
                && $rootSpan->exception === reset($exceptions)
            ) {
                $rootSpan->exception = null;
            }
        };

        \DDTrace\hook_method(
            'Zend_Controller_Response_Abstract',
            'sendResponse',
            static function ($response) use ($dropHandledException) {
                $dropHandledException($response);
            }
        );

        // Covers front controllers configured with returnResponse(), which do not send the response themselves.
        \DDTrace\hook_method(
            'Zend_Controller_Plugin_Broker',
            'dispatchLoopShutdown',
            null,
            static function ($broker) use ($dropHandledException) {
                $dropHandledException($broker->getResponse());
            }
        );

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
