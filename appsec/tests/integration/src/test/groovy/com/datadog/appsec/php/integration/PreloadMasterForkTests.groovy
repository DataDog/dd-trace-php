package com.datadog.appsec.php.integration

import com.datadog.appsec.php.TelemetryHelpers
import com.datadog.appsec.php.docker.AppSecContainer
import com.datadog.appsec.php.docker.InspectContainerHelper
import com.datadog.appsec.php.docker.PhpFpm
import com.datadog.appsec.php.model.Trace
import groovy.util.logging.Slf4j
import org.junit.jupiter.api.AfterAll
import org.junit.jupiter.api.BeforeAll
import org.junit.jupiter.api.BeforeEach
import org.junit.jupiter.api.MethodOrderer
import org.junit.jupiter.api.Order
import org.junit.jupiter.api.Test
import org.junit.jupiter.api.TestMethodOrder
import org.junit.jupiter.api.condition.EnabledIf
import org.testcontainers.containers.Container.ExecResult
import org.testcontainers.junit.jupiter.Container
import org.testcontainers.junit.jupiter.Testcontainers

import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.net.http.HttpTimeoutException
import java.time.Duration
import java.util.concurrent.Callable
import java.util.concurrent.CompletableFuture
import java.util.concurrent.ExecutorService
import java.util.concurrent.Executors
import java.util.concurrent.Future

import static com.datadog.appsec.php.integration.TestParams.getPhpVersion
import static com.datadog.appsec.php.integration.TestParams.getVariant
import static com.datadog.appsec.php.integration.TestParams.phpVersionAtLeast
import static java.net.http.HttpResponse.BodyHandlers.ofString

/**
 * Per-process state captured by the OPcache preload request in a root FPM
 * master (opcache.preload_user=root, so on PHP 8.3+ preloading runs inside the
 * master) and inherited by the www-data workers FPM forks with fork().
 *
 * Each test first runs a control phase without preloading, which checks that
 * the check itself works, then the same steps with preloading. Both phases
 * assert the correct behaviour: workers behave as if the master had not run
 * a request.
 */
@Testcontainers
@Slf4j
@TestMethodOrder(MethodOrderer.OrderAnnotation)
@EnabledIf('isEnabled')
class PreloadMasterForkTests {
    static boolean isEnabled() {
        // In-process preloading as root (pw_uid == euid) exists since PHP 8.3.
        phpVersionAtLeast('8.3') && !variant.contains('zts') && System.getProperty('SSI') == null
    }

    private static final String PRELOAD_SCRIPT = '/tmp/preload_fork_preload.php'
    private static final String PRELOAD_MARKER = '/tmp/preload_fork_preload_ran'
    private static final String NO_PRELOAD_INI = '/tmp/preload_fork_no_preload.ini'
    private static final String PRELOAD_INI = '/tmp/preload_fork_preload.ini'
    private static final String CRASH_PRELOAD_SCRIPT = '/tmp/preload_fork_crash_preload.php'
    private static final String CRASH_PRELOAD_INI = '/tmp/preload_fork_crash_preload.ini'
    private static final String OTEL_CTX_READER = '/tmp/preload_fork_otel_ctx.php'
    private static final int WORKERS = 2

    private static final Map<String, String> FPM_ENV = [
            DD_EXPERIMENTAL_PROPAGATE_PROCESS_TAGS_ENABLED: '1',
            DD_CRASHTRACKING_ENABLED                      : '1',
    ]

    @Container
    public static final AppSecContainer CONTAINER =
            new AppSecContainer(
                    workVolume: this.name,
                    baseTag: 'nginx-fpm-php',
                    phpVersion: phpVersion,
                    phpVariant: variant,
                    www: 'base',
            )

    static void main(String[] args) {
        InspectContainerHelper.run(CONTAINER)
    }

    private static PhpFpm getFpm() {
        new PhpFpm(CONTAINER)
    }

