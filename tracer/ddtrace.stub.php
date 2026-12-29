<?php

/** @generate-class-entries */

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

namespace DDTrace {
    /**
     * @var int
     * @cvalue DD_TRACE_DBM_PROPAGATION_DISABLED
     */
    const DBM_PROPAGATION_DISABLED = UNKNOWN;

    /**
     * @var int
     * @cvalue DD_TRACE_DBM_PROPAGATION_SERVICE
     */
    const DBM_PROPAGATION_SERVICE = UNKNOWN;

    /**
     * @var int
     * @cvalue DD_TRACE_DBM_PROPAGATION_FULL
     */
    const DBM_PROPAGATION_FULL = UNKNOWN;

    /**
     * @var int
     * @cvalue DD_TRACE_DBM_PROPAGATION_DYNAMIC_SERVICE
     */
    const DBM_PROPAGATION_DYNAMIC_SERVICE = UNKNOWN;

    /**
     * @var int
     * @cvalue DDTRACE_FFE_TYPE_STRING
     */
    const FFE_STRING = UNKNOWN;

    /**
     * @var int
     * @cvalue DDTRACE_FFE_TYPE_INT
     */
    const FFE_INT = UNKNOWN;

    /**
     * @var int
     * @cvalue DDTRACE_FFE_TYPE_FLOAT
     */
    const FFE_FLOAT = UNKNOWN;

    /**
     * @var int
     * @cvalue DDTRACE_FFE_TYPE_BOOL
     */
    const FFE_BOOL = UNKNOWN;

    /**
     * @var int
     * @cvalue DDTRACE_FFE_TYPE_OBJECT
     */
    const FFE_OBJECT = UNKNOWN;

    final class FfeResult {
        public ?string $valueJson = null;
        public ?string $variant = null;
        public ?string $allocationKey = null;
        public int $reason = 0;
        public int $errorCode = 0;
        public bool $doLog = false;
        public bool $observeFullEvaluationData = false;
        public ?int $serialId = null;
        /** @var array<int, array{key: string, value: string|float|bool, destinations: string[]}> */
        public array $features = [];
        public array $dependencyEvaluations = [];
        public array $providerState = [];
        public array $exposureCandidates = [];
        public ?string $errorMessage = null;
        public ?bool $hasConfig = null;
        public ?int $configVersion = null;
    }

    class SpanEvent {
        /**
         * SpanEvent constructor.
         *
         * @param string $name The event name.
         * @param int|null $timestamp The event start time in nanoseconds, if not provided set the current Unix timestamp.
         * @param array $attributes Optional attributes for the event.
         */
        public function __construct(string $name, array $attributes = [], ?int $timestamp = null) {}

        /**
         * @var string The event name
         */
        public string $name;

        /**
         * @var array $attributes Event attributes, keeping their type: bool, int, float, string, or nested arrays
         * and objects. Null values are skipped.
         */
        public array $attributes;

        /**
         * @var int The event start time in nanoseconds, if not provided set the current Unix timestamp
         */
        public int $timestamp;
    }

    class ExceptionSpanEvent extends SpanEvent {
        /**
         * ExceptionSpanEvent constructor.
         *
         * @param \Throwable $exception exception to record.
         * @param array $attributes Optional attributes for the event.
         */
        public function __construct(\Throwable $exception, array $attributes = []) {}

        /**
         * @var \Throwable
         */
        public \Throwable $exception;
    }

    class SpanLink {
        /**
         * @var string $traceId A 32-character, lower-case hexadecimal encoded string of the linked trace ID. This field
         * shouldn't be directly assigned an id from SpanData. Use the SpanData::getLink() method instead.
         */
        public string $traceId;

        /**
         * @var string $spanId A 16-character, lower-case hexadecimal encoded string of the linked span ID. This field
         * shouldn't be directly assigned an id from SpanData. Use the SpanData::getLink() method instead.
         */
        public string $spanId;

        /**
         * @var string $traceState
         */
        public string $traceState;

        /**
         * @var array $attributes Link attributes, keeping their type: bool, int, float, string, or nested arrays
         * and objects. Null values are skipped.
         */
        public array $attributes;

        /**
         * Consumes distributed tracing headers, from which a span link will be constructed.
         *
         * @param array|callable(string):mixed $headersOrCallback Either an array with a lowercase header to value mapping,
         * or a callback, which given a header name for distributed tracing, returns the value it should be updated to.
         */
        public static function fromHeaders(array|callable $headersOrCallback): SpanLink {}
    }

    class GitMetadata {
        /**
         * @var string The commit sha of the git repository
         */
        public string $commitSha = "";

        /**
         * @var string The repository URL of the git repository
         */
        public string $repositoryUrl = "";
    }

    class SpanKind {
        /**
         * @var int
         * @cvalue DDTRACE_SPAN_KIND_UNSPECIFIED
         */
        const UNSPECIFIED = UNKNOWN;
        /**
         * @var int
         * @cvalue DDTRACE_SPAN_KIND_INTERNAL
         */
        const INTERNAL = UNKNOWN;
        /**
         * @var int
         * @cvalue DDTRACE_SPAN_KIND_SERVER
         */
        const SERVER = UNKNOWN;
        /**
         * @var int
         * @cvalue DDTRACE_SPAN_KIND_CLIENT
         */
        const CLIENT = UNKNOWN;
        /**
         * @var int
         * @cvalue DDTRACE_SPAN_KIND_PRODUCER
         */
        const PRODUCER = UNKNOWN;
        /**
         * @var int
         * @cvalue DDTRACE_SPAN_KIND_CONSUMER
         */
        const CONSUMER = UNKNOWN;
    }

    class SpanData {
        /**
         * @var string|null The span name
         */
        public string|null $name = "";

        /**
         * @var string|null The resource you are tracing
         */
        public string|null $resource = "";

        /**
         * @var string|null The service you are tracing. Defaults to active service at the time of span creation (i.e.,
         * the parent span), or datadog.service initialization settings if no parent exists
         */
        public string|null $service = "";

        /**
         * @var array Ignored: its contents are not sent.
         * @deprecated Has no effect. Use $attributes, which keep nested arrays as they are.
         */
        public array $meta_struct = [];

        /**
         * @var string|null The type of request which can be set to: web, db, cache, or custom (Optional). Inherited
         * from parent.
         */
        public string|null $type = "";

        /**
         * @var SpanTagsView $meta A live view onto the non-numeric entries of $attributes; writes store strings.
         * Cast to array for a snapshot or to use array functions. Assigning an array replaces the entries.
         * Writing service.name, resource.name, operation.name, span.type, env, version, component, span.kind or
         * error.ignored sets the matching property instead, and reading them returns that property.
         * @deprecated Use $attributes. Setting meta['error.ignored'] is deprecated too: use $ignoreError.
         */
        public $meta = [];

