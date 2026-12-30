package com.datadog.appsec.php.docker

import com.datadog.appsec.php.mock_agent.MockDatadogAgent
import com.datadog.appsec.php.mock_openai.MockOpenAIServer
import com.datadog.appsec.php.mock_agent.rem_cfg.RemoteConfigRequest
import com.datadog.appsec.php.mock_agent.rem_cfg.RemoteConfigResponse
import com.datadog.appsec.php.mock_agent.rem_cfg.Target
import com.datadog.appsec.php.model.Trace
import com.github.dockerjava.api.command.CreateContainerCmd
import com.github.dockerjava.api.command.ExecCreateCmdResponse
import com.github.dockerjava.api.exception.NotFoundException
import com.github.dockerjava.api.model.Bind
import com.github.dockerjava.api.model.Ulimit
import com.github.dockerjava.api.model.Volume
import com.google.common.util.concurrent.SettableFuture
import groovy.json.JsonOutput
import groovy.transform.CompileStatic
import groovy.transform.TypeCheckingMode
import groovy.transform.stc.ClosureParams
import groovy.transform.stc.FromAbstractTypeMethods
import groovy.transform.stc.FromString
import groovy.util.logging.Slf4j
import org.slf4j.Logger
import org.slf4j.LoggerFactory
import org.testcontainers.Testcontainers
import org.testcontainers.containers.BindMode
import org.testcontainers.containers.GenericContainer
import org.testcontainers.containers.output.FrameConsumerResultCallback
import org.testcontainers.containers.output.OutputFrame
import org.testcontainers.containers.output.Slf4jLogConsumer
import org.testcontainers.containers.wait.strategy.WaitStrategy
import org.testcontainers.containers.wait.strategy.WaitStrategyTarget

import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.nio.charset.StandardCharsets
import java.time.Duration
import java.time.Instant
import java.util.concurrent.Future
import java.util.function.Consumer
import java.util.function.Supplier

@CompileStatic
@Slf4j
class AppSecContainer<SELF extends AppSecContainer<SELF>> extends GenericContainer<SELF> {
    private final static Logger DOCKER_OUTPUT_LOGGER = LoggerFactory.getLogger('docker')
    private String imageName
    private Consumer<OutputFrame> logConsumer
    private File logsDir
    // Set to true to include sidecar.log in stdout (very verbose)
    private static final boolean TAIL_SIDECAR_LOG = false
    private static final boolean CHECK_CORE_DUMPS = System.getProperty('checkCoreDumps') != null
    private String wwwDir
    private String wwwSrcDir
    private String savedCorePattern = null
    public final HttpClient httpClient = HttpClient.newBuilder()
                    .followRedirects(HttpClient.Redirect.NEVER)
                    .connectTimeout(Duration.ofSeconds(5))
                    .build()

    /**
     * Set by Bits Code sandboxes, where a managed Podman serves the Docker API.
     * Testcontainers' host port exposure doesn't work there (see
     * {@link #exposeHostPorts}).
     */
    private static final boolean MANAGED_PODMAN = System.getenv('CODEGEN_PODMAN_ENABLED') == '1'

    private MockDatadogAgent mockDatadogAgent = new MockDatadogAgent()

    AppSecContainer(Map options) {
        super(imageNameFuture(options))
        processOptions(options)
        dependsOn mockDatadogAgent
        withCreateContainerCmdModifier(cmd -> {
            cmd.hostConfig.withInit(true)
        })
        withEnv 'DD_API_SECURITY_DOWNSTREAM_BODY_ANALYSIS_SAMPLE_RATE', '1.0'
        withExposedPorts(80)
    }

    private static Future<String> imageNameFuture(Map options) {
        var ret = SettableFuture.create()
        options['imageNameFuture'] = ret
        (Future)ret
    }