    @BeforeAll
    static void setup() {
        // PHP 8.5+ has OPcache built in.
        String opcacheLine = phpVersionAtLeast('8.5') ? '' : 'zend_extension=opcache.so\n'
        exec("""
            set -e
            printf '<?php\\nclass PreloadedByFpmMaster {}\\ntouch("${PRELOAD_MARKER}");\\n' > ${PRELOAD_SCRIPT}
            cp /etc/php/php.ini ${NO_PRELOAD_INI}
            printf '${opcacheLine}opcache.enable=1\\n' >> ${NO_PRELOAD_INI}
            cp ${NO_PRELOAD_INI} ${PRELOAD_INI}
            printf 'opcache.preload=${PRELOAD_SCRIPT}\\nopcache.preload_user=root\\n' >> ${PRELOAD_INI}
            for f in ${NO_PRELOAD_INI} ${PRELOAD_INI}; do
                grep -v '^datadog.appsec.enabled' \$f > \${f%.ini}_no_appsec.ini
                echo 'datadog.appsec.enabled=false' >> \${f%.ini}_no_appsec.ini
            done
            printf '<?php\\nposix_setrlimit(POSIX_RLIMIT_CORE, 0, 0);\\nposix_kill(posix_getpid(), 11);\\n' \
                > ${CRASH_PRELOAD_SCRIPT}
            sed 's#^opcache.preload=.*#opcache.preload=${CRASH_PRELOAD_SCRIPT}#' ${PRELOAD_INI} > ${CRASH_PRELOAD_INI}
            """)
        CONTAINER.copyFileToContainer(
                org.testcontainers.utility.MountableFile.forHostPath(writeOtelCtxReader()),
                OTEL_CTX_READER)
        fpm.backupPoolConfig()
        fpm.setPoolValue('pm.max_children', WORKERS as String)
    }

    // Each test starts from the original pool config with WORKERS children.
    @BeforeEach
    void resetPool() {
        exec("cp ${PhpFpm.POOL_CONF}.bak ${PhpFpm.POOL_CONF}")
        fpm.setPoolValue('pm.max_children', WORKERS as String)
    }

    @AfterAll
    static void teardown() {
        fpm.restorePoolConfig()
    }

    @Test
    @Order(1)
    void 'process tags are collected from the worker request despite preloading'() {
        startFpm(false)
        String control = processTagsFromRequest()
        log.info('Process tags without preloading: {}', control)
        assert control.contains('entrypoint.type:script'):
                "control: expected the worker's script entrypoint, got ${control}"

        startFpm(true)
        String preloaded = processTagsFromRequest()
        log.info('Process tags with preloading in the master: {}', preloaded)
        assert preloaded.contains('entrypoint.type:script') && !preloaded.contains('entrypoint.name:php'):
                "expected the worker's script entrypoint, not the master's preload request, got ${preloaded}"
    }

    @Test
    @Order(2)
    void 'workers publish their own OTel process context despite preloading'() {
        startFpm(false)
        String controlMaster = otelProcessContext(masterPid())
        Set<String> controlWorkers = servingWorkerPids()
        Map<String, String> controlCtx = controlWorkers.collectEntries { [(it): otelProcessContext(it)] }
        log.info('control: master OTel context: {}', printable(controlMaster))
        controlCtx.each { pid, c -> log.info('control: worker {} OTel context: {}', pid, printable(c)) }
        assert controlCtx.values().every { it != controlMaster }:
                'control: a worker that served a request should publish its own context'
        assert controlCtx.values().toSet().size() == controlCtx.size():
                'control: each worker should publish a different context'
        assert controlCtx.values().every { it.contains('entrypoint.type:script') }:
                'control: the worker contexts should carry the script process tags'

        startFpm(true)
        String master = otelProcessContext(masterPid())
        Set<String> workers = servingWorkerPids()
        Map<String, String> ctx = workers.collectEntries { [(it): otelProcessContext(it)] }
        log.info('Master OTel context: {}', printable(master))
        ctx.each { pid, c -> log.info('Worker {} OTel context: {}', pid, printable(c)) }
        assert ctx.values().every { it && it != master }:
                'a worker that served a request should publish its own context'
        assert ctx.values().toSet().size() == ctx.size():
                'each worker should publish a different context'
        assert ctx.values().every { it.contains('entrypoint.type:script') }:
                'the worker contexts should carry the script process tags'
    }

    @Test
    @Order(3)
    void 'crashes of workers are reported when the master spawned a root sidecar'() {
        startFpm(false)
        String controlPid = crashWorker()
        assert waitForCrashReport(30): "control: no crash report for worker ${controlPid}"

        startFpm(true)
        String pid = crashWorker()
        boolean reported = waitForCrashReport(30)
        String sidecarLog = exec('cat /tmp/logs/sidecar.log').stdout
        sidecarLog.readLines().findAll { it.contains('rejected connection') }.each {
            log.info('sidecar.log: {}', it)
        }
        assert reported: "no crash report for worker ${pid}"
        assert !sidecarLog.contains("rejected connection from pid ${pid}"):
                "the root sidecar rejected the crashing worker ${pid}"
    }

