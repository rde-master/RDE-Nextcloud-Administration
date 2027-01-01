<?php

// Stellt die Release-Seiten von GitHub nach, für tests/update.sh.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$version = trim(file_get_contents('/tmp/rel/version'));
if ($path === '/latest') {
	header("Location: /tag/v$version", true, 302);
} elseif (str_starts_with($path, "/download/v$version/")) {
	readfile('/tmp/rel/' . basename($path));
} elseif ($path !== "/tag/v$version") {
	http_response_code(404);
}