        /**
         * @var SpanTagsView $metrics A live view onto the numeric entries of $attributes; writes store floats.
         * Cast to array for a snapshot or to use array functions. Assigning an array replaces the entries.
         * @deprecated Use $attributes.
         */
        public $metrics = [];

        /**
         * @var \Throwable|null $exception An exception generated during the execution of the original function, if any.
         */
        public \Throwable|null $exception = null;

        /**
         * @var string The unique identifier of the span
         */
        public readonly string $id;

        /**
         * @var SpanLink[] $spanLinks An array of span links
         */
        public array $links = [];

        /**
         * @var SpanEvent[] $spanEvents An array of span events
         */
        public array $events = [];

        /**
         * @var string[] $peerServiceSources A sorted list of tag names used to set the `peer.service` tag. If a tag
         * name is added to this field and the tag exists on the span at serialization time, then the value of the tag
         * will be used to set the value of the `peer.service` tag.
         */
        public array $peerServiceSources = [];

        /**
         * @var SpanData|null The parent span, or 'null' if there is none
         */
        public readonly SpanData|null $parent;

        /**
         * @var SpanStack The span's stack trace
         */
        public readonly SpanStack $stack;

        /**
         * @var \Closure(self $span)[] $handler Defines handlers which will be invoked in reverse order when this span
         * is closed.
         * These handlers will not be called when the span is dropped.
         * This array is cleared upon span drop or close.
         * The passed $span parameter is this instance.
         */
        public array $onClose = [];

        /**
         * @return int Get the current span duration, in nanoseconds
         */
        public function getDuration(): int {}

        /**
         * @return int Get the start time of the span, in nanoseconds
         */
        public function getStartTime(): int {}

        /**
         * @return SpanLink Get a pre-populated SpanLink object with the current span's trace and span IDs
         */
        public function getLink(): SpanLink {}

        /**
         * @return string Returns the span id as zero-padded 16 character hexadecimal string.
         */
        public function hexId(): string {}

        /**
         * @var array In OpenTelemetry, Baggage is contextual information that resides next to context.
         * Baggage is a key-value store, which means it lets you propagate any data you like alongside context regardless of trace ids existence.
         */
        public array $baggage = [];

        /**
         * @var string The environment you are tracing. Defaults to active environment at the time of span creation
         * (i.e., the parent span), or datadog.env initialization settings if no parent exists
         */
        public string $env = "";

        /**
         * @var string The version of the application you are tracing. Defaults to active version at the time of
         * span creation (i.e., the parent span), or datadog.version initialization settings if no parent exists
         */
        public string $version = "";

        /**
         * @var string The integration that created the span
         */
        public string $component = "";

        /**
         * @var int The span kind, a \DDTrace\SpanKind constant
         */
        public int $spanKind = 0;

        /**
         * @var array $attributes Span attributes, keeping their type: bool, int, float, string, or nested arrays
         * and objects. Null values are skipped.
         */
        public array $attributes = [];

        /**
         * @var bool $ignoreError Set to true to not report this span as an error, even if it has an exception or
         * error tags.
         */
        public bool $ignoreError = false;
    }

    class InferredSpanData extends SpanData {}

    class RootSpanData extends SpanData {
        /**
         * @var string The origin site of the trace. Propagated through distributed tracing by default.
         */
        public string $origin;

        /**
         * @var array A hashset of keys which are propagated from meta, if present.
         */
        public array $propagatedTags = [];

        /**
         * @var int The currently active sampling priority.
         */
        public int $samplingPriority = \DD_TRACE_PRIORITY_SAMPLING_UNKNOWN;

        /**
         * @var int The unmodified sampling priority as inherited directly through distributed tracing.
         */
        public int $propagatedSamplingPriority;

        /**
         * @var string The original tracestate minus datadog specific tags, as it will be propagated to upstream
         * distributed tracing targets.
         */
        public string $tracestate;

        /**
         * @var array A list of datadog specific tags, which will be propagated to upstream distributed tracing
         * targets as part of the tracestate. Some known keys are not included here, but directly extracted, e.g. origin.
         */
        public array $tracestateTags = [];

        /**
         * @var string The unique identifier of the parent span as a decimal number.
         * Assignment of an invalid id will unset the parent id.
         * This variable cannot be accessed by reference.
         */
        public string $parentId;

        /**
         * @var string The unique identifier for the trace id, as a zero-padded 32 character hexadecimal string.
         * Assignment of an invalid id will reset the trace id to the default trace id.
         * This variable cannot be accessed by reference.
         */
        public string $traceId = "";

        /**
         * @var GitMetadata|null The git metadata of the span
         */
        public GitMetadata|null $gitMetadata = null;

        public InferredSpanData|null $inferredSpan = null;
    }

    /**
     * The SpanStack class allows context transfer between spans.
     *
     * When a new span is created, it will always be on the top the of active stack, becoming the new active span. This
     * new span's stack property is assigned the stack of the previous active span (or a primary stack is initialized in
     * the case of a root span). The parent of a SpanStack is the active stack at the time of the creation of the new
     * stack.
     *
     * Each SpanStack has only one active span at a time, and can be manipulated using the 'create_stack' and
     * 'switch_stack' functions. 'create_stack' creates a new SpanStack whose parent is the currently active stack,
     * while 'switch_stack' switches the active span.
     */
    class SpanStack {
        /**
         * @var SpanStack|null The parent stack, or 'null' if there is none
         */
        public readonly SpanStack|null $parent;

        /**
         * @var SpanData|null The active span
         */
        public SpanData|null $active = null;

        /**
         * @var \Closure(SpanData $span):(false|null)[] The observers to be called when a span on top of this span stack is started.
         * This property is inherited when child span stacks are created.
         * The handler can remove itself (globally) from further invocation by returning false.
         * Maintained as an array of references (promoted to reference on nested create_stack) to ensure propagation of
         * removal.
         */
        public array $spanCreationObservers = [];
    }

    interface Integration {
        // Possible statuses for the concrete:
        /**
         * It has not been loaded yet
         *
         * @cvalue DD_TRACE_INTEGRATION_NOT_LOADED
         * @var int
         */
        const NOT_LOADED = UNKNOWN;
        /**
         * It has been loaded, no more work required
         *
         * @cvalue DD_TRACE_INTEGRATION_LOADED
         * @var int
         */
        const LOADED = UNKNOWN;
        /**
         * Prerequisites are not matched and won't be matched in the future.
         *
         * @cvalue DD_TRACE_INTEGRATION_NOT_AVAILABLE
         * @var int
         */
        const NOT_AVAILABLE = UNKNOWN;

        /** Load the integration */
        public static function init(): int;
    }

    // phpcs:disable Generic.Files.LineLength.TooLong