    @Test
    @Order(4)
    void 'replacement workers serve their first request without stalling'() {
        // The #4577 schedule: one worker, recycled every 5 requests, serial requests.
        fpm.setPoolValue('pm.max_children', '1')
        fpm.setPoolValue('pm.max_requests', '5')
        [false, true].each { boolean preload ->
            startFpm(preload)
            List<Map<String, Object>> results = (1..12).collect { timedRequest('/hello.php') }
            log.info('{}: request durations (ms): {}', phase(preload), results*.ms)
            grepLogs('dd_helper_fatal|recv failed \\(timed out\\)').readLines().each {
                log.info('{}: {}', phase(preload), it)
            }
            List<Integer> slow = results.findIndexValues { it.status != 200 || (it.ms as long) > 4000 }*.intValue()
            assert slow.isEmpty():
                    "${phase(preload)}: slow or failed requests at indexes ${slow}: ${results}"
        }
    }

    @Test
    @Order(5)
    void 'the FPM master holds no sidecar connection shared with workers'() {
        [false, true].each { boolean preload ->
            startFpm(preload, FPM_ENV, false)
            String master = masterPid()
            Set<String> masterSocks = seqSocketInodes(master)
            Map<String, Set<String>> workerSocks = workerPids().collectEntries { [(it): seqSocketInodes(it)] }
            List<Map<String, Object>> shared = seqSockets().findAll { (it.pids as Set).size() > 1 }
            log.info('{}: master {} sidecar sockets {}; workers {}; sockets held by several processes {}',
                    phase(preload), master, masterSocks, workerSocks, shared)
            assert shared.isEmpty(): "${phase(preload)}: sidecar sockets shared between processes: ${shared}"
            assert masterSocks.isEmpty(): "${phase(preload)}: the master holds sidecar sockets ${masterSocks}"

            // The check can see sidecar connections: a worker that served a
            // request holds one.
            assert timedRequest('/hello.php').status == 200
            assert workerPids().any { seqSocketInodes(it) }:
                    "${phase(preload)}: no worker holds a sidecar socket after a request"
        }
    }

    @Test
    @Order(6)
    void 'workers are served by a sidecar running as their own user'() {
        [false, true].each { boolean preload ->
            startFpm(preload, FPM_ENV, false)
            Map<String, Set<String>> uidsBefore = connectedSidecarPids().collectEntries { [(it): threadUids(it)] }
            log.info('{}: sidecars holding connections before any request, thread uids: {}', phase(preload), uidsBefore)

            Trace trace = CONTAINER.traceFromRequest('/hello.php') { HttpResponse<InputStream> resp ->
                assert resp.statusCode() == 200
            }
            String worker = spanPid(trace.first())
            String workerUid = processUid(worker)
            Set<String> workerSocks = seqSocketInodes(worker)
            Map<String, Set<String>> uidsAfter = connectedSidecarPids().collectEntries { [(it): threadUids(it)] }
            Map<String, Object> appsec = trace.first().metrics.findAll { it.key.startsWith('_dd.appsec.') }
            log.info('{}: worker {} (uid {}) sidecar sockets after its first request: {}; ' +
                    'sidecars holding connections, thread uids: {}; appsec metrics: {}',
                    phase(preload), worker, workerUid, workerSocks, uidsAfter, appsec)

            assert workerSocks: "${phase(preload)}: worker ${worker} has no sidecar connection after a request"
            assert uidsAfter: "${phase(preload)}: no sidecar process holds a connection: ${seqSockets()}"
            assert (uidsBefore + uidsAfter).every { pid, uids -> uids == [workerUid] as Set }:
                    "${phase(preload)}: a sidecar holding connections runs threads as another user than " +
                    "the workers' (${workerUid}): before ${uidsBefore}, after ${uidsAfter}"
            assert appsec['_dd.appsec.waf.duration'] != null:
                    "${phase(preload)}: the WAF did not run for the first request of worker ${worker}: ${appsec}"
        }
    }

