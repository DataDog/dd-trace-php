<?php
// setIni pass of upload_test.sh: precision as this request sees it, and whether the application can change it
header('Content-Type: application/json');
$p = ini_get('precision');
$set = ini_set('precision', '9');
echo json_encode(['precision' => $p, 'ini_set' => $set, 'post' => $_SERVER['REQUEST_METHOD'] === 'POST']);
