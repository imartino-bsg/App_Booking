<?php

// Router del server PHP integrato usato da RequirementsCheckerProbeTest.
$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/ok') {
    echo 'ok';
} elseif ($path === '/host') {
    // "ok" solo se l'header Host è il nome del sito, non l'indirizzo a cui ci si è collegati
    echo str_starts_with((string) ($_SERVER['HTTP_HOST'] ?? ''), 'salone.invalid') ? 'ok' : 'host sbagliato';
} elseif ($path === '/redirect') {
    header('Location: /ok', true, 302);
} else {
    http_response_code(404);
}