    @Test
    @Order(7)
    void 'each worker has its own runtime id'() {
        [false, true].each { boolean preload ->
            startFpm(preload)
            concurrentRequests(WORKERS, WORKERS, '/preload_fork_pid.php?sleep_ms=1000')
            List<Trace> traces = collectTraces(WORKERS)
            Map<String, String> runtimeIds = traces.collectEntries {
                [(spanPid(it.first())): it.first().meta['runtime-id']]
            }
            log.info('{}: runtime ids per worker: {}', phase(preload), runtimeIds)
            assert runtimeIds.size() == WORKERS:
                    "${phase(preload)}: requests were served by ${runtimeIds.keySet()}, not by ${WORKERS} workers"
            assert runtimeIds.values().toSet().size() == WORKERS:
                    "${phase(preload)}: workers share a runtime id: ${runtimeIds}"
        }
    }

    @Test
    @Order(8)
    void 'per-pool configuration applies to workers'() {
        // Not DD_SERVICE / datadog.service: nginx sets DD_SERVICE per request
        // (fastcgi_param), which overrides both.
        exec("""printf '%s\\n' 'env[DD_ENV] = pool-env' 'php_admin_value[datadog.version] = pool-ver' \
                >> ${PhpFpm.POOL_CONF}""")
        [false, true].each { boolean preload ->
            startFpm(preload)
            Trace trace = CONTAINER.traceFromRequest('/hello.php') { HttpResponse<InputStream> resp ->
                assert resp.statusCode() == 200
            }
            def span = trace.first()
            log.info('{}: env={} version={}', phase(preload), span.meta['env'], span.meta['version'])
            assert span.meta['env'] == 'pool-env' && span.meta['version'] == 'pool-ver':
                    "${phase(preload)}: pool configuration not applied: " +
                    "env=${span.meta['env']}, version=${span.meta['version']}"
        }
    }

    @Test
    @Order(9)
    void 'telemetry counts every span under concurrency'() {
        int workers = 4
        int requests = 200
        fpm.setPoolValue('pm.max_children', workers as String)
        [false, true].each { boolean preload ->
            // With AppSec on, the first AppSec request of each worker times out
            // on the inherited connection and moves the worker to its own one.
            startFpm(preload, FPM_ENV, true, false)
            // Let the warm-up request's metrics flush (heartbeat: 10 s).
            Thread.sleep(12_000)
            CONTAINER.drainTelemetry(500)
            CONTAINER.clearTraces()

            List<Map<String, Object>> results = concurrentRequests(requests, workers, '/hello.php')
            assert results.every { it.status == 200 }: "${phase(preload)}: failed requests: ${results}"
            List<Trace> traces = collectTraces(requests)
            assert !traces.any { it.first().metrics?.get('_dd.appsec.enabled') }:
                    "precondition: AppSec should be disabled"
            int spans = traces.sum { it.size() } as int
            // Not the spans of the master's preload request, which its root sidecar may still report.
            Set<String> runtimeIds = traces.collect { it.first().meta['runtime-id'] as String }.toSet()

            double counted = 0
            long deadline = System.currentTimeMillis() + 40_000
            while (System.currentTimeMillis() < deadline) {
                List<Map> fromWorkers = CONTAINER.drainTelemetry(1000).findAll { it.runtime_id in runtimeIds }
                counted += TelemetryHelpers.filterMessages(fromWorkers, TelemetryHelpers.GenerateMetrics)
                        .collectMany { it.series }
                        .findAll { it.namespace == 'tracers' && it.name == 'spans_created' }
                        .sum { it.points.sum { p -> (p as List)[1] as double } } ?: 0
            }
            int noApp = grepLogs('No application found').readLines().size()
            log.info('{}: {} requests, {} spans in traces, {} counted by spans_created, ' +
                    '{} "No application found" lines', phase(preload), requests, spans, counted, noApp)
            assert counted == spans: "${phase(preload)}: spans_created counted ${counted} of ${spans} spans"
        }
    }

    @Test
    @Order(10)
    void 'AppSec blocks every attack under concurrency'() {
        int workers = 4
        fpm.setPoolValue('pm.max_children', workers as String)
        fpm.setPoolValue('pm.max_requests', '5')
        [false, true].each { boolean preload ->
            startFpm(preload)
            // Rule ua0-600-56x of /etc/recommended.json blocks this user agent.
            List<Map<String, Object>> results = concurrentRequests(40, workers, '/hello.php',
                    ['User-Agent': 'dd-test-scanner-log-block'])
            Map<Object, Integer> byStatus = results.countBy { it.status }
            log.info('{}: statuses {}; durations (ms) {}', phase(preload), byStatus, results*.ms)
            grepLogs('dd_helper_fatal|recv failed \\(timed out\\)|skipping').readLines().take(20).each {
                log.info('{}: {}', phase(preload), it)
            }
            assert byStatus == [(403): results.size()]: "${phase(preload)}: not every attack was blocked: ${byStatus}"
        }
    }