    /**
     * Instrument (trace) a specific method call. This function automatically handle the following tasks:
     * - Open a span before the code executes
     * - Set any errors from the instrumented call on the span
     * - Close the span when the instrumented call is done.
     *
     * Additional tags are set on the span from the closure (called a tracing closure).
     *
     * @param string $className The name of the class that contains the method.
     * @param string $methodName The name of the method to instrument.
     * @param null|\Closure(SpanData $span, array $args, mixed $retval, \Throwable|null $exception):void|array{prehook?: \Closure, posthook?: \Closure, instrument_when_limited?: int, recurse?: bool} $tracingClosureOrConfigArray
     * The tracing closure is a function that adds extra tags to the span after the
     * instrumented call is executed. It accepts four parameters, namely, an instance of 'DDTrace\SpanData', an array of
     * arguments from the instrumented call, the return value of the instrumented call, and an instance of the exception
     * that was thrown in the instrumented call (if any), or 'null' if no exception was thrown.
     *
     * Alternatively, an associative configuration array can be given whose recognized keys are:
     * - 'prehook': a closure to be run prior to the method call
     * - 'posthook': a closure to be run after the method was executed
     * - 'instrument_when_limited': set to 1 shall the method be traced in limited mode (e.g., when span limit
     * exceeded)
     * - 'recurse': a boolean to state whether should recursive calls be traced as well
     *
     * Note that this closure will be bound to the object (or scope if static) of the target method.
     * @return bool 'true' if the call was successfully instrumented, else 'false'
     */
    function trace_method(
        string $className,
        string $methodName,
        null|\Closure|array $tracingClosureOrConfigArray
    ): bool {}

    /**
     * Instrument (trace) a specific function call. This function automatically handle the following tasks:
     * - Open a span before the code executes
     * - Set any errors from the instrumented call on the span
     * - Close the span when the instrumented call is done.
     *
     * Additional tags are set on the span from the closure (called a tracing closure).
     *
     * @param string $functionName The name of the function to trace.
     * @param null|\Closure(SpanData $span, array $args, mixed $retval, \Throwable|null $exception):void|array{prehook?: \Closure, posthook?: \Closure, instrument_when_limited?: int, recurse?: bool} $tracingClosureOrConfigArray
     * The tracing closure is a function that adds extra tags to the span after the
     * instrumented call is executed. It accepts four parameters, namely, an instance of 'DDTrace\SpanData' that writes
     * to the span properties, an array of arguments from the instrumented call, the return value of the instrumented
     * call, and an instance of the exception that was thrown in the instrumented call (if any), or 'null' if no
     * exception was thrown.
     *
     * Alternatively, an associative configuration array can be given whose recognized keys are:
     * - 'prehook': a closure to be run prior to the function call
     * - 'posthook': a closure to be run after the function was executed
     * - 'instrument_when_limited': set to 1 shall the function be traced in limited mode (e.g., when span limit
     * exceeded)
     * - 'recurse': a boolean to state whether should recursive calls be traced as well
     * @return bool 'true' if the call was successfully instrumented, else 'false'
     */
    function trace_function(string $functionName, \Closure|array|null $tracingClosureOrConfigArray): bool {}

    /**
     * This function allows to define pre- and post-hooks that will be executed before and after the function is called.
     *
     * @param string $functionName The name of the function to be instrumented.
     * @param \Closure(array $args, mixed $retval, \Throwable|null $exception):void|null|array{prehook?: \Closure, posthook?: \Closure, instrument_when_limited?: int, recurse?: bool} $prehookOrConfigArray
     * A pre-hook function that will be called before the instrumented function is
     * executed. This can be useful for things like asserting the function is passed the  correct arguments.
     *
     * Alternatively, an associative configuration array can be given whose recognized keys are:
     * - 'prehook': a closure to be run prior to the function call
     * - 'posthook': a closure to be run after the function was executed
     * - 'instrument_when_limited': set to 1 shall the function be traced in limited mode (e.g., when span limit
     * exceeded)
     * - 'recurse': a boolean to state whether should recursive calls be traced as well
     * @param \Closure(array $args, mixed $retval, \Throwable|null $exception):void|null $posthook A post-hook function that will be called after
     * the instrumented function is executed. This can be useful for things like formatting output data or logging the
     * results of the function call.
     *
     * Note that the $posthook argument shouldn't be given when calling hook_function if a configuration array has been
     * passed.
     * @return bool 'false' if the hook could not be successfully installed, else 'true'
     */
    function hook_function(
        string $functionName,
        \Closure|array|null $prehookOrConfigArray = null,
        ?\Closure $posthook = null
    ): bool {}

    /**
     * This function allows to define pre- and post-hooks that will be executed before and after the method is called.
     *
     * @param string $className The name of the class that contains the method.
     * @param string $methodName The name of the method to instrument.
     * @param \Closure(object $object, string $scope, array $args):void|null|array{prehook?: \Closure, posthook?: \Closure, instrument_when_limited?: int, recurse?: bool} $prehookOrConfigArray
     * A pre-hook function that will be called before the instrumented
     * method is executed. This can be useful for things like asserting the method is passed the correct arguments.
     *
     * Alternatively, an associative configuration array can be given whose recognized keys are:
     * - 'prehook': a closure to be run prior to the function call
     * - 'posthook': a closure to be run after the function was executed
     * - 'instrument_when_limited': set to 1 shall the function be traced in limited mode (e.g., when span limit
     * exceeded)
     * - 'recurse': a boolean to state whether should recursive calls be traced as well
     * @param \Closure(object $object, string $scope, array $args, mixed $retval, \Throwable|null $exception):void|null $posthook A post-hook function that will be called after
     * the instrumented method is executed. This can be useful for things like formatting output data or logging the
     * results of the method call.
     *
     * Note that the $posthook argument shouldn't be given when calling hook_function if a configuration array has been
     * passed.
     * @return bool 'false' when no hook is passed, else 'true'
     */
    function hook_method(
        string $className,
        string $methodName,
        \Closure|array|null $prehookOrConfigArray = null,
        ?\Closure $posthook = null
    ): bool {}

    // phpcs:enable Generic.Files.LineLength.TooLong

    /**
     * Add a tag to be automatically applied to every span that is created, if tracing is enabled.
     *
     * @param string $key Tag key
     * @param string $value Tag Value
     */
    function add_global_tag(string $key, string $value): void {}

    /**
     * Add a tag to be propagated along distributed traces' information. It also adds the tag to the local root span.
     *
     * @param string $key Tag key
     * @param string $value Tag value
     */
    function add_distributed_tag(string $key, string $value): void {}

    /**
     * Add user information to monitor authenticated requests in the application.
     *
     * @param string $userId Unique identifier of the user (usr.id)
     * @param array $metadata User monitoring tags (usr.<TAG_NAME>) applied to the 'meta' section of the root span
     * @param bool|null $propagate If set to 'true', user's information will be propagated in distributed traces
     */
    function set_user(string $userId, array $metadata = [], bool|null $propagate = null): void {}

