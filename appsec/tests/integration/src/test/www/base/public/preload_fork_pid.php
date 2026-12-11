<?php

// Used by PreloadMasterForkTests: reports which FPM worker served the request.
// The optional sleep keeps a worker busy so that concurrent requests are
// spread over several workers.
if (isset($_GET['sleep_ms'])) {
    usleep((int) $_GET['sleep_ms'] * 1000);
}

echo getmypid();