    @Test
    @Order(11)
    void 'thread mode serves replacement workers'() {
        fpm.setPoolValue('pm.max_children', '1')
        fpm.setPoolValue('pm.max_requests', '5')
        Map<String, String> env = FPM_ENV + [DD_TRACE_SIDECAR_CONNECTION_MODE: 'thread']
        [false, true].each { boolean preload ->
            int launchRc = launchFpm(env, preload ? PRELOAD_INI : NO_PRELOAD_INI, 15)
            List<Map<String, Object>> results = []
            // Stop at the first timeout: with one worker, later requests would queue behind it.
            while (results.size() < 7 && !results.any { it.status == -1 }) {
                results << timedRequest('/hello.php', [:], 20)
            }
            String master = masterPid()
            String masterThreads = exec("for t in /proc/${master}/task/*; do " +
                    'echo "$(cat $t/comm)=$(awk \'/^Uid/{print $2}\' $t/status)"; done').stdout.readLines().join(' ')
            log.info('{}: launch exit code {}; requests {}; master {} threads {}', phase(preload), launchRc,
                    results, master, masterThreads)
            assert launchRc == 0: "${phase(preload)}: php-fpm did not return after daemonizing (exit code ${launchRc})"
            assert results.every { it.status == 200 && (it.ms as long) < 4000 }:
                    "${phase(preload)}: slow, failed or hung requests: ${results}"
        }
    }

    @Test
    @Order(12)
    void 'a crash inside the preload request is reported'() {
        // Subprocess mode only: in thread mode, the process hosting the listener reports none of its crashes,
        // preloading or not (its receiver execs /proc/self/exe, which is php there).
        CONTAINER.drainTelemetry(500)
        int launchRc = launchFpm(FPM_ENV, CRASH_PRELOAD_INI, 15)
        assert launchRc == 139: "php-fpm should die of SIGSEGV while preloading (exit code ${launchRc})"
        assert waitForCrashReport(30): 'no crash report for the crash inside the preload request'
    }

    @Test
    @Order(13)
    void 'telemetry of the preload request is delivered'() {
        // Only the master runs a request: no request is sent to the workers.
        String service = 'preload-fork-master'
        exec('pkill -9 -f "[d]atadog-ipc-helper" || true')
        CONTAINER.drainTelemetry(500)
        fpm.restart(FPM_ENV + [DD_SERVICE: service], PRELOAD_INI)
        List<Map> fromMaster = []
        long deadline = System.currentTimeMillis() + 70_000
        while (!fromMaster && System.currentTimeMillis() < deadline) {
            fromMaster = CONTAINER.drainTelemetry(1000).findAll { it.application?.service_name == service }
        }
        log.info('Telemetry of the preload request: {}', fromMaster.collect { [it.runtime_id, it.request_type] })
        assert fromMaster: "no telemetry for service ${service}, which only the master's preload request has"
    }

    @Test
    @Order(14)
    void 'the root sidecar started by the preload request exits after its idle linger'() {
        startFpm(true, FPM_ENV + [_DD_DEBUG_SIDECAR_IDLE_LINGER_TIME_SECS: '2'], false)
        Set<String> rootSidecars = rootSidecarPids()
        long deadline = System.currentTimeMillis() + 10_000
        while (rootSidecars && System.currentTimeMillis() < deadline) {
            Thread.sleep(250)
            rootSidecars = rootSidecarPids()
        }
        assert rootSidecars.isEmpty(): "root sidecars still running 10 s after preloading: ${rootSidecars}"
    }

