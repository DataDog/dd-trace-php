<?php

define('TEMP_DIR', '/tmp');
define('STDOUT_PATH', TEMP_DIR . "/mock_helper.stdout.log");
define('STDERR_PATH', TEMP_DIR . "/mock_helper.stderr.log");

#[AllowDynamicProperties]
class Helper {
    private $descriptors;
    private $process;
    private $mock_helper_path;
    private $lock_path;
    private $ext_sock; // extension-side end of the socketpair

    function __construct($opts = array()) {
        $received_pipe = key_exists('received_pipe', $opts) ? $opts['received_pipe'] : true;
        $this->mock_helper_path = key_exists('mock_helper_path', $opts) ? $opts['mock_helper_path'] : getenv('MOCK_HELPER_BINARY');
        $this->lock_path = sys_get_temp_dir() . '/mock_helper_' . getmypid() . '.lock';

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->ext_sock = $pair[0];

        $descriptors = array(
            0 => array("pipe", "r"),
            1 => array("file", STDOUT_PATH, "w+"),
            2 => array("file", STDERR_PATH, "w+"),
            3 => $pair[1],
        );
        if ($received_pipe) {
            $descriptors[] = array('pipe', 'w');
        }
        $this->descriptors = $descriptors;
    }

    static function createRun($responses, $opts = array()) {
        $continuous = key_exists('continuous', $opts) && $opts['continuous'];
        $no_wait_shutdown = key_exists('no_wait_shutdown', $opts) && $opts['no_wait_shutdown'];
        $helper = new static($opts);
        $helper->run($responses, $continuous, $no_wait_shutdown);
        return $helper;
    }

    static function createInitedRun($responses, $opts = array()) {
        $empty_obj = new ArrayObject();
        $responses = array_merge([
            response_list(
                response_client_init(['ok', phpversion('ddtrace'), [],$empty_obj,$empty_obj,null])
        )], $responses);
        return self::createRun($responses, $opts);
    }

    function run($responses, $continuous = false, $no_wait_shutdown = false) {
        // Register the extension-side socket with the mock transport before
        // mock_helper starts, so rinit() finds the fd already set.
        \datadog\appsec\testing\set_mock_helper_fd($this->ext_sock);

        $esc_resp = "";
        foreach ($responses as $response) {
            $esc_resp .= " " . escapeshellarg(json_encode($response));
        }

        // exec, so that proc_get_status() and SIGTERM target mock_helper
        // rather than the shell
        $cmd = "exec '{$this->mock_helper_path}' --lock {$this->lock_path}" .
            ($continuous ? ' --continuous ' : '') .
            ($no_wait_shutdown ? ' --no-wait-shutdown ' : '') . ' ' . $esc_resp;

        // Truncating a reused log makes ext4 flush it on the last close, which
        // can stall mock_helper's exit for seconds under I/O load
        @unlink(STDOUT_PATH);
        @unlink(STDERR_PATH);
        $this->process = proc_open($cmd, $this->descriptors, $pipes, null,
            array('GLOG_logtostderr' => '1', 'GLOG_v' => '1'));
        $this->command_pipe = end($pipes);

        // Release the parent's reference to mock_helper's socket end so that
        // when mock_helper exits and closes its fd, the extension sees EOF.
        fclose($this->descriptors[3]);
        unset($this->descriptors[3]);

        if (!is_resource($this->process)) {
            die("error starting helper process");
        }
        $this->ensure_running();

        $this->wait_for_daemon_ready();

        // The extension only sends its client_shutdown goodbye at GSHUTDOWN,
        // which runs after object destructors -- and destructors are skipped
        // entirely when a request aborts via a fatal error (e.g. a blocking or
        // redirecting verdict).  A shutdown function runs early in request
        // shutdown in all cases (including after a fatal error), while the mock
        // is still alive, so we use it to deliver the goodbye and let the mock
        // ack it and exit cleanly.  Static, so that it does not bind $this and
        // keep the Helper (and the mock) alive past unset().
        register_shutdown_function(static function () {
            if (function_exists('datadog\\appsec\\testing\\close_helper_connection')) {
                @\datadog\appsec\testing\close_helper_connection();
            }
        });
    }

    function __destruct() {
        if ($this->process) {
            $this->kill();
        }
    }

    function kill() {
        if (!$this->process) {
            die("Error: no running daemon");
        }

        $count = 0;
        while($count < 20) {
            $res = proc_get_status($this->process);
            if ($res['running']) {
                usleep(0.1 * 1000 * 1000);
            } else {
                break;
            }
            $count++;
        }
        if ($res['running']) {
            $pid=$res['pid'];
            exec('kill -15 ' . $res['pid']); // SIGTERM
            $this->get_output();
            die("Killed server");
        } else {
            $code = $res['exitcode'];
            if ($code != 0) {
                $this->get_output();
                die("Exit code $code on daemon process");
            }
        }

        $this->wait_for_mock_agent_port_free();
        $this->process = false;
    }