    @Override
    protected void configure() {
        if (MANAGED_PODMAN) {
            // Containers reach the host directly; host-gateway is the address
            // of host.containers.internal.
            withExtraHost 'host.testcontainers.internal', 'host-gateway'
            // The sandbox intercepts the containers' TLS traffic with a CA
            // that only the host's bundle includes.
            String caBundle = '/etc/ssl/certs/ca-certificates.crt'
            withFileSystemBind caBundle, caBundle, BindMode.READ_ONLY
        }
        exposeHostPorts(mockDatadogAgent.port)
        withEnv 'DD_AGENT_HOST', 'host.testcontainers.internal'
        withEnv 'DD_TRACE_AGENT_PORT', mockDatadogAgent.port as String
        withEnv 'DD_TRACE_GENERATE_ROOT_SPAN', '1'
        withEnv 'DD_TRACE_ENABLED', '1'
        withEnv 'DD_SERVICE', 'appsec_int_tests'
        withEnv 'DD_ENV', 'integration'
        withEnv 'DD_TRACE_LOG_LEVEL', 'info,startup=off'
        withEnv 'DD_TRACE_AGENT_FLUSH_AFTER_N_REQUESTS', '0'
        withEnv 'DD_TRACE_AGENT_FLUSH_INTERVAL', '50' // in ms
        withEnv 'DD_TRACE_SIDECAR_TRACE_SENDER', '0'
        withEnv 'DD_TRACE_DEBUG', '1'
        withEnv 'DD_AUTOLOAD_NO_COMPILE', 'true' // must be exactly 'true'
        withEnv 'DD_TRACE_GIT_METADATA_ENABLED', '0'
        withEnv 'DD_EXPERIMENTAL_PROPAGATE_PROCESS_TAGS_ENABLED', '0'
        withEnv 'DD_INSTRUMENTATION_TELEMETRY_ENABLED', '1'
        String githubReleasesMirror = System.getenv('GITHUB_RELEASES_MIRROR')
        if (githubReleasesMirror) {
            withEnv 'GITHUB_RELEASES_MIRROR', githubReleasesMirror
        }
        // very verbose:
        withEnv '_DD_DEBUG_SIDECAR_LOG_METHOD', 'file:///tmp/logs/sidecar.log'
        withEnv 'DD_TELEMETRY_HEARTBEAT_INTERVAL', '10'
        // withEnv '_DD_SHARED_LIB_DEBUG', '1'
        if (System.getProperty('XDEBUG') == '1') {
            exposeHostPorts(9003)
            withEnv 'XDEBUG', '1'
            withEnv 'PHP_IDE_CONFIG', "serverName=appsec_int_tests"
        }
    }

    /**
     * Makes host ports reachable from the container at
     * {@code host.testcontainers.internal}.
     *
     * <p>Testcontainers does this with an sshd sidecar that tunnels the ports
     * back to the host, and attaches every later container to the sidecar's
     * network. Under managed Podman the SSH tunnel fails, and the sandbox
     * refuses to start containers that publish ports while on more than one
     * network. There, the hostname is mapped to the host gateway instead (see
     * {@link #configure}), which reaches every host port, so this is a no-op.
     */
    protected void exposeHostPorts(int... ports) {
        if (!MANAGED_PODMAN) {
            Testcontainers.exposeHostPorts(ports)
        }
    }

    @Override
    protected void doStart() {
        super.doStart()
        this.logConsumer = createLogConsumer()
        followOutput(logConsumer)
        overlayWww()
        enableCoredumps()
        runInitialize()
        enableCoredumps()
    }

    private Consumer<OutputFrame> createLogConsumer() {
        Slf4jLogConsumer baseConsumer = new Slf4jLogConsumer(DOCKER_OUTPUT_LOGGER)
        if (TAIL_SIDECAR_LOG) {
            return baseConsumer
        }
        // Filter out sidecar.log content from stdout
        // tail -F outputs "==> /path/to/file <==" when switching files
        new SidecarLogFilteringConsumer(baseConsumer)
    }

    @CompileStatic
    private static class SidecarLogFilteringConsumer implements Consumer<OutputFrame> {
        private final Consumer<OutputFrame> delegate
        private volatile boolean inSidecarLog = false

        SidecarLogFilteringConsumer(Consumer<OutputFrame> delegate) {
            this.delegate = delegate
        }

        @Override
        void accept(OutputFrame frame) {
            String text = frame.utf8String
            if (text == null) {
                delegate.accept(frame)
                return
            }

            // Check for tail -F file header
            if (text.contains('==>') && text.contains('<==')) {
                inSidecarLog = text.contains('sidecar.log')
                if (inSidecarLog) {
                    return // Skip the sidecar.log header line
                }
            }

            if (!inSidecarLog) {
                delegate.accept(frame)
            }
        }
    }

