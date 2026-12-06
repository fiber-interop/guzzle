<?php
/**
 * The HTTP fixture of tests/bootstrap.php: php -n tests/server.php <port>.
 *
 * One process, stream_select(), every connection on its own schedule, so concurrent requests are
 * answered concurrently however they arrive. php -S was not: with PHP_CLI_SERVER_WORKERS one worker
 * accepts several connections that arrive together and serves them one after another, so ten
 * simultaneous /slow?ms=200 took 0.4-1.6 s in waves of 0.2 s (Swoole connects all at once; revolt's
 * loop spreads them out and got through).
 *
 *   /                  "hello <METHOD>"
 *   /slow?ms=          "slow" after ms
 *   /status?code=      that status
 *   /chunks?n=&ms=     n chunks "chunk<i>", ms apart; trunc=1 promises 1000 bytes more and closes
 *   /big               8 MiB
 */
$server = stream_socket_server('tcp://127.0.0.1:' . (int) $argv[1], $errno, $errstr) or exit("$errstr\n");
stream_set_blocking($server, false);
$conns = [];   // id => ['s' => stream, 'in' => string, 'out' => list<array{float, ?string}>]: [when, bytes|null to close]

while (true) {
    $now = microtime(true);
    $read = [$server];
    $write = [];
    $next = null;
    foreach ($conns as $id => $c) {
        if ($c['out'] === []) {
            $read[] = $c['s'];
        } elseif ($c['out'][0][0] <= $now) {
            $write[] = $c['s'];
        } else {
            $next = min($next ?? INF, $c['out'][0][0]);
        }
    }
    $wait = $next === null ? null : max(0, $next - $now);
    $except = null;
    if (@stream_select($read, $write, $except, $wait === null ? null : (int) $wait, $wait === null ? 0 : (int) (fmod($wait, 1) * 1e6)) === false) {
        continue;
    }
    foreach ($read as $s) {
        if ($s === $server) {
            while ($new = @stream_socket_accept($server, 0)) {
                stream_set_blocking($new, false);
                $conns[(int) $new] = ['s' => $new, 'in' => '', 'out' => []];
            }
            continue;
        }
        $id = (int) $s;
        $data = fread($s, 65536);
        if ($data === '' || $data === false) {
            if (feof($s)) {
                fclose($s);
                unset($conns[$id]);
            }
            continue;
        }
        $conns[$id]['in'] .= $data;
        $in = $conns[$id]['in'];
        if (($end = strpos($in, "\r\n\r\n")) === false) {
            continue;
        }
        $length = preg_match('/^content-length:\s*(\d+)/mi', substr($in, 0, $end), $m) ? (int) $m[1] : 0;
        if (strlen($in) < $end + 4 + $length) {
            continue;
        }
        [$method, $target] = explode(' ', strtok($in, "\r\n"));
        parse_str((string) parse_url($target, PHP_URL_QUERY), $q);
        $conns[$id]['out'] = respond($method, (string) parse_url($target, PHP_URL_PATH), $q, microtime(true));
    }
    foreach ($write as $s) {
        $id = (int) $s;
        [$at, $bytes] = $conns[$id]['out'][0];
        if ($bytes === null) {
            fclose($s);
            unset($conns[$id]);
            continue;
        }
        $n = @fwrite($s, $bytes);
        if ($n === false) {
            fclose($s);
            unset($conns[$id]);
        } elseif ($n < strlen($bytes)) {
            $conns[$id]['out'][0][1] = substr($bytes, $n);
        } else {
            array_shift($conns[$id]['out']);
        }
    }
}

/** @return list<array{float, ?string}> what to write when; null closes */
function respond(string $method, string $path, array $q, float $now): array
{
    $head = static fn (int $status, int $length) => "HTTP/1.1 $status X\r\nContent-Length: $length\r\nContent-Type: text/plain\r\nConnection: close\r\n\r\n";
    switch ($path) {
        case '/slow':
            return [[$now + (int) ($q['ms'] ?? 200) / 1000, $head(200, 4) . 'slow'], [0, null]];
        case '/status':
            $body = 'status ' . (int) $q['code'];
            return [[$now, $head((int) $q['code'], strlen($body)) . $body], [0, null]];
        case '/chunks':
            $n = (int) ($q['n'] ?? 5);
            $ms = (int) ($q['ms'] ?? 200) / 1000;
            $out = [[$now, $head(200, $n * 6 + (isset($q['trunc']) ? 1000 : 0))]];
            for ($i = 0; $i < $n; $i++) {
                $out[] = [$now + $i * $ms, "chunk$i"];
            }
            $out[] = [0, null];
            return $out;
        case '/big':
            return [[$now, $head(200, 8 << 20) . str_repeat('x', 8 << 20)], [0, null]];
        default:
            return [[$now, $head(200, 6 + strlen($method)) . "hello $method"], [0, null]];
    }
}