    /**
     * Get a value from the process-lifetime routing cache, used by the
     * integrations to cache normalized routes.
     *
     * @internal
     * @param string $key The cache key
     * @return string|false The cached value, or 'false' when the key is not cached
     */
    function routing_cache_get(string $key): string|false {}

    /**
     * Store a value in the process-lifetime routing cache. Once the cache is
     * full, inserting a new key evicts the oldest one.
     *
     * @internal
     * @param string $key The cache key
     * @param string $value The value to cache
     */
    function routing_cache_set(string $key, string $value): void {}

    /**
     * Get a normalized route from the process-shared cache. The cache is
     * backed by shm_generational_cache and shared across FPM pool workers
     * (and ZTS threads) of the same master, so a value set in one worker is
     * visible to the others.
     *
     * @internal
     * @param string $key The cache key
     * @return string|false The cached value, or 'false' when the key is not cached
     */
    function normalized_route_cache_get(string $key): string|false {}

    /**
     * Store a normalized route in the process-shared cache. Over capacity,
     * the approximate-LRU generational policy of shm_generational_cache
     * drops the oldest generation; there is no per-entry FIFO guarantee.
     *
     * @internal
     * @param string $key The cache key
     * @param string $value The value to cache
     */
    function normalized_route_cache_set(string $key, string $value): void {}

    /**
     * Close child spans of a parent span if a non-internal span is given,
     * else if 'null' is given, close active, non-internal spans
     *
     * @param SpanData|null $span The parent span
     * @return false|int 'false' if spans couldn't be closed, else the number of span closed
     */
    function close_spans_until(?SpanData $span): false|int {}

    /**
     * Get the active span
     *
     * @return SpanData|null 'null' if tracing isn't enabled or there isn't any active span, else the active span
     */
    function active_span(): null|SpanData {}

    /**
     * Get the root span
     *
     * @return SpanData|null 'null' if tracing isn't enabled or if the active stack doesn't have a root span,
     * else the root span of the active stack
     */
    function root_span(): null|RootSpanData {}

    /**
     * Start a new custom user-span on the top of the stack. If no active span exists, the new created span will be a
     * root span, on its own new span stack (i.e., it is equivalent to 'start_trace_span'). In that case, distributed
     * tracing information will be applied if available.
     *
     * @param float $startTime Start time of the span in seconds.
     * @return SpanData|false The newly started span, or 'false' if a wrong parameter was given.
     */
    function start_span(float $startTime = 0): SpanData|false {}

    /**
     * Close the currently active user-span on the top of the stack
     *
     * @param float $finishTime Finish time in seconds. Defaults to now if zero.
     * @return false|null 'false' if unexpected parameters were given, else 'null'
     */
    function close_span(float $finishTime = 0): false|null {}

    /**
     * Update the duration of an already closed span
     *
     * Note that this API won't cause an update of a closed span if it's already sent. Its usage, particularly on
     * root spans with datadog.trace.auto_flush_enabled may not yield the expected results.
     *
     * @param SpanData $span The span to update.
     * @param float $finishTime Finish time in seconds. Defaults to now if zero.
     * @return false|null 'false' if unexpected parameters were given, else 'null'
     */
    function update_span_duration(SpanData $span, float $finishTime = 0): false|null {}

    /**
     * Start a new trace
     *
     * More precisely, a new root span stack will be created and switched on to, and a new span started.
     *
     * @param float $startTime Start time of the span in seconds.
     * @return RootSpanData The newly created root span
     */
    function start_trace_span(float $startTime = 0): RootSpanData {}


    /**
     * Attempts to drop a span without breaking the trace.
     * No metrics will be collected for that span, if successfully dropped.
     * This means, the span is not dropped if any of the following were true before calling this function:
     *  - the span has a non-dropped child span
     *  - generate_distributed_tracing_headers() was called while this span was active
     *  - a span link to this span was generated
     * @return bool Whether the span was successfully dropped.
     */
    function try_drop_span(SpanData $span): bool {}

    /**
     * Get the active stack
     *
     * @return SpanStack|null A copy of the active stack, or 'null' if the tracer is disabled. Won't happen
     * under normal operation.
     */
    function active_stack(): SpanStack|null {}

    /**
     * Initialize a new span stack and switch to it. If tracing isn't enabled, a root span stack will be created.
     *
     * @return SpanStack The newly created span stack
     */
    function create_stack(): SpanStack {}

    /**
     * Switch back to a specific stack (even if there is no active span on that stack), or to the parent of the active
     * stack if no stack is given.
     *
     * @param SpanData|SpanStack|null $newStack Stack to switch to. If 'null' is given, switches to the parent of the
     * active stack. If a SpanData object is given, it will switch to the stack of the latter.
     * @return null|false|SpanStack The newly active stack, or 'null' if the tracer is disabled (Won't happen under
     * normal operation), or 'false' if unexpected parameters were given.
     */
    function switch_stack(SpanData|SpanStack|null $newStack = null): null|false|SpanStack {}

    /**
     * Set the priority sampling level
     *
     * @param int $priority The priority level to be set to.
     * @param bool|null $global If set to 'true' and if there is no active stack (or the active stack doesn't have a
     * root span), then the default priority sampling will be set to the provided priority level. Otherwise, the root's
     * priority sampling level will be updated with the new value.
     */
    function set_priority_sampling(int $priority, bool $global = false): void {}

    /**
     * Get the priority sampling level
     *
     * @param bool|null $global If set to 'true' and if there is no active stack (or the active stack doesn't have a
     * root span), then the default priority sampling will be returned, else it will be fetched from the root.
     * @return int|null The priority sampling level, or 'null' if an unexpected parameter was given.
     */
    function get_priority_sampling(bool $global = false): int|null {}

    /**
     * Sanitize an exception
     *
     * @param \Throwable $exception
     * @param int $skipFrames The number of frames to be dropped from the start. E.g. to hide the fact that we're
     * in a hook function.
     * @return string
     */
    function get_sanitized_exception_trace(\Throwable $exception, int $skipFrames = 0): string {}

    /**
     * Collects code origin tags for the current active span given the current stack. It is advised to set attributes
     * like meta[span.kind] and type before calling this function as it makes use of them. Has no effect without active
     * span
     *
     * @param int $skipFrames The number of frames to be dropped from the start. E.g. to hide the fact that we're
     * in a hook function.
     */
    function collect_code_origins(int $skipFrames = 0): void {}

    /**
     * Update datadog headers for distributed tracing for new spans. Also applies this information to the current trace,
     * if there is one, as well as the future ones if it isn't overwritten
     *
     * @param null|array|callable(string):mixed $headersOrCallback Either an array with a lowercase header to value mapping,
     * or a callback, which given a header name for distributed tracing, returns the value it should be updated to. If null,
     * this reads the headers directly from the $_SERVER superglobal.
     */
    function consume_distributed_tracing_headers(null|array|callable $headersOrCallback): void {}