    Object nextCapturedTrace() {
        mockDatadogAgent.nextTrace(15000)
    }

    void assertNoTraces() {
        List<Object> traces = mockDatadogAgent.drainTraces()
        if (traces.size() > 0) {
            throw new AssertionError((Object)"Got traces that were not fetched: $traces")
        }
    }

    void clearTraces() {
        mockDatadogAgent.drainTraces()
    }

    List<Object> drainTelemetry(int timeoutInMs) {
        mockDatadogAgent.drainTelemetry(timeoutInMs)
    }

    void setNextRCResponse(Target target, RemoteConfigResponse nextResponse) {
        mockDatadogAgent.setNextRCResponse(target, nextResponse)
    }

    RemoteConfigRequest waitForRCVersion(Target target, long version, long timeoutInMs) {
        mockDatadogAgent.waitForRCVersion(target, version, timeoutInMs)
    }

    Supplier<RemoteConfigRequest> applyRemoteConfig(Target target, Map<String, Map> files) {
        Map<String, byte[]> encodedFiles = files
                .findAll { it.value != null }
                .collectEntries {
                    [
                            it.key,
                            JsonOutput.toJson(it.value).getBytes(StandardCharsets.UTF_8)
                    ]
                }
        long newVersion = nextRCVersion
        def rcr = new RemoteConfigResponse()
        rcr.clientConfigs = files.keySet() as List
        rcr.targetFiles = encodedFiles.collect {
            new RemoteConfigResponse.TargetFile(
                    path: it.key,
                    raw: new String(
                            Base64.encoder.encode(it.value),
                            StandardCharsets.ISO_8859_1)
            )
        }
        rcr.targets = new RemoteConfigResponse.Targets(
                signatures: [],
                targetsSigned: new RemoteConfigResponse.Targets.TargetsSigned(
                        type: 'root',
                        custom: new RemoteConfigResponse.Targets.TargetsSigned.TargetsCustom(
                                opaqueBackendState: 'ABCDEF'
                        ),
                        specVersion: '1.0.0',
                        expires: Instant.parse('2030-01-01T00:00:00Z'),
                        version: newVersion,
                        targets: encodedFiles.collectEntries {
                            [
                                    it.key,
                                    new RemoteConfigResponse.Targets.ConfigTarget(
                                            hashes: [sha256: RemoteConfigResponse.sha256(it.value).toString(16).padLeft(64, '0')],
                                            length: it.value.size(),
                                            custom: new RemoteConfigResponse.Targets.ConfigTarget.ConfigTargetCustom(
                                                    version: newVersion
                                            )
                                    )
                            ]
                        }
                ),
        )

        setNextRCResponse(target, rcr)

        long start = System.currentTimeMillis()
        return { -> waitForRCVersion(target, newVersion,
                5_000 - (Math.max(0, System.currentTimeMillis() - start))) }
    }

    /**
     * Apply remote config with raw byte content instead of JSON-encoded maps.
     * This allows testing with malformed/corrupted config data.
     *
     * @param target The RC target
     * @param files Map of config paths to raw byte arrays
     * @return Supplier that waits for RC request confirmation
     */
    Supplier<RemoteConfigRequest> applyRemoteConfigRaw(Target target, Map<String, byte[]> files) {
        Map<String, byte[]> encodedFiles = files.findAll { it.value != null }
        long newVersion = nextRCVersion
        def rcr = new RemoteConfigResponse()
        rcr.clientConfigs = files.keySet() as List
        rcr.targetFiles = encodedFiles.collect {
            new RemoteConfigResponse.TargetFile(
                    path: it.key,
                    raw: new String(
                            Base64.encoder.encode(it.value),
                            StandardCharsets.ISO_8859_1)
            )
        }
        rcr.targets = new RemoteConfigResponse.Targets(
                signatures: [],
                targetsSigned: new RemoteConfigResponse.Targets.TargetsSigned(
                        type: 'root',
                        custom: new RemoteConfigResponse.Targets.TargetsSigned.TargetsCustom(
                                opaqueBackendState: 'ABCDEF'
                        ),
                        specVersion: '1.0.0',
                        expires: Instant.parse('2030-01-01T00:00:00Z'),
                        version: newVersion,
                        targets: encodedFiles.collectEntries {
                            [
                                    it.key,
                                    new RemoteConfigResponse.Targets.ConfigTarget(
                                            hashes: [sha256: RemoteConfigResponse.sha256(it.value).toString(16).padLeft(64, '0')],
                                            length: it.value.size(),
                                            custom: new RemoteConfigResponse.Targets.ConfigTarget.ConfigTargetCustom(
                                                    version: newVersion
                                            )
                                    )
                            ]
                        }
                ),
        )

        setNextRCResponse(target, rcr)

        long start = System.currentTimeMillis()
        return { -> waitForRCVersion(target, newVersion,
                5_000 - (Math.max(0, System.currentTimeMillis() - start))) }
    }