    @Test
    @Order(15)
    void 'per-pool AppSec enablement applies to workers'() {
        // php.ini enables AppSec and the pool disables it, then the reverse.
        [true, false].each { boolean iniEnabled ->
            exec("cp ${PhpFpm.POOL_CONF}.bak ${PhpFpm.POOL_CONF}")
            fpm.setPoolValue('pm.max_children', WORKERS as String)
            exec("echo 'php_admin_value[datadog.appsec.enabled] = ${iniEnabled ? 0 : 1}' >> ${PhpFpm.POOL_CONF}")
            [false, true].each { boolean preload ->
                startFpm(preload, FPM_ENV, true, iniEnabled)
                Trace trace = CONTAINER.traceFromRequest('/hello.php') { HttpResponse<InputStream> resp ->
                    assert resp.statusCode() == 200
                }
                def enabled = trace.first().metrics?.get('_dd.appsec.enabled')
                log.info('{}: php.ini AppSec enabled {}, pool disagrees; _dd.appsec.enabled={}',
                        phase(preload), iniEnabled, enabled)
                assert ((enabled as Integer) == 1) == !iniEnabled:
                        "${phase(preload)}: the pool's datadog.appsec.enabled=${iniEnabled ? 0 : 1} was not applied " +
                        "(_dd.appsec.enabled=${enabled})"
            }
        }
    }

    // Starts FPM like PhpFpm.restart, but kills the launching process after
    // timeoutSec, as it may not return. Returns its exit code (137: killed).
    private static int launchFpm(Map<String, String> env, String ini, int timeoutSec) {
        exec('pkill -9 -f "[d]atadog-ipc-helper" || true; ' +
                ': > /tmp/logs/php_fpm_error.log; : > /tmp/logs/sidecar.log; ' +
                ': > /tmp/logs/appsec.log; : > /tmp/logs/php_error.log')
        String exports = env.collect { k, v -> "export ${k}=${v};" }.join(' ')
        ExecResult res = exec("kill -9 \$(pgrep php-fpm) 2>/dev/null; sleep 0.2; ${exports} " +
                "timeout -s KILL ${timeoutSec} php-fpm -y ${PhpFpm.FPM_CONF} -c ${ini}; echo \$?")
        CONTAINER.clearTraces()
        res.stdout.readLines().last().trim() as int
    }

    // Restarts FPM from scratch, with or without preloading, and checks the
    // precondition each phase relies on: only preloading runs the preload
    // script, and workers do not talk to a root sidecar (subprocess mode only;
    // thread mode has no sidecar process). With warmup, one request is served
    // first.
    private static void startFpm(boolean preload, Map<String, String> env = FPM_ENV, boolean warmup = true,
                                 boolean appsec = true) {
        exec('pkill -9 -f "[d]atadog-ipc-helper" || true; ' +
                "rm -f ${PRELOAD_MARKER}; " +
                ': > /tmp/logs/php_fpm_error.log; : > /tmp/logs/sidecar.log; ' +
                ': > /tmp/logs/appsec.log; : > /tmp/logs/php_error.log')
        String ini = preload ? PRELOAD_INI : NO_PRELOAD_INI
        fpm.restart(env, appsec ? ini : ini.replace('.ini', '_no_appsec.ini'))
        if (warmup) {
            // Traces of the previous phase may still arrive: ignore them.
            CONTAINER.traceFromRequest('/hello.php', { HttpResponse<InputStream> resp ->
                assert resp.statusCode() == 200
            }, true)
        }
        // A file, not a request: some tests inspect the workers before any request.
        boolean preloadRan = exec("test -e ${PRELOAD_MARKER} && echo yes || echo no").stdout.trim() == 'yes'
        assert preloadRan == preload: "precondition: preload script ran = ${preloadRan}, preload = ${preload}"
        if (env['DD_TRACE_SIDECAR_CONNECTION_MODE'] != 'thread') {
            Set<String> rootSidecars = rootSidecarPids()
            if (!preload) {
                assert rootSidecars.isEmpty(): "precondition: control: a sidecar runs as root: ${rootSidecars}"
            } else {
                // The preload request runs the full init in the root master, which starts a root sidecar;
                // its teardown closes the master's connection, and the sidecar exits after its idle linger.
                // A short linger may end before this check.
                if (!env.containsKey('_DD_DEBUG_SIDECAR_IDLE_LINGER_TIME_SECS')) {
                    assert rootSidecars: 'precondition: preload: no root sidecar, so the loop below checks nothing'
                }
                Set<String> connected = rootSidecars
                long deadline = System.currentTimeMillis() + 5_000
                while (connected && System.currentTimeMillis() < deadline) {
                    Thread.sleep(200)
                    connected = connectedSidecarPids().intersect(rootSidecars)
                }
                assert connected.isEmpty(): "precondition: preload: a root sidecar still holds connections: ${connected}"
            }
        }
        CONTAINER.clearTraces()
        CONTAINER.drainTelemetry(500)
    }