    /**
     * Get information on the key-value pairs of the datadog headers for distributed tracing
     *
     * @param null|string[] $inject The types of sampling headers which shall be generated, equivalent to what
     * DD_TRACE_PROPAGATION_STYLE_INJECT supports. Defaults to DD_TRACE_PROPAGATION_STYLE_INJECT if null.
     *
     * @return array{x-datadog-sampling-priority: string,
     *               x-datadog-origin: string,
     *               x-datadog-trace-id: string,
     *               x-datadog-parent-id: string,
     *               traceparent: string,
     *               tracestate: string
     *          }
     */
    function generate_distributed_tracing_headers(array|null $inject = null): array {}

    /**
     * Searches parent frames to see whether it's currently within a catch block and returns that exception.
     *
     * @return \Throwable|null The active exception if there is one, else 'null'.
     */
    function find_active_exception(): \Throwable|null {}

    /**
     * Retrieve IPs from the given array if valid headers are found, and return them in
     * a metadata formatting
     *
     * @param string[] $headers
     * @return array
     */
    function extract_ip_from_headers(array $headers): array {}

    /**
     * Get startup information in JSON format
     *
     * @return string Startup information
     */
    function startup_logs(): string {}

    /**
     * Return the id of the current trace
     *
     * @deprecated Use \DDTrace\root_span()->traceId (hexadecimal) or \DDTrace\logs_correlation_trace_id() instead.
     * @return string The id of the current trace
     */
    function trace_id(): string {}

    /**
     * Formatted trace id to be used for logs correlation.
     *
     * This function handles 128-bit trace ids and 64-bit trace ids. More specifically, if
     * DD_TRACE_128_BIT_TRACEID_LOGGING_ENABLED is set to true and the current trace id is 128-bit, then the trace id
     * will be returned as a 32-character hexadecimal string. Otherwise, the trace id will be returned as the
     * decimal representation of the 64-bit trace id.
     *
     * @return string The formatted id of the current trace
     */
    function logs_correlation_trace_id(): string {}

    /**
     * Get information on the current context
     *
     * @deprecated Use the \DDTrace\root_span() properties or \DDTrace\generate_distributed_tracing_headers() instead.
     * @return array{trace_id: string, span_id: string, version: string, env: string}
     */
    function current_context(): array {}

    /**
     * Apply the distributed tracing information on the current and future spans. That API can be called if there is no
     * other currently active span.
     *
     * The distributed tracing context can be reset by calling 'set_distributed_tracing_context("0", "0")'
     *
     * @param string $traceId The unique integer (128-bit unsigned) ID of the trace containing this span
     * @param string $parentId The span integer ID of the parent span
     * @param string|null $origin The distributed tracing origin
     * @param array|string|null $propagated_tags If provided, propagated tags from the root span will be cleared and
     * replaced by the given tags and applied to existing spans
     * @return bool 'true' if the distributed tracing context was properly set, else 'false' if an error occurred
     */
    function set_distributed_tracing_context(
        string $traceId,
        string $parentId,
        ?string $origin = null,
        array|string|null $propagated_tags = null
    ): bool {}

    /**
     * Closes all spans and force-send finished traces to the agent
     */
    function flush(): void {}

    /**
     * Returns the array to be populated with spans for each request during the next curl_multi_exec() call.
     * That array will be dropped internally after the curl_multi_exec() call completed.
     *
     * @return list{\CurlHandle, SpanData}[] $array An array which will be populated with curl handles and spans.
     */
    function &curl_multi_exec_get_request_spans(): array {}

    /**
     * Update a DogStatsD counter
     *
     * @param string $metric The metric name
     * @param int $value The metric value
     * @param array $tags A list of tags associated to the metric
     */
    function dogstatsd_count(string $metric, int $value, array $tags = []): void {}

    /**
     * Update a DogStatsD distribution
     *
     * @param string $metric The metric name
     * @param float $value The metric value
     * @param array $tags A list of tags associated to the metric
     */
    function dogstatsd_distribution(string $metric, float $value, array $tags = []): void {}

    /**
     * Update a DogStatsD gauge
     *
     * @param string $metric The metric name
     * @param float $value The metric value
     * @param array $tags A list of tags associated to the metric
     */
    function dogstatsd_gauge(string $metric, float $value, array $tags = []): void {}

    /**
     * Update a DogStatsD histogram
     *
     * @param string $metric The metric name
     * @param float $value The metric value
     * @param array $tags A list of tags associated to the metric
     */
    function dogstatsd_histogram(string $metric, float $value, array $tags = []): void {}

    /**
     * Update a DogStatsD set
     *
     * @param string $metric The metric name
     * @param int $value The metric value
     * @param array $tags A list of tags associated to the metric
     */
    function dogstatsd_set(string $metric, int $value, array $tags = []): void {}

    /**
     * Store data tied to a resource. Behaves like a weakmap, i.e. data is freed when the associated resource is freed.
     *
     * @param resource $resource Some resource
     * @param string $key An arbitrary string key to uniquely match
     * @param mixed $value The data to be stored
     */
    function resource_weak_store(mixed $resource, string $key, mixed $value): void {}

    /**
     * Get data tied to the resource.
     *
     * @param resource $resource Some resource
     * @param string $key An arbitrary string key to uniquely match
     * @return mixed|null The stored value, or null if missing.
     */
    function resource_weak_get(mixed $resource, string $key): mixed {}

    /**
     * Check if endpoints are already collected
     *
     * @return bool
     */
    function are_endpoints_collected(): bool {}

    /**
     * Add an endpoint
     *
     * @param string $path The path of the endpoint
     * @param string $operation_name The operation name of the endpoint
     * @param string $resource_name The resource name of the endpoint
     * @param string $method The method of the endpoint
     */
    function add_endpoint(string $path, string $operation_name, string $resource_name, string $method): bool {}

    /**
     * Flush all buffered endpoints to the sidecar immediately.
     * Call this once after batching all add_endpoint() calls.
     */
    function flush_endpoints(): void {}

    /**
     * Evaluate a feature flag using the stored UFC configuration.
     *
     * @param string $flagKey The flag key to evaluate.
     * @param int $expectedType One of the DDTrace\FFE_* constants.
     * @param string|null $targetingKey The targeting key for evaluation context.
     * @param array $attributes Flat key-value map of evaluation context attributes (string keys, primitive values).
     * @param bool $recordMetric Record the requested flag's native metric. Reached prerequisites always record metrics when DD_METRICS_OTEL_ENABLED is enabled.
     * @param bool $recordExposure Process the requested flag's exposure and, unless deferred, its eligible prerequisite exposures.
     * @param bool $deferExposures Collect eligible prerequisite exposures for later finalization, plus the requested flag when recordExposure is true.
     * @return FfeResult|null Object with the native evaluation result fields. Null only if evaluation engine is unavailable.
     *
     * @internal Used by the Datadog feature flag client.
     */
    function ffe_evaluate(string $flagKey, int $expectedType, ?string $targetingKey, array $attributes, bool $recordMetric = true, bool $recordExposure = true, bool $deferExposures = false): ?FfeResult {}