    // The next version number for the new RC. Using the timestamp helpers troubleshooting
    private static long getNextRCVersion() {
        Instant.now().toEpochMilli()
    }

    void flushProfilingData() {
        if (!System.getProperty('USE_HELPER_RUST_COVERAGE')) {
            return
        }

        try {
            ExecResult res = execInContainer('/bin/bash', '-c',
                    '''
                    pid=$(pgrep -f '[d]atadog-ipc-helper' || true)
                    if [ -n "$pid" ]; then
                        echo "Sending SIGUSR1 to helper/sidecar process to flush coverage: $pid" >&2
                        kill -USR1 $pid
                        # Give it a moment to flush coverage
                        sleep 0.5
                    fi
                    ''')
            if (res.exitCode != 0) {
                log.warn("Failed to cleanup helper: ${res.stderr}")
            }
        } catch (Exception e) {
            log.warn("Exception during helper cleanup: ${e.message}")
        }
    }

    private void enableCoredumps() {
        if (!CHECK_CORE_DUMPS) {
            return
        }
        try {
            ExecResult res = execInContainer('cat', '/proc/sys/kernel/core_pattern')
            if (res.exitCode == 0) {
                savedCorePattern = res.stdout.trim()
            }
            execInContainer('sh', '-c',
                    'mkdir -p /tmp/cores && chmod 1777 /tmp/cores' +
                    ' && echo /tmp/cores/core.%e.%p.%t > /proc/sys/kernel/core_pattern')
        } catch (Exception e) {
            log.warn("Could not enable coredumps: {}", e.message)
        }
    }

    private List<String> detectCrashes() {
        if (!CHECK_CORE_DUMPS) {
            return []
        }
        List<String> crashes = []
        try {
            ExecResult res = execInContainer('find', '/tmp/cores', '-type', 'f')
            if (res.exitCode == 0 && res.stdout.trim()) {
                res.stdout.trim().readLines()*.trim().findAll { it }.each { String f ->
                    crashes << "Core dump: $f".toString()
                    log.error("Crash core dump found: {}", f)
                }
            }
        } catch (Exception e) {
            log.warn("Could not check for core dumps: {}", e.message)
        }
        crashes
    }

    void clearCoreFiles() {
        execInContainer('sh', '-c', 'rm -f /tmp/cores/core.*')
    }

    private void restoreCorePattern() {
        if (savedCorePattern != null) {
            try {
                execInContainer('sh', '-c',
                        "printf '%s' '${savedCorePattern}' > /proc/sys/kernel/core_pattern")
            } catch (Exception e) {
                log.warn("Could not restore core pattern: {}", e.message)
            }
        }
    }

    @Override
    void stop() {
        if (!isRunning()) {
            super.stop()
            return
        }

        flushProfilingData()
        copyLogs()
        List<String> crashes = detectCrashes()
        restoreCorePattern()
        mockDatadogAgent.drainTraces()
        super.stop()
        if (crashes) {
            throw new AssertionError(
                    ("Process crash(es) detected in container during test run (${crashes.size()} crash(es)):\n" +
                            crashes.join('\n')).toString())
        }
    }

    @Override
    void close() {
        stop()
    }

    private static final Random RAND = new Random()

    HttpClient getHttpClient() {
        httpClient
    }

    URI buildURI(String path) {
        URI.create("http://${host}:${firstMappedPort}$path")
    }

    HttpRequest.Builder buildReq(String path) {
        BigInteger traceId = new BigInteger(64, RAND)

        HttpRequest.newBuilder(buildURI(path))
                .header('x-datadog-trace-id', traceId.toString())
    }