    private static String spanPid(span) {
        def pid = span.metrics?.get('process_id') ?: span.meta?.get('process_id')
        assert pid != null: "no process_id on span: metrics ${span.metrics}, meta ${span.meta}"
        (pid as double).longValue() as String
    }

    private static String phase(boolean preload) {
        preload ? 'preload' : 'control'
    }

    // One request with a client timeout; status -1 means it timed out.
    private static Map<String, Object> timedRequest(String path, Map<String, String> headers = [:],
                                                    int timeoutSec = 30) {
        HttpRequest.Builder b = CONTAINER.buildReq(path).timeout(Duration.ofSeconds(timeoutSec)).GET()
        headers.each { k, v -> b.header(k, v) }
        long start = System.nanoTime()
        int status
        try {
            status = CONTAINER.httpClient.send(b.build(), ofString()).statusCode()
        } catch (HttpTimeoutException ignored) {
            status = -1
        }
        [status: status, ms: (System.nanoTime() - start).intdiv(1_000_000)]
    }

    // Sends total requests, at most parallel of them at a time.
    private static List<Map<String, Object>> concurrentRequests(int total, int parallel, String path,
                                                                Map<String, String> headers = [:]) {
        ExecutorService pool = Executors.newFixedThreadPool(parallel)
        try {
            List<Future<Map<String, Object>>> futures = (1..total).collect {
                pool.submit({ timedRequest(path, headers) } as Callable<Map<String, Object>>)
            }
            futures*.get()
        } finally {
            pool.shutdownNow()
        }
    }

    // Collects up to n traces, waiting up to 15 s for each.
    private static List<Trace> collectTraces(int n) {
        List<Trace> traces = []
        while (traces.size() < n) {
            try {
                traces << (CONTAINER.nextCapturedTrace() as Trace)
            } catch (AssertionError ignored) {
                break
            }
        }
        traces
    }

    // Established unix SOCK_SEQPACKET sockets (sidecar connections): local and
    // peer inode (always 0 in CI: unusable), and the pids holding the local end.
    private static List<Map<String, Object>> seqSockets() {
        exec('ss -xpn').stdout.readLines().findAll { it.startsWith('u_seq') }.collect { String line ->
            String[] f = line.trim().split(/\s+/)
            [local: f[5], peer: f[7], pids: (line =~ /pid=(\d+)/).collect { it[1] }.toSet()]
        }
    }

    private static Set<String> seqSocketInodes(String pid) {
        seqSockets().findAll { pid in it.pids }.collect { it.local as String }.toSet()
    }

    // Sidecar processes holding an established sidecar connection. Which worker each one serves is
    // unknown: ss cannot pair the two ends of a connection in CI (its peer column reads 0 there).
    private static Set<String> connectedSidecarPids() {
        Set<String> sidecars = exec('pgrep -f "[d]atadog-ipc-helper" || true').stdout.readLines()*.trim()
                .findAll { it }.toSet()
        seqSockets().collectMany { it.pids as Set<String> }.findAll { it in sidecars }.toSet()
    }

    // Sidecar processes running as root (gone ones are skipped).
    private static Set<String> rootSidecarPids() {
        exec('for p in $(pgrep -f "[d]atadog-ipc-helper"); do ' +
                '[ "$(stat -c %u /proc/$p 2>/dev/null)" = 0 ] && echo $p; done; true')
                .stdout.readLines()*.trim().findAll { it }.toSet()
    }

    // Real uids of every thread of pid.
    private static Set<String> threadUids(String pid) {
        exec("awk '/^Uid/{print \$2}' /proc/${pid}/task/*/status").stdout.readLines()*.trim().toSet()
    }

    private static String processUid(String pid) {
        exec("awk '/^Uid/{print \$2}' /proc/${pid}/status").stdout.trim()
    }

    private static String grepLogs(String pattern) {
        exec("grep -hE '${pattern}' /tmp/logs/appsec.log /tmp/logs/php_error.log /tmp/logs/sidecar.log || true").stdout
    }