    /**
     * Check if FFE (Feature Flag Evaluation) configuration is loaded.
     *
     * @return bool True if a flag configuration has been loaded.
     *
     * @internal Used by the Datadog feature flag client.
     */
    function ffe_has_config(): bool {}

    /**
     * Return the current FFE configuration version counter.
     *
     * @return int Monotonically-increasing version counter.
     *
     * @internal Used by the Datadog feature flag client.
     */
    function ffe_config_version(): int {}

}

namespace DDTrace\System {

    /**
     * Get the unique identifier of the container
     *
     * @return string|null The container id, or 'null' if no id was found
     */
    function container_id(): string|null {}

    /**
     * Get the process tags base hash
     *
     * Returns the FNV-1a 64-bit hash of serialized process tags combined with container tags hash.
     * This hash is used for Database Monitoring to correlate queries with application processes.
     *
     * @return string|null The base hash as a binary string (8 bytes), or 'null' if process tags are disabled or not computed
     */
    function process_tags_base_hash(): string|null {}
}

namespace DDTrace\UserRequest {
    /**
     * If there are any listeners of user request events.
     * @return bool true iif there are any listeners
     */
    function has_listeners(): bool {}

    /**
     * Notifies the user request listeners of the start of a user request.
     *
     * @param \DDTrace\RootSpanData $span the span associated with this user request.
     * @param array $data an array with keys named '_GET', '_POST', '_SERVER', '_FILES', '_COOKIE'
     * @param string|resource|null $body the body of the request (a string or a seekable resource)
     * @return array|null an array with the keys 'status', 'headers' and 'body', or null
     */
    function notify_start(\DDTrace\RootSpanData $span, array $data, mixed $body = null): ?array {}

    /**
     * Notifies the user request listeners of the imminence of a commit, and allows for the replacement of the response.
     * @param \DDTrace\Span $span the span associated with this user request.
     * @param int $status the HTTP status code of the response
     * @param array $headers the HTTP headers of the response in the form name => array(values)
     * @param string|resource|null $body the body of the response (a string or a seekable resource)
     * @return array|null an array with the keys 'status', 'headers' and 'body', or null
     */
    function notify_commit(\DDTrace\RootSpanData $span, int $status, array $headers, mixed $body = null): ?array {}

    /**
     * Sets a function to be called when blocking a request midway.
     *
     * @param \DDTrace\RootSpanData $span
     * @param callable $blockingFunction a blocking function taking an array with the keys 'status', 'headers', 'body'
     * @return void
     */
    function set_blocking_function(\DDTrace\RootSpanData $span, callable $blockingFunction): void {}
}

namespace DDTrace\Testing {
    /**
     * Load a UFC JSON configuration string into the FFE engine.
     *
     * @param string $json UFC JSON configuration string.
     * @return bool True if the configuration was parsed and loaded successfully.
     *
     * @internal Used by extension tests only.
     */
    function ffe_load_config(string $json): bool {}

    /**
     * Flushes native FFE exposure batches for integration tests.
     *
     * @internal Used by extension tests only.
     */
    function flush_ffe_exposures(): bool {}

    /**
     * Overrides PHP's default error handling.
     *
     * @param string $message Error message
     * @param int $errorType Error Type. Supported error types are: E_ERROR, E_WARNING, E_PARSE, E_NOTICE, E_CORE_ERROR,
     * E_CORE_WARNING, E_COMPILE_ERROR, E_USER_ERROR, E_USER_WARNING, E_USER_NOTICE, E_STRICT, E_RECOVERABLE_ERROR,
     * E_DEPRECATED, E_USER_DEPRECATED
     */
    function trigger_error(string $message, int $errorType): void {}
    /**
     * Emits an asm event
     */
    function emit_asm_event(): void {}
    /**
     * Normalizes a process tag value
     *
     * @param string $value The tag value to normalize
     * @return string The normalized tag value
     */
    function normalize_tag_value(string $value): string {}

    /**
     * Like dd_trace_serialize_closed_spans(), and also runs the in-process sender's v0.4 downgrade.
     *
     * @return array [the dd_trace_serialize_closed_spans() payload, list of v0.4 msgpack payloads (one per trace)]
     *
     * @internal Used by tests only.
     */
    function serialize_closed_spans_v04(): array {}
}

namespace DDTrace\Internal {
    /**
     * @var int
     * @cvalue DDTRACE_SPAN_FLAG_OPENTELEMETRY
     */
    const SPAN_FLAG_OPENTELEMETRY = UNKNOWN;

    /**
     * @var int
     * @cvalue DDTRACE_SPAN_FLAG_OPENTRACING
     */
    const SPAN_FLAG_OPENTRACING = UNKNOWN;

    /**
     * Adds a flag to a span.
     *
     * @internal
     *
     * @param \DDTrace\SpanData $span the span to flag
     * @param int $flag the flag to add to the span
     */
    function add_span_flag(\DDTrace\SpanData $span, int $flag): void {}

    /**
     * To be called when a fork is performed.
     *
     * @internal
     */
    function handle_fork(): void {}

    /**
     * Record a Feature Flag Evaluation metric event in native request-local
     * memory. The batch is flushed to the shared sidecar during request
     * shutdown; PHP does not aggregate, encode OTLP, or perform transport.
     *
     * @internal
     */
    function record_ffe_evaluation_metric(string $flagKey, ?string $variant, ?string $reason, ?string $errorType, ?string $allocationKey): bool {}

    /**
     * Flush request-local Feature Flag Evaluation metric events to the shared
     * sidecar. Intended for long-lived integration test servers; normal PHP
     * requests flush during request shutdown.
     *
     * @internal
     */
    function flush_ffe_evaluation_metrics(): bool {}

    function ffe_provider_state(): array {}

    /** @internal Queue an eligible exposure for Datadog delivery when configured. */
    function record_ffe_exposure(string $flagKey, ?string $targetingKey, array $attributes, string $allocationKey, string $variant, ?int $serialId = null, array $features = []): void {}

    /** @internal Submit one final evaluation without waiting or reconnecting. */
    function record_ffe_flag_evaluation(string $flagKey, ?string $variant, ?string $allocationKey, ?string $targetingKey, array $attributes, ?string $errorType, bool $runtimeDefaultUsed, bool $observeFullEvaluationData, int $evaluationTimestampMs, bool $targetingKeyInvalid = false, array $features = []): bool {}