    private function wait_for_mock_agent_port_free($port = 18126) {
        // In the wild, we see very rarely a test starting within 7 microseconds
        // of another and the socket being unavailable for binding (even with
        // reuseaddr). Try to fix this by waiting for a connection to  fail
        $attempts = 10;
        while ($attempts-- > 0) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($fp !== false) {
                fclose($fp);
                // connection succeeded: we need to continue
                usleep(20000);
            } else {
                break;
            }
        }
    }

    function get_output() {
        echo file_get_contents(STDERR_PATH);
        echo file_get_contents(STDOUT_PATH);
    }

    function get_commands() {
        stream_set_blocking($this->command_pipe, false);
        $readfds = array($this->command_pipe);
        $writefs = NULL;
        $exceptfs = NULL;
        $ret = stream_select($readfds, $writefs, $exceptfs, 0, 1000000); // 1 s
        if ($ret == 0) {
            echo "timeout\n";
        } else if ($ret == 1) {
            $data = @stream_get_contents($this->command_pipe);
            if (!$data) {
                return NULL;
            }
            $msgs = explode("\0", rtrim($data, "\0"));
            return array_map(function ($it) {
                return json_decode($it, true, 32, JSON_BIGINT_AS_STRING);
            }, $msgs);
        }
    }

    function print_commands($sort = true) {
        $commands = $this->get_commands();
        if (!is_array($commands)) {
            echo "No commands\n";
            var_dump($commands);
            return;
        }
        if ($sort) {
            self::ksort_recurse($commands);
        }
        print_r($commands);
    }

    function get_command($command) {
            $commands = $this->get_commands();
            foreach($commands as $c) {
                if ($c[0] == $command) {
                    return $c;
                }
            }
            return [];
        }

    static function ksort_recurse(&$arr) {
        if (!is_array($arr)) {
            return;
        }
        ksort($arr);
        foreach ($arr as $k => &$v) {
            self::ksort_recurse($v);
        }
    }

    function finished_with_commands() {
        fclose($this->command_pipe);
    }

    function ensure_running() {

        $res = proc_get_status($this->process);

        if ($res['running'] == false) {
            $ret = $res['exitcode'];
            $cmd = $res['command'];
            $pid = $res['pid'];
            echo "Error: daemon $pid has already stoped, exitcode: $ret, cmd: $cmd\n";
            echo "Daemon's stdout: ", file_get_contents(STDOUT_PATH), "\n";
            echo "Daemon's stderr: ", file_get_contents(STDERR_PATH), "\n";
            die;
        }

    }

    function wait_for_daemon_ready() {
        $handle = fopen($this->lock_path, "c+");
        $deadline = microtime(true) + (getenv('USE_ZEND_ALLOC') === '0' ? 30 : 10);
        while (true) {
            $wouldBlock = 0;
            if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock) {
                    break; // The helper holds its readiness lock.
                }
                fclose($handle);
                throw new RuntimeException('Cannot inspect mock helper readiness lock');
            }
            flock($handle, LOCK_UN);
            $this->ensure_running();
            if (microtime(true) >= $deadline) {
                echo "Timeout waiting for the daemon to start\n";
                echo "Daemon's stdout: ", file_get_contents(STDOUT_PATH), "\n";
                echo "Daemon's stderr: ", file_get_contents(STDERR_PATH), "\n";
                fclose($handle);
                die;
            }
            usleep(10000);
        }
        fclose($handle);
    }
}

function response($type, $message) {
//     var_dump([$type, $message]);
    return [$type, $message];
}

function array_override($default, $override)
{
    foreach($default as $k => $v)
    {
        if(isset($override[$k])) {
            $default[$k] = $override[$k];
        }
    }
    return $default;
}

function response_client_init($message) {
    return response("client_init", $message);
}

function response_request_init($message, $mergeWithEmpty = true) {
    if ($mergeWithEmpty) {
        $message = array_override([
            [//Actions
                [ //First action
                    '', //verdict
                    [] // parameters
                ]
            ],
            [], //triggers
            false, //force_keep
            [] // settings
        ], $message);
    }
    return response("request_init", $message);
}

function response_request_exec($message, $mergeWithEmpty = true) {
    if ($mergeWithEmpty) {
        $message = array_override([
            [//Actions
                [ //First action
                    '', //verdict
                    [] // parameters
                ]
            ],
            [],
            false,
            []
        ], $message);
    }
    return response("request_exec", $message);
}

function response_request_shutdown($message, $mergeWithEmpty = true) {
    if ($mergeWithEmpty) {
        $message = array_override([
            [//Actions
                [ //First action
                    '', //verdict
                    [] // parameters
                ]
            ],
            [],
            false, //force_keep
            [],
            [],
            []
        ], $message);
    }
    return response("request_shutdown", $message);
}

function response_list(...$responses) {
    return $responses;
}

function response_config_features($status) {
    return response("config_features", [$status]);
}

function response_config_sync() {
    return response("config_sync", []);
}

function request_without_events()
{
    return [
        response_list(response_request_init([[['ok', []]], [], true])),
        response_list(response_request_shutdown([[['ok', []]], [], true])),
    ];
}

function request_with_events()
{
    return [
        response_list(response_request_init([[['record', []]],['{"found":"attack"}','{"another":"attack"}'],true])),
        response_list(response_request_shutdown([[['record', []]], ['{"yet another":"attack"}'], true]))
    ];
}


// vim: set et sw=4 ts=4:
?>