    private static String processTagsFromRequest() {
        Trace trace = CONTAINER.traceFromRequest('/hello.php') { HttpResponse<InputStream> resp ->
            assert resp.statusCode() == 200
        }
        String tags = trace.findResult { it.meta?.get('_dd.tags.process') }
        assert tags: "no _dd.tags.process in trace; meta keys: ${trace.first().meta?.keySet()}"
        tags
    }

    // PhpFpm.workerPids() also matches its own bash -c command line.
    private static List<String> workerPids() {
        exec("pgrep -f '[p]hp-fpm: pool' || true").stdout.readLines()*.trim().findAll { it }
    }

    private static String masterPid() {
        exec("pgrep -o -f '[p]hp-fpm: master'").stdout.trim()
    }

    // Keeps every worker busy at once so that each of them serves a request.
    private static Set<String> servingWorkerPids() {
        List<CompletableFuture<HttpResponse<String>>> futures = (1..WORKERS).collect {
            HttpRequest req = CONTAINER.buildReq('/preload_fork_pid.php?sleep_ms=1000').GET().build()
            CONTAINER.httpClient.sendAsync(req, ofString())
        }
        Set<String> pids = futures.collect { it.get().body().trim() }.toSet()
        assert pids.size() == WORKERS: "requests were served by ${pids}, not by ${WORKERS} workers"
        Thread.sleep(500)
        CONTAINER.clearTraces()
        pids
    }

    private static String otelProcessContext(String pid) {
        ExecResult res = CONTAINER.execInContainer('php', '-n', OTEL_CTX_READER, pid)
        assert res.exitCode == 0: "could not read the OTel process context of ${pid}: ${res.stderr}"
        res.stdout.trim()
    }

    // Returns the pid of the worker that crashed, as logged by the FPM master
    // (the log is truncated by startFpm, so it belongs to this phase).
    private static String crashWorker() {
        HttpResponse<String> resp = CONTAINER.httpClient.send(
                CONTAINER.buildReq('/preload_fork_crash.php').GET().build(), ofString())
        log.info('Crash request answered with {}', resp.statusCode())
        String crashed = exec(
                "grep -o 'child [0-9]* exited on signal 11' /tmp/logs/php_fpm_error.log | tail -1 | awk '{print \$2}'")
                .stdout.trim()
        assert crashed: 'no worker crashed'
        crashed
    }

    private static String printable(String s) {
        s ? s.replaceAll(/[^\x20-\x7e]/, '.') : '<none>'
    }

    private static boolean waitForCrashReport(int timeoutSec) {
        long deadline = System.currentTimeMillis() + timeoutSec * 1000L
        while (System.currentTimeMillis() < deadline) {
            def logs = TelemetryHelpers.filterMessages(
                    CONTAINER.drainTelemetry(500), TelemetryHelpers.Logs, false)
            def crash = logs*.logs.flatten().find { it.is_crash }
            if (crash) {
                log.info('Crash report: tags={} message={}', crash.tags, crash.message?.take(300))
                return true
            }
        }
        false
    }

    private static ExecResult exec(String script) {
        ExecResult res = CONTAINER.execInContainer('bash', '-c', script)
        assert res.exitCode == 0: "command failed: ${script}\n${res.stderr}"
        res
    }

    // Prints the raw OTel process context payload of another process, read
    // through /proc/<pid>/mem (the test runs as root), or nothing if the
    // process has published none. The mapping is MADV_DONTFORK, so a
    // process forked after publishing has none: this includes the FPM
    // master, which daemonizes with fork() after MINIT published the context.
    private static java.nio.file.Path writeOtelCtxReader() {
        def file = File.createTempFile('preload_fork_otel_ctx', '.php')
        file.deleteOnExit()
        file.text = '''<?php
$pid = (int) $argv[1];
foreach (file("/proc/$pid/maps", FILE_IGNORE_NEW_LINES) as $line) {
    if (strpos($line, 'OTEL_CTX') === false) {
        continue;
    }
    $mem = fopen("/proc/$pid/mem", 'rb');
    fseek($mem, hexdec(strtok($line, '-')));
    $h = unpack('a8signature/Vversion/Vsize/Ppublished/Pptr', fread($mem, 32));
    if ($h['signature'] !== 'OTEL_CTX') {
        fwrite(STDERR, "bad signature\\n");
        exit(1);
    }
    fseek($mem, $h['ptr']);
    echo fread($mem, $h['size']);
    exit(0);
}
fwrite(STDERR, "no OTEL_CTX mapping\\n");
exit(0);
'''
        file.toPath()
    }
}