    /**
     * Set a Data Streams Monitoring checkpoint, for an integration to call where a message
     * enters or leaves the service.
     *
     * @internal
     *
     * @param string[] $edgeTags "key:value" tags of the edge, e.g. "direction:out", "topic:orders",
     *                           "type:kafka"
     * @param string|null $context the "dd-pathway-ctx-base64" value the message arrived with
     * @param int $payloadSize size of the message in bytes, or 0 if unknown
     * @return string|null the "dd-pathway-ctx-base64" value to send on with the message, or null
     *                     if Data Streams Monitoring is disabled
     */
    function dsm_set_checkpoint(array $edgeTags, ?string $context = null, int $payloadSize = 0): ?string {}

    /**
     * Record an offset for a Data Streams Monitoring backlog, such as the offset a Kafka message
     * was produced at or the offset a consumer group committed. The highest offset per backlog
     * is reported for each interval.
     *
     * @internal
     *
     * @param string[] $tags "key:value" tags naming the backlog, in any order, e.g. "topic:orders",
     *                       "type:kafka_produce", "partition:0"; keys are among topic, type,
     *                       kafka_cluster_id, consumer_group and partition, and an offset with
     *                       any other key is ignored
     * @param int $offset the offset; negative offsets are ignored
     */
    function dsm_track_backlog(array $tags, int $offset): void {}

    /**
     * Set the request's Data Streams Monitoring pathway aside and start a fresh one, for an
     * integration to call before it hands a message to a callback. The checkpoints the callback
     * sets then neither continue the previous message's pathway nor outlive the callback.
     *
     * @internal
     */
    function dsm_push_pathway(): void {}

    /**
     * Go back to the pathway the last dsm_push_pathway() set aside.
     *
     * @internal
     */
    function dsm_pop_pathway(): void {}

    /**
     * The id of the Kafka cluster a php-rdkafka client is connected to, as librdkafka has it from
     * the client's last metadata response.
     *
     * With the client's bootstrap servers, an id read from the client is shared with the
     * sidecar's other processes, and a client that has had no response yet gets the id another
     * client with the same bootstrap servers read, in this process or another one, or, failing
     * that, waits up to `$waitMs` milliseconds for its own.
     *
     * @internal
     *
     * @param \RdKafka\KafkaConsumer|\RdKafka $kafka an RdKafka\Producer, RdKafka\Consumer or RdKafka\KafkaConsumer
     * @param string|null $bootstrapServers the client's "metadata.broker.list"
     * @param int $waitMs how long to wait for the client's first metadata response, if no client
     *                    with the same bootstrap servers has had one
     * @return string|null the cluster id, or null if it is not known, the broker sends no id, or
     *                     the id cannot be read from `$kafka`
     * @throws \TypeError if `$kafka` is not one of them
     */
    function kafka_cluster_id(object $kafka, ?string $bootstrapServers = null, int $waitMs = 0): ?string {}

    /**
     * Evaluate Datadog trace sampling (rules, default rate, agent rate, and rate limiter)
     * using the native C sampler.
     *
     * @internal
     *
     * @param string $traceIdHex Hex trace ID (32 or 16 hex chars; low 64 bits used for Knuth hashing)
     * @param array<int, array{
     *     service?: string|null,
     *     name?: string|null,
     *     resource?: string|null,
     *     tags?: array<string, mixed>,
     *     is_root?: bool
     * }> $spans Spans in the trace to evaluate rules against
     * @param bool $hasParent Whether the local root has an upstream parent span
     * @param int|null $propagatedPriority Upstream sampling priority, or null if none/unknown
     * @param string $rootService Local root service name (for agent rate lookup)
     * @param string $rootEnv Local root env (empty falls back to DD_ENV / agent info)
     * @param int|null $limiterState Cached limiter state from a prior evaluation of the same trace (0=unchecked, 1=limited, 2=unlimited)
     * @return array{
     *     priority: int,
     *     mechanism: int,
     *     sample_rate: float|null,
     *     decision_maker: string|null,
     *     rule_psr: float|null,
     *     agent_psr: float|null,
     *     limit_psr: float|null,
     *     ksr: string|null,
     *     limiter_state: int,
     *     otel_rv: string|null,
     *     otel_th: string|null
     * }
     */
    function sample_trace(
        string $traceIdHex,
        array $spans,
        bool $hasParent = false,
        ?int $propagatedPriority = null,
        string $rootService = '',
        string $rootEnv = '',
        ?int $limiterState = null
    ): array {}

    /**
     * Encode an OTel-SDK engine trace chunk directly into the native V1 builder,
     * feed the client-side stats concentrator, and optionally send to the sidecar/agent
     * and/or return the V1 introspection view.
     *
     * @internal
     *
     * @param array<string, mixed> $chunk
     * @param bool $send Whether to hand the built V1 payload to the native sender
     * @param bool $returnView Whether to return the V1 introspection array instead of a bool
     * @return array<string, mixed>|bool
     */
    function export_otel_chunk(
        array $chunk,
        bool $send = true,
        bool $returnView = false
    ): array|bool {}

    /**
     * Publishes the active OTel-SDK engine span and local root span IDs to
     * native profiler thread context (ddtrace_get_profiling_context).
     *
     * @internal
     */
    function set_otel_profiling_context(?string $spanId, ?string $localRootSpanId): void {}

    /**
     * Returns the current native profiling context (decimal u64 strings).
     *
     * @internal
     * @return array{span_id: string, local_root_span_id: string}
     */
    function get_otel_profiling_context(): array {}

    /**
     * Per-worker fork-safe cache for serialized OTel ResourceInfo attributes.
     *
     * @internal
     */
    function otel_resource_cache(string $key, ?string $value = null): ?string {}

    /**
     * Registers PHP lifecycle callbacks bridging DDTrace\SpanData to the OTel SDK engine.
     *
     * @internal
     */
    function register_otel_span_bridge(callable $onStart, callable $onClose): void {}

    /**
     * Unregisters the DDTrace\SpanData OTel SDK bridge callbacks.
     *
     * @internal
     */
    function unregister_otel_span_bridge(): void {}

    /**
     * Synchronizes trace/span/parent IDs from a backing OTel span onto a DDTrace\SpanData instance.
     *
     * @internal
     */
    function sync_span_data_ids(\DDTrace\SpanData $span, string $traceIdHex, string $spanIdHex, ?string $parentIdHex = null): void {}

}

namespace datadog\appsec\v2 {
    /**
     * Track a user login success event.
     *
     * @param string $login is the data used by the user to authenticate
     * @param string|array $user when string, it represents the user id. When array it represents the user information.
     *  The array should at least contain the following keys:
     * - id: string, Unique identifier of the user. Should be the same id and format used on set_user
     * @param array $metadata User metadata added to the root span
     */
    function track_user_login_success(string $login, string|array|null $user = null, array $metadata = []): void {}

    /**
     * Track a user login failure event.
     *
     * @param string $login is the data used by the user to authenticate
     * @param bool $exists Whether the user exists in the system
     * @param array $metadata User metadata added to the root span
     */
    function track_user_login_failure(string $login, bool $exists, array $metadata = []): void {}
}

