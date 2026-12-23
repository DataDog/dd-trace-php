<?php

if (isset($_GET['subject'])) {
    // Records one exposure, which is sent to the sidecar at the end of this request.
    DDTrace\Testing\ffe_load_config(json_encode([
        'createdAt' => '2024-01-01T00:00:00Z',
        'environment' => ['name' => 'test'],
        'flags' => ['flag' => [
            'key' => 'flag',
            'enabled' => true,
            'variationType' => 'STRING',
            'variations' => ['on' => ['key' => 'on', 'value' => 'on']],
            'allocations' => [[
                'key' => 'allocation',
                'rules' => [],
                'doLog' => true,
                'splits' => [['variationKey' => 'on', 'serialId' => 1, 'shards' => []]],
            ]],
        ]],
    ]));
    DDTrace\ffe_evaluate('flag', DDTrace\FFE_STRING, $_GET['subject'], []);
}

// Reports the sidecar connections which this worker has open. Only the sidecar uses SOCK_SEQPACKET (5) sockets.
$inodes = [];
foreach (scandir('/proc/self/fd') as $fd) {
    if (preg_match('/^socket:\[(\d+)\]$/', (string) @readlink("/proc/self/fd/$fd"), $match)) {
        $inodes[$match[1]] = true;
    }
}
$connections = [];
foreach (file('/proc/net/unix') as $line) {
    // Num RefCount Protocol Flags Type St Inode Path
    $columns = preg_split('/\s+/', trim($line));
    if ($columns[4] === '0005' && isset($inodes[$columns[6]])) {
        $connections[] = $columns[6];
    }
}

$attributes = [];
$ffi = extension_loaded('ffi');
if ($ffi) {
    require __DIR__ . '/../../../ext/includes/otel_thread_context.inc';
    $attributes = (new OtelThreadContext())->attributes();
}

echo json_encode([
    'pid' => getmypid(),
    'preloaded' => function_exists('dd_tests_preloaded'),
    'connections' => $connections,
    'ffi' => $ffi,
    'otel_thread_id' => isset($attributes[4]) ? $attributes[4] : null,
]);
