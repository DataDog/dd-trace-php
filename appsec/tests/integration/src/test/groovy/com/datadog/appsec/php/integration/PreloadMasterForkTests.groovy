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
import org.junit.jupiter.api.condition.EnabledIfSystemProperty
import org.testcontainers.containers.Container.ExecResult
import org.testcontainers.junit.jupiter.Container
import org.testcontainers.junit.jupiter.Testcontainers

import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.net.http.HttpTimeoutException
import java.time.Duration
import java.util.concurrent.Callable
import java.util.concurrent.ExecutorService
import java.util.concurrent.Executors
import java.util.concurrent.Future

import static com.datadog.appsec.php.integration.TestParams.getPhpVersion
import static com.datadog.appsec.php.integration.TestParams.getVariant
import static com.datadog.appsec.php.integration.TestParams.phpVersionAtLeast
import static java.net.http.HttpResponse.BodyHandlers.ofString
import static org.junit.jupiter.api.Assertions.assertAll

/**
 * Per-process state captured by the OPcache preload request in a root FPM
 * master (opcache.preload_user=root, so on PHP 8.3+ preloading runs inside the
 * master) and inherited by the www-data workers FPM forks with fork().
 *
 * Most tests exercise worker behavior with and without preloading. The
 * profiler test checks that worker pool settings apply after preload.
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
            printf '%s\\n' 'if (getenv("TEST_PRELOAD_THROW")) { try { throw new Exception(); } catch (Exception \$e) {} }' >> ${PRELOAD_SCRIPT}
            cp /etc/php/php.ini ${NO_PRELOAD_INI}
            printf '${opcacheLine}opcache.enable=1\\n' >> ${NO_PRELOAD_INI}
            cp ${NO_PRELOAD_INI} ${PRELOAD_INI}
            printf 'opcache.preload=${PRELOAD_SCRIPT}\\nopcache.preload_user=root\\n' >> ${PRELOAD_INI}
            for f in ${NO_PRELOAD_INI} ${PRELOAD_INI}; do
                grep -v '^datadog.appsec.enabled' \$f > \${f%.ini}_no_appsec.ini
                echo 'datadog.appsec.enabled=false' >> \${f%.ini}_no_appsec.ini
            done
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
    void 'each worker initializes its own metadata and applies pool settings'() {
        // nginx sets DD_SERVICE per request, so exercise pool configuration with env and version.
        exec("""printf '%s\\n' 'env[DD_ENV] = pool-env' 'php_admin_value[datadog.version] = pool-ver' \
                >> ${PhpFpm.POOL_CONF}""")
        [false, true].each { boolean preload ->
            startFpm(preload: preload, warmup: false)
            def responses = concurrentRequests(WORKERS, WORKERS, '/preload_fork_pid.php?sleep_ms=1000')
            assert responses.every { it.status == 200 }: "${phase(preload)}: failed requests: ${responses}"
            List<Trace> traces = collectTraces(WORKERS)
            Map<String, Trace> workerTraces = traces.collectEntries { [(spanPid(it.first())): it] }
            assert workerTraces.size() == WORKERS: "${phase(preload)}: expected ${WORKERS} workers: ${workerTraces.keySet()}"

            List<String> contexts = workerTraces.keySet().collect { otelProcessContext(it) }
            List<String> runtimeIds = traces.collect { it.first().meta['runtime-id'] }
            assertAll(phase(preload),
                    {
                        workerTraces.each { pid, trace ->
                            String tags = trace.findResult { it.meta?.get('_dd.tags.process') }
                            assert tags?.contains('entrypoint.type:script') && !tags.contains('entrypoint.name:php'):
                                    "worker ${pid} has unexpected process tags: ${tags}"
                        }
                    },
                    {
                        assert contexts.every { it.contains('entrypoint.type:script') }:
                                'each worker should publish OTel context with script process tags'
                        assert contexts.toSet().size() == WORKERS: 'each worker should publish a distinct OTel context'
                    },
                    {
                        assert runtimeIds.every { it } && runtimeIds.toSet().size() == WORKERS:
                                "expected distinct worker runtime IDs: ${runtimeIds}"
                    },
                    {
                        assert traces.every { it.first().meta['env'] == 'pool-env' && it.first().meta['version'] == 'pool-ver' }:
                                'workers should apply both environment and INI pool settings'
                    })
        }
    }

    @Test
    @Order(2)
    void 'workers open their own sidecar connections under their own user'() {
        [false, true].each { boolean preload ->
            startFpm(preload: preload, warmup: false)
            String master = masterPid()
            List<Set<String>> before = seqSocketOwners()
            Set<String> rootSidecars = sidecarPids().findAll { processUid(it) == '0' }

            Trace trace = CONTAINER.traceFromRequest('/hello.php') { HttpResponse<InputStream> resp ->
                assert resp.statusCode() == 200
            }
            String worker = spanPid(trace.first())
            String uid = processUid(worker)
            List<Set<String>> after = seqSocketOwners()
            Set<String> connectedSidecars = after.flatten().toSet().intersect(sidecarPids())

            assertAll(phase(preload),
                    {
                        assert !rootSidecars: "root sidecars before the first worker request: ${rootSidecars}"
                    },
                    {
                        assert before.every { it.size() <= 1 && !(master in it) }:
                                "master-owned or inherited sidecar sockets before the first request: ${before}"
                        assert after.any { worker in it }: "worker ${worker} has no sidecar socket"
                    },
                    {
                        assert connectedSidecars: "no sidecar holds a connection: ${after}"
                        assert connectedSidecars.every { threadUids(it) == [uid] as Set }:
                                "connected sidecars ${connectedSidecars} should run as worker UID ${uid}"
                    },
                    {
                        assert trace.first().metrics['_dd.appsec.waf.duration'] != null:
                                "the WAF did not run for the first request of worker ${worker}"
                    })
        }
    }

    @Test
    @Order(3)
    void 'worker crashes reach the agent'() {
        [false, true].each { boolean preload ->
            startFpm(preload: preload)
            String pid = crashWorker()
            assert waitForCrashReport(30): "${phase(preload)}: no crash report for worker ${pid}"
        }
    }

    @Test
    @Order(4)
    void 'telemetry counts every span under concurrency'() {
        int workers = 4
        int requests = 200
        fpm.setPoolValue('pm.max_children', workers as String)
        [false, true].each { boolean preload ->
            // With AppSec on, the first AppSec request of each worker times out
            // on the inherited connection and moves the worker to its own one.
            startFpm(preload: preload, appsec: false)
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

            double counted = 0
            long deadline = System.currentTimeMillis() + 40_000
            while (System.currentTimeMillis() < deadline) {
                counted += TelemetryHelpers.filterMessages(CONTAINER.drainTelemetry(1000),
                        TelemetryHelpers.GenerateMetrics)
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
    @Order(5)
    void 'AppSec blocks promptly while workers are recycled'() {
        int workers = 4
        fpm.setPoolValue('pm.max_children', workers as String)
        fpm.setPoolValue('pm.max_requests', '5')
        [false, true].each { boolean preload ->
            startFpm(preload: preload)
            // Rule ua0-600-56x of /etc/recommended.json blocks this user agent.
            List<Map<String, Object>> results = concurrentRequests(40, workers, '/hello.php',
                    ['User-Agent': 'dd-test-scanner-log-block'])
            assert results.every { it.status == 403 && (it.ms as long) < 4000 }:
                    "${phase(preload)}: slow or unblocked requests while recycling workers: ${results}"
        }
    }

    @Test
    @Order(6)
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
    @Order(7)
    @EnabledIfSystemProperty(named = 'WITH_PROFILER', matches = 'true')
    void 'profiling samples at the worker pool distances after preloading'() {
        fpm.setPoolValue('pm.max_children', '1')
        exec("""rm -f ${PRELOAD_MARKER}
                printf '%s\\n' 'env[DD_PROFILING_ALLOCATION_SAMPLING_DISTANCE] = 1' \
                'env[DD_PROFILING_EXCEPTION_SAMPLING_DISTANCE] = 1' >> ${PhpFpm.POOL_CONF}""")
        // The profiler keeps a copy of the master's stderr across daemonization.
        String profilerLog = '/tmp/logs/preload_profiler.log'
        int launchRc = launchFpm([
                TEST_PRELOAD_THROW                       : '1',
                DD_TRACE_ENABLED                         : '0',
                DD_PROFILING_ENABLED                     : '1',
                DD_PROFILING_LOG_LEVEL                   : 'trace',
                DD_PROFILING_ALLOCATION_SAMPLING_DISTANCE: '1073741824',
                DD_PROFILING_EXCEPTION_SAMPLING_DISTANCE : '100',
        ], PRELOAD_INI.replace('.ini', '_no_appsec.ini'), 15, profilerLog)
        assert launchRc == 0: "FPM launch failed: ${exec("cat ${profilerLog}").stdout}"
        exec("test -e ${PRELOAD_MARKER}")

        HttpResponse<String> response = CONTAINER.httpClient.send(
                CONTAINER.buildReq('/preload_fork_samples.php').timeout(Duration.ofSeconds(30)).GET().build(), ofString())
        assert response.statusCode() == 200
        assert response.body().trim() == '1/1': "worker sampling distances: ${response.body()}"

        // At distance 1, nearly all allocations and about half the exceptions are sampled.
        // Count selected samples even when the profiler queue is full.
        List<Integer> counts = exec('''awk '
            /Sent stack sample/ || /Failed to send stack sample.*: sending on a full channel$/ {
                if (/ bytes allocated/) allocations++
                if (/ with Exception PreloadSamplerWorkerException /) exceptions++
            }
            END { print allocations+0, exceptions+0 }
        ' ''' + profilerLog).stdout.tokenize()*.toInteger()
        assertAll(
                { assert counts[0] >= 512: "expected allocation samples at distance 1, got ${counts[0]}" },
                { assert counts[1] >= 250: "expected exception samples at distance 1, got ${counts[1]}" })
    }

    // Starts FPM like PhpFpm.restart, but kills the launching process after
    // timeoutSec, as it may not return. Returns its exit code (137: killed).
    private static int launchFpm(Map<String, String> env, String ini, int timeoutSec, String stderrFile = null) {
        exec('pkill -9 -f "[d]atadog-ipc-helper" || true; ' +
                ': > /tmp/logs/php_fpm_error.log; : > /tmp/logs/sidecar.log; ' +
                ': > /tmp/logs/appsec.log; : > /tmp/logs/php_error.log')
        String exports = env.collect { k, v -> "export ${k}=${v};" }.join(' ')
        String redirect = stderrFile ? "2>${stderrFile}" : ''
        ExecResult res = exec("kill -9 \$(pgrep php-fpm) 2>/dev/null; sleep 0.2; ${exports} " +
                "timeout -s KILL ${timeoutSec} php-fpm -y ${PhpFpm.FPM_CONF} -c ${ini} ${redirect}; echo \$?")
        CONTAINER.clearTraces()
        res.stdout.readLines().last().trim() as int
    }

    // Restarts FPM from scratch and checks that the preload script ran only
    // when preloading was enabled. With warmup, one request is served first.
    private static void startFpm(Map<String, Boolean> options) {
        boolean preload = options.preload
        boolean warmup = options.getOrDefault('warmup', true)
        boolean appsec = options.getOrDefault('appsec', true)
        exec('pkill -9 -f "[d]atadog-ipc-helper" || true; ' +
                "rm -f ${PRELOAD_MARKER}; " +
                ': > /tmp/logs/php_fpm_error.log; : > /tmp/logs/sidecar.log; ' +
                ': > /tmp/logs/appsec.log; : > /tmp/logs/php_error.log')
        String ini = preload ? PRELOAD_INI : NO_PRELOAD_INI
        fpm.restart(FPM_ENV, appsec ? ini : ini.replace('.ini', '_no_appsec.ini'))
        if (warmup) {
            // Traces of the previous phase may still arrive: ignore them.
            CONTAINER.traceFromRequest('/hello.php', { HttpResponse<InputStream> resp ->
                assert resp.statusCode() == 200
            }, true)
        }
        // A file, not a request: some tests inspect the workers before any request.
        boolean preloadRan = exec("test -e ${PRELOAD_MARKER} && echo yes || echo no").stdout.trim() == 'yes'
        assert preloadRan == preload: "precondition: preload script ran = ${preloadRan}, preload = ${preload}"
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

    private static List<Trace> collectTraces(int count) {
        (1..count).collect { CONTAINER.nextCapturedTrace() as Trace }
    }

    // Only the PIDs holding each SOCK_SEQPACKET socket are needed.
    // The peer inode is unavailable in some CI environments.
    private static List<Set<String>> seqSocketOwners() {
        exec('ss -xpn').stdout.readLines().findAll { it.startsWith('u_seq') }.collect { line ->
            (line =~ /pid=(\d+)/).collect { it[1] }.toSet()
        }
    }

    private static Set<String> sidecarPids() {
        exec('pgrep -f "[d]atadog-ipc-helper" || true').stdout.readLines()*.trim().toSet()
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

    private static String masterPid() {
        exec("pgrep -o -f '[p]hp-fpm: master'").stdout.trim()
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
        // Nginx can respond before the FPM master reaps and logs the worker.
        long deadline = System.nanoTime() + Duration.ofSeconds(5).toNanos()
        while (System.nanoTime() < deadline) {
            List<String> crashes = exec(
                    '''sed -nE 's/.*child ([0-9]+) exited on signal 11([^0-9]|$).*/\\1/p' /tmp/logs/php_fpm_error.log''')
                    .stdout.readLines()
            if (crashes) {
                return crashes.last()
            }
            Thread.sleep(100)
        }
        throw new AssertionError('FPM did not log a worker SIGSEGV within 5 seconds' as Object)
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
