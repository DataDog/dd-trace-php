<?php
// Early boot of the setIni pass of upload_test.sh: runs at the first rfc1867 event, before RINIT
DDTrace\VirtualPatches\ini_set_internal('precision', '3', true);