namespace {

    /**
     * @var string
     * @cvalue PHP_DDTRACE_VERSION
     */
    const DD_TRACE_VERSION = UNKNOWN;

    /**
     * @var int
     * @cvalue PRIORITY_SAMPLING_AUTO_KEEP
     */
    const DD_TRACE_PRIORITY_SAMPLING_AUTO_KEEP = UNKNOWN;

    /**
     * @var int
     * @cvalue PRIORITY_SAMPLING_AUTO_REJECT
     */
    const DD_TRACE_PRIORITY_SAMPLING_AUTO_REJECT = UNKNOWN;

    /**
     * @var int
     * @cvalue PRIORITY_SAMPLING_USER_KEEP
     */
    const DD_TRACE_PRIORITY_SAMPLING_USER_KEEP = UNKNOWN;

    /**
     * @var int
     * @cvalue PRIORITY_SAMPLING_USER_REJECT
     */
    const DD_TRACE_PRIORITY_SAMPLING_USER_REJECT = UNKNOWN;

    /**
     * @var int
     * @cvalue DDTRACE_PRIORITY_SAMPLING_UNKNOWN
     */
    const DD_TRACE_PRIORITY_SAMPLING_UNKNOWN = UNKNOWN;

    /**
     * @var int
     * @cvalue DDTRACE_PRIORITY_SAMPLING_UNSET
     */
    const DD_TRACE_PRIORITY_SAMPLING_UNSET = UNKNOWN;


    /**
     * Get the value of a DD environment variable
     *
     * @param string $envName Environment variable name
     * @return mixed Value of the environment variable
     */
    function dd_trace_env_config(string $envName): mixed {}

    /**
     * Disable tracing in the current request
     *
     * @return bool
     */
    function dd_trace_disable_in_request(): bool {}

    /**
     * Get the parsed value of the memory limit DD_TRACE_MEMORY_LIMIT in binary bytes
     *
     * @return int The memory limit
     */
    function dd_trace_dd_get_memory_limit(): int {}

    /**
     * Check if the current memory usage is under the memory limit DD_TRACE_MEMORY_LIMIT
     *
     * @return bool 'true' if the current memory usage is under the memory limit, else 'false'
     */
    function dd_trace_check_memory_under_limit(): bool {}

    /**
     * Get the name of the app (DD_SERVICE)
     *
     * @deprecated Use dd_trace_env_config('DD_SERVICE') instead.
     * @param string|null $fallbackName Fallback name if the app's name wasn't set
     * @return string|null The app name, else the fallback name. Return 'null' if the app name isn't set and no
     * fallback name is provided.
     */
    function ddtrace_config_app_name(?string $fallbackName = null): null|string {}

    /**
     * Check if distributed tracing is enabled (DD_DISTRIBUTED_TRACING)
     *
     * @deprecated Use dd_trace_env_config('DD_DISTRIBUTED_TRACING') instead.
     * @return bool 'true' if distributed tracing is enabled, else 'false'
     */
    function ddtrace_config_distributed_tracing_enabled(): bool {}

    /**
     * Check if tracing is enabled (DD_TRACE_ENABLED)
     *
     * @deprecated Use dd_trace_env_config('DD_TRACE_ENABLED') instead.
     * @return bool 'true' is tracing is enabled, else 'false'
     */
    function ddtrace_config_trace_enabled(): bool {}

    /**
     * Check if a specific integration is enabled
     *
     * @param string $integrationName The name of the integration (e.g., mysqli)
     * @return bool The status of the integration, or 'false' if tracing isn't enabled.
     */
    function ddtrace_config_integration_enabled(string $integrationName): bool {}

    /**
     * Execute a given internal function
     *
     * Internal functions are: set_writer_send_on_flush, test_msgpack_consumer, and synchronous_flush
     *
     * @internal
     * @param string $functionName Internal function name
     * @param mixed $args,... Arguments of the function
     * @return mixed false if void function was properly executed, else the return value of it
     */
    function dd_trace_internal_fn(string $functionName, mixed ...$args) {}

    /**
     * Set the distributed trace id
     *
     * @deprecated Use \DDTrace\set_distributed_tracing_context() instead.
     * @param string|null $traceId New trace id
     * @return bool 'true' if the change was properly applied, else 'false'
     */
    function dd_trace_set_trace_id(?string $traceId = null): bool {}

    /**
     * Tracks closed spans
     *
     * @return int Number of closed spans
     */
    function dd_trace_closed_spans_count(): int {}

    /**
     * Check if the tracer's current memory usage is higher than the set limits
     *
     * @return bool 'true' if memory is overused, else 'false'
     */
    function dd_trace_tracer_is_limited(): bool {}

    /**
     * Get the compiling time of all files compiled up to now (in µs)
     *
     * @deprecated There is no replacement.
     * @return int Compile time
     */
    function dd_trace_compile_time_microseconds(): int {}

    /**
     * Get serialized information about closed spans as arrays. Note that calling this function will result in
     * automatically closing unfinished spans (destroys the open span stack).
     *
     * @return array The V1 trace payload: payload fields, and 'chunks', each with its own fields
     *               (trace_id, priority, origin, sampling_mechanism) and 'spans'
     */
    function dd_trace_serialize_closed_spans(): array {}

    /**
     * Get the currently active span id, or the distributed parent trace id if there is no currently active span
     *
     * @return string Currently active span/trace unique identifier
     */
    function dd_trace_peek_span_id(): string {}

    /**
     * Force-finish all spans and force-send finished traces to the agent. Note that this function drops (resp. closes)
     * all currently open spans if DD_AUTOFINISH_SPANS is set to 'false' (resp. 'true'). Dropped spans are not sent to
     * the agent.
     */
    function dd_trace_close_all_spans_and_flush(): void {}

    /**
     * @deprecated Use \DDTrace\trace_function() instead.
     * @alias DDTrace_trace_function
     */
    function dd_trace_function(string $functionName, \Closure|array|null $tracingClosureOrConfigArray): bool {}

    /**
     * @deprecated Use \DDTrace\trace_method() instead.
     * @alias DDTrace_trace_method
     */
    function dd_trace_method(
        string $className,
        string $methodName,
        \Closure|array|null $tracingClosureOrConfigArray
    ): bool {}

    /**
     * Untrace a function or a method.
     *
     * @param string $functionName The name of the function or method to untrace
     * @param string|null $className In the case of a method, its respective class should be provided as well
     * @return bool 'true' if the un-tracing process was successful, else 'false'
     */
    function dd_untrace(string $functionName, string|null $className = null): bool {}

    /**
     * Blocking-call synchronously flushing all spans to the agent
     *
     * @param int $timeout Timeout in milliseconds to wait for the flush to complete
     */
    function dd_trace_synchronous_flush(int $timeout = 100): void {}
}
