<?php

// Used by PreloadMasterForkTests: crashes the serving FPM worker with SIGSEGV
// so that the crashtracker reports it. No core file is wanted.
posix_setrlimit(POSIX_RLIMIT_CORE, 0, 0);
posix_kill(posix_getpid(), 11);