    Trace traceFromRequest(String path,
                           @ClosureParams(value = FromAbstractTypeMethods,
                                   options = ['java.net.http.HttpResponse'])
                                   Closure<Void> doWithConn = null,
                           boolean ignoreOtherRequests = false) {
        HttpRequest req = buildReq(path).GET().build()
        traceFromRequest(req, HttpResponse.BodyHandlers.ofInputStream(), doWithConn, ignoreOtherRequests)
    }

    <T> Trace traceFromRequest(String path,
                               HttpResponse.BodyHandler<T> bodyHandler,
                               @ClosureParams(value = FromString,
                                       options = 'java.net.http.HttpResponse<T>')
                                       Closure<Void> doWithResp = null,
                               boolean ignoreOtherRequests = false) {
        HttpRequest req = buildReq(path).GET().build()
        traceFromRequest(req, bodyHandler, doWithResp, ignoreOtherRequests)
    }

    @CompileStatic(TypeCheckingMode.SKIP)
    <T> Trace traceFromRequest(HttpRequest req,
                               HttpResponse.BodyHandler<T> bodyHandler,
                               @ClosureParams(value = FromString,
                                       options = 'java.net.http.HttpResponse<T>')
                                       Closure<Void> doWithResp = null,
                               boolean ignoreOtherRequests = false) {

        String traceId = req.headers().map().get('x-datadog-trace-id').first()
        if (!traceId) {
            throw new IllegalArgumentException("use createReq to create the request")
        }

        log.info "New request to {} with trace id {}", req.uri(), traceId

        HttpResponse<Object> resp = httpClient.send(req, bodyHandler)
        Throwable savedThrowable
        try {
            if (doWithResp) {
                doWithResp.call(resp)
            }
        } catch (Throwable t) {
            // don't throw right now. Give an opportunity for a trace to be sent
            // so that this trace doesn't show up on the next test
            savedThrowable = t
        }

        if (resp.body() instanceof InputStream) {
            ((InputStream)resp.body()).close()
        }

        while (true) {
            Trace trace
            if (savedThrowable) {
                try {
                    nextCapturedTrace()
                } finally {
                    throw savedThrowable
                }
            } else {
                trace = nextCapturedTrace()
            }

            assert trace.size() >= 1
            BigInteger gottenTraceId = trace.traceId
            BigInteger expectedTraceId = new BigInteger(traceId, 10)
            if (gottenTraceId == expectedTraceId) {
                return trace
            }

            if (!ignoreOtherRequests) {
                if (gottenTraceId != expectedTraceId) {
                    throw new AssertionError("Mismatched trace id gotten after request to ${req.uri()}: " +
                            "expected ${expectedTraceId}, but got ${gottenTraceId}")
                }
            } else {
                log.info "Ignoring trace with id {}", gottenTraceId
            }
        }
    }

