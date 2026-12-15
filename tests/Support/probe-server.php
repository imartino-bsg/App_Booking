<?php

// Router del server PHP integrato usato da RequirementsCheckerProbeTest.
$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/ok') {
    echo 'ok';
} elseif ($path === '/redirect') {
    header('Location: /ok', true, 302);
} else {
    http_response_code(404);
}
