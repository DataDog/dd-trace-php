package com.datadog.appsec.php.integration

import com.datadog.appsec.php.docker.AppSecContainer
import com.datadog.appsec.php.docker.FailOnUnmatchedTraces
import com.datadog.appsec.php.docker.InspectContainerHelper
import org.junit.jupiter.api.MethodOrderer
import org.junit.jupiter.api.TestMethodOrder
import org.junit.jupiter.api.condition.EnabledIf
import org.testcontainers.junit.jupiter.Container
import org.testcontainers.junit.jupiter.Testcontainers

import static com.datadog.appsec.php.integration.TestParams.getPhpVersion
import static com.datadog.appsec.php.integration.TestParams.getVariant

/**
 * Covers the latest Slim 4 fixture (4.15.0). TODO(confirm): PHP version pin.
 */
@Testcontainers
@EnabledIf('isExpectedVersion')
@TestMethodOrder(MethodOrderer.OrderAnnotation)
class SlimLatestTests extends AbstractSlimAppsecTests {

    static boolean expectedVersion = getPhpVersion() == '8.3' && getVariant() == 'release'

    @Container
    @FailOnUnmatchedTraces
    public static final AppSecContainer CONTAINER =
            new AppSecContainer(
                    workVolume: this.name,
                    baseTag: 'apache2-mod-php',
                    phpVersion: getPhpVersion(),
                    phpVariant: getVariant(),
                    www: '../../../tests/Frameworks/Slim/Latest',
            )

    static void main(String[] args) {
        InspectContainerHelper.run(CONTAINER)
    }

    @Override
    String getExpectedRootHttpRoute() { '/' }

    @Override
    boolean isAllowUnenumeratedRoutes() { false }

    // Mirrors tests/Frameworks/Slim/Latest/app/routes.php, after RFC-1125
    // normalization: optional segments produce one row per expansion, and
    // catch-alls produce both the "present" and "absent" forms.
    @Override
    List<List<String>> getExpectedEndpoints() {
        [
                // /{routes:.*} expands to {routes} present and absent.
                ['/{routes}', 'OPTIONS', 'OPTIONS /{routes}'],
                ['/', 'OPTIONS', 'OPTIONS /'],
                ['/', 'GET', 'GET /'],
                ['/users', 'GET', 'GET /users'],
                ['/users/{id}', 'GET', 'GET /users/{id}'],
                ['/simple', 'GET', 'GET /simple'],
                ['/simple_view', 'GET', 'GET /simple_view'],
                ['/error', 'GET', 'GET /error'],
                ['/parameterized/{value}', 'GET', 'GET /parameterized/{value}'],
                ['/dynamic-path/{param01}', 'GET', 'GET /dynamic-path/{param01}'],
                // /dynamic_route/{param01}[/static/{param02}] expands into
                // both the absent and present forms.
                ['/dynamic_route/{param01}', 'GET', 'GET /dynamic_route/{param01}'],
                ['/dynamic_route/{param01}/static/{param02}', 'GET',
                 'GET /dynamic_route/{param01}/static/{param02}'],
                ['/rasp', 'GET', 'GET /rasp'],
                ['/multi-method', 'GET', 'GET /multi-method'],
                ['/multi-method', 'POST', 'POST /multi-method'],
                ['/telemetry', 'GET', 'GET /telemetry'],
        ]
    }
}