    private void processOptions(Map options) {
        String workVolume = options['workVolume']
        String baseTag = options['baseTag']
        String phpVersion = options['phpVersion']
        String phpVariant = options['phpVariant']

        if (!workVolume || !baseTag || !phpVersion || !phpVariant) {
            throw new RuntimeException('one of workVolume, baseTag, phpVersion, phpVariant is missing')
        }

        String imageRepo = System.getProperty('APPSEC_IMAGE_MIRROR') ?:
                "${System.getProperty('DOCKER_MIRROR') ?: 'docker.io'}/datadog/dd-appsec-php-ci"
        String tag = "$baseTag-$phpVersion-$phpVariant"
        String tagMappings = System.getProperty('TAG_MAPPINGS')
        if (tagMappings) {
            def binding = new Binding(ext: [:])
            def shell = new GroovyShell(binding)
            File scriptFile = new File(tagMappings)
            shell.evaluate(scriptFile)
            String sha = binding['ext']['tag_mappings'][tag]
            this.imageName = "$imageRepo@$sha"
         } else {
            this.imageName = "$imageRepo:$tag"
        }

        privilegedMode = true

        withCreateContainerCmdModifier { CreateContainerCmd cmd ->
            cmd.hostConfig.withUlimits([new Ulimit('core', -1L, -1L)] as Ulimit[])
        }

        String wwwValue = options.get('www', 'base') as String
        this.wwwDir = wwwValue.contains('/') ? wwwValue : "src/test/www/${wwwValue}"
        if (options['www_src']) {
            String wwwSrcValue = options['www_src'] as String
            this.wwwSrcDir = wwwSrcValue.contains('/') ? wwwSrcValue : "src/test/www/${wwwSrcValue}"
        }

        withFileSystemBind('../../..', '/project', BindMode.READ_ONLY)
        withFileSystemBind(wwwDir, '/test-resources', BindMode.READ_ONLY)
        if (this.wwwSrcDir) {
            withFileSystemBind(wwwSrcDir, '/test-resources-src', BindMode.READ_ONLY)
        }
        withFileSystemBind('src/test/waf/recommended.json',
                '/etc/recommended.json', BindMode.READ_ONLY)
        withFileSystemBind('src/test/resources/gdbinit', '/root/.gdbinit', BindMode.READ_ONLY)
        withFileSystemBind('src/test/bin/enable_extensions.sh',
                '/usr/local/bin/enable_extensions.sh', BindMode.READ_ONLY)
        String artifactVariant = phpVariant.replace('-musl', '')
        if (System.getProperty('SSI')) {
            def ssiTracerVol = System.getProperty('USE_CMAKE')
                ? "php-tracer-ssi-cmake-$phpVersion-$phpVariant"
                : "php-tracer-ssi-$phpVersion-$phpVariant"
            addVolumeMount(ssiTracerVol, '/tracer-ssi')
            addVolumeMount("php-loader-$phpVersion-$phpVariant", '/loader-ssi')
            if (System.getProperty('USE_HELPER_RUST_COVERAGE')) {
                String coverageDirectory = System.getProperty(
                        'HELPER_RUST_COVERAGE_DIRECTORY')
                if (!coverageDirectory) {
                    throw new IllegalStateException(
                            'HELPER_RUST_COVERAGE_DIRECTORY is not set')
                }
                withFileSystemBind(
                        coverageDirectory, '/helper-rust',
                        BindMode.READ_WRITE)
                // Only the sidecar runs helper-rust, but the SSI loader maps
                // the coverage-instrumented libdatadog_php.so into *every* PHP
                // process, and the profiling runtime in each of them writes
                // the whole 34M counter table out on exit. Those profiles
                // cover none of the reported sources, so send them nowhere:
                // the report is built from the helper's profile alone, and
                // ddappsec_helper_coverage_init() names that one itself, in
                // /helper-rust, rather than taking it from the environment.
                // Leaving this unset is not an option -- the runtime would
                // fall back to its default name and drop a default_*.profraw
                // per process into the cwd instead.
                withEnv 'LLVM_PROFILE_FILE', '/dev/null'
            }
            withEnv 'USE_SSI', '1'
            withEnv 'DD_LOADER_PACKAGE_PATH', '/tmp/dd-package'
            withCreateContainerCmdModifier { cmd ->
                cmd.hostConfig.withCapAdd(com.github.dockerjava.api.model.Capability.SYS_PTRACE)
            }
        } else {
            def tracerVol = System.getProperty('USE_CMAKE')
                ? "php-tracer-cmake-$phpVersion-$artifactVariant"
                : "php-tracer-$phpVersion-$artifactVariant"
            addVolumeMount(tracerVol, '/project/tmp')
        }
        withEnv 'RUST_BACKTRACE', '1'

        String fullWorkVolume = "php-workvol-$workVolume-$phpVersion-$phpVariant"

        ensureVolume(fullWorkVolume)
        addVolumeMount(fullWorkVolume, '/overlay')

        ensureVolume('php-composer-cache')
        addVolumeMount('php-composer-cache', '/root/.composer/cache')

        addVolumeMount('php-tracer-cargo-cache', '/root/.cargo/registry')

        File composerFile
        if (phpVersion in ['7.0', '7.1']) {
            composerFile = new File('build/composer-2.2.x.phar')
        } else {
            composerFile = new File('build/composer-2.8.6.phar')
        }
        withFileSystemBind(composerFile.absolutePath, '/usr/local/bin/composer', BindMode.READ_ONLY)

        this.logsDir = new File("build/test-logs/$workVolume-$phpVersion-$phpVariant")

        if (new File(this.wwwDir, 'run.sh').exists()) {
            noHttpWait()
            withCreateContainerCmdModifier { it.withEntrypoint('/bin/bash') }
            withCommand '-e', '-c', 'while [[ ! -f /var/www/run.sh ]]; do sleep 0.3; done; /var/www/run.sh'
        }

        ((SettableFuture)options['imageNameFuture']).set(this.imageName)
    }

