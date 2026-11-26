<?php

# Router for the local upstream server CurlTransportTest starts with `php -S 127.0.0.2:<port>`. It stands in for
# i.ytimg.com and friends; every hit is logged so tests can tell whether a connection reached it.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$log = getenv('VCG_HIT_LOG');
if ($log) {
    file_put_contents($log, ($_SERVER['HTTP_HOST'] ?? '') . ' ' . $path . "\n", FILE_APPEND);
}
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

switch (true) {
    case str_ends_with($path, '/drip.jpg'):
        # Headers at once, then nothing for longer than the client's total timeout
        header('Content-Type: image/png');
        echo substr($png, 0, 10);
        flush();
        sleep(4);
        echo substr($png, 10);
        break;
    case str_ends_with($path, '/big.jpg'):
        # Declared length above the cap
        header('Content-Type: image/png');
        header('Content-Length: 300000');
        echo $png . str_repeat("\0", 300000 - strlen($png));
        break;
    case str_ends_with($path, '/bigchunked.jpg'):
        # No declared length: the cap must hold while reading
        header('Content-Type: image/png');
        echo $png;
        for ($i = 0; $i < 30; $i++) {
            echo str_repeat("\0", 10000);
            flush();
        }
        break;
    case str_ends_with($path, '/redirect.jpg'):
        header('Location: http://127.0.0.2/elsewhere.jpg', true, 302);
        break;
    default:
        header('Content-Type: image/png');
        echo $png;
}