    private void ensureVolume(String volumeName) {
        try {
            dockerClient.inspectVolumeCmd(volumeName).exec()
        } catch (NotFoundException e) {
            dockerClient.createVolumeCmd().withName(volumeName).exec()
        }
    }

    private void addVolumeMount(String volumeName, String mountPoint) {
        Consumer<CreateContainerCmd> volumeModifier = { CreateContainerCmd cmd ->
            Bind[] binds = cmd.hostConfig.binds
            Bind[] newBinds = new Bind[binds.length + 1]
            System.arraycopy(binds, 0, newBinds, 0, binds.length)
            newBinds[binds.length] = new Bind(volumeName, new Volume(mountPoint))
            cmd.hostConfig.withBinds(newBinds)
        }
        withCreateContainerCmdModifier(volumeModifier)
    }

    private void overlayWww() {
        ExecResult res = execInContainer('mkdir', '-p', '/var/www', '/overlay/www_upperdir', '/overlay/www_workdir')
        if (res.exitCode != 0) {
            throw new RuntimeException('failed creating directories: ' + res.stderr)
        }

        String lowerdir = '/test-resources'
        if (this.wwwSrcDir) {
            lowerdir += ':/test-resources-src'
        }

        res = execInContainer('mount', '-t', 'overlay', '-o',
                "lowerdir=$lowerdir,upperdir=/overlay/www_upperdir,workdir=/overlay/www_workdir",
                'overlay', '/var/www')
        if (res.exitCode != 0) {
            throw new RuntimeException('failed mounting overlay: ' + res.stderr)
        }
    }

    private void runInitialize() {
        execInContainerWithOutput('/bin/bash', '-c', '''
            if [[ -f /var/www/docker-init.sh ]]; then
                /var/www/docker-init.sh
            fi
        ''')
    }

    private SELF noHttpWait() {
        // starting the http server. Instead, there is a run.sh file.
        // Because run.sh can only be run after the container is deemed
        // ready, we need to not wait for http.
        // This means http liveliness should be checked in beforeAll()
        setWaitStrategy(new WaitStrategy() {
            @Override
            void waitUntilReady(WaitStrategyTarget waitStrategyTarget) {
                // we're good. Allow run.sh to run
            }

            @Override
            WaitStrategy withStartupTimeout(Duration startupTimeout) {
                this
            }
        })
        (SELF) this
    }


    private void execInContainerWithOutput(String... cmd) {
        ExecCreateCmdResponse exec = dockerClient.execCreateCmd(containerId)
                .withAttachStdout(true).withAttachStderr(true).withCmd(cmd).exec()

        try (FrameConsumerResultCallback callback = new FrameConsumerResultCallback()) {
            callback.addConsumer(OutputFrame.OutputType.STDOUT, logConsumer)
            callback.addConsumer(OutputFrame.OutputType.STDERR, logConsumer)

            dockerClient.execStartCmd(exec.id).exec(callback).awaitCompletion()
        }

        Long exitCode = dockerClient.inspectExecCmd(exec.id).exec().exitCodeLong

        if (exitCode != 0) {
            throw new RuntimeException("Failed to execute command ${cmd.join(' ')}")
        }
    }

    private void copyLogs() {
        ExecResult res = execInContainer('find', '/tmp/logs', '-type', 'f')
        if (res.exitCode != 0) {
            log.error("Could not find logs to copy: $res.stderr")
            return
        }

        logsDir.mkdirs()

        res.stdout.eachLine {
            it = it.trim()
            if (it) {
                copyFileFromContainer(it, new File(logsDir, new File(it).name).absolutePath)
            }
        }

        if (CHECK_CORE_DUMPS) {
            ExecResult coresRes = execInContainer('find', '/tmp/cores', '-type', 'f')
            if (coresRes.exitCode == 0) {
                coresRes.stdout.eachLine {
                    it = it.trim()
                    if (it) {
                        log.info("Copying core dump: {}", it)
                        copyFileFromContainer(it, new File(logsDir, new File(it).name).absolutePath)
                    }
                }
            }
        }
    }
}
