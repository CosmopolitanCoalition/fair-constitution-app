<?php

/**
 * W-1112: the script that passes the streams of visitors on (docker/private-net/way.php), with a stand-in for the
 * way out of the client program (SOCKS 5). Everything stays on 127.0.0.1. No docker, no private network.
 * Run: php tests/deploy/test_entry_way.php
 */
$dir = sys_get_temp_dir().'/entry-way-'.bin2hex(random_bytes(4));
mkdir($dir);
$fails = 0;
$ok = function (bool $right, string $what) use (&$fails) {
    echo ($right ? 'ok   ' : 'FAIL ').$what."\n";
    $fails += $right ? 0 : 1;
};

$socks = stream_socket_server('tcp://127.0.0.1:0');
$proxy = stream_socket_get_name($socks, false);
$write = function (array $ways) use ($dir) {
    file_put_contents($dir.'/new', json_encode(['ways' => $ways]));
    rename($dir.'/new', $dir.'/ways.json');
};
$write([['port' => 20901, 'to' => '100.64.0.5:7481'], ['port' => 20902, 'to' => '192.168.1.4:7481'], ['port' => 20903, 'to' => '100.64.0.5:22'], ['port' => 80, 'to' => '100.64.0.5:7481']]);
$script = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/docker/private-net/way.php'], [1 => ['file', $dir.'/out', 'w'], 2 => ['file', $dir.'/out', 'a']], $pipes, null,
    ['WAYS_FILE' => $dir.'/ways.json', 'WAYS_PROXY' => $proxy, 'WAYS_BIND' => '127.0.0.1', 'WAYS_CHECK_SECONDS' => '0.3'] + getenv());

$visit = function (int $port) {
    for ($i = 0; $i < 30; $i++) {
        $s = @stream_socket_client("tcp://127.0.0.1:$port", $no, $why, 2);
        if ($s !== false) {
            stream_set_timeout($s, 5);

            return $s;
        }
        usleep(100000);
    }

    return null;
};
/** Takes one connection as the way out would, and answers whether it leads anywhere. */
$take = function (string $answer = "\x05\x00\x00\x01\x00\x00\x00\x00\x00\x00") use ($socks) {
    $c = stream_socket_accept($socks, 5);
    stream_set_timeout($c, 5);
    $hello = fread($c, 3);
    fwrite($c, "\x05\x00");
    $ask = fread($c, 10);
    // In two parts: the script must wait for the whole answer.
    fwrite($c, substr($answer, 0, 4));
    usleep(50000);
    fwrite($c, substr($answer, 4));

    return [$c, $hello, $ask];
};
$all = function ($s, int $long) {
    $got = '';
    while (strlen($got) < $long && ! feof($s) && ($part = fread($s, 65536)) !== false && $part !== '') {
        $got .= $part;
    }

    return $got;
};

$v = $visit(20901);
$ok($v !== null, 'it listens on the port of a linked box');
fwrite($v, 'first bytes');
[$c, $hello, $ask] = $take();
$ok($hello === "\x05\x01\x00" && $ask === "\x05\x01\x00\x01".inet_pton('100.64.0.5').pack('n', 7481), 'it asks the way out for the one address and the one port');
$ok($all($c, 11) === 'first bytes', 'the bytes a visitor sent early arrive as they were');
$much = random_bytes(3000000);
$pid = pcntl_fork();
if ($pid === 0) {
    fwrite($c, $much);
    stream_socket_shutdown($c, STREAM_SHUT_WR);
    exec('kill -9 '.getmypid());
}
$ok($all($v, 3000000) === $much, 'three million bytes come back whole');
pcntl_waitpid($pid, $s);
fread($v, 1);
$ok(feof($v), 'the visitor hears the end');
fwrite($v, 'last');
stream_socket_shutdown($v, STREAM_SHUT_WR);
$ok($all($c, 4) === 'last', 'the other half stays open until it ends too');
fclose($v);
fclose($c);

foreach ([20902 => 'an address outside the private network', 20903 => 'another port'] as $port => $what) {
    $ok(@stream_socket_client("tcp://127.0.0.1:$port", $no, $why, 1) === false, $what.' gets no way');
}
$v = $visit(20901);
[$c] = $take("\x05\x05\x00\x01\x00\x00\x00\x00\x00\x00");
fread($v, 1);
$ok(feof($v), 'a box that is away: the visitor is let go');

$v = $visit(20901);
[$c] = $take();
$write([]);
sleep(1);
fread($v, 1);
$ok(feof($v), 'a box that is taken off the list loses its open streams');
$ok(@stream_socket_client('tcp://127.0.0.1:20901', $no, $why, 1) === false, 'and its port');

proc_terminate($script);
$since = microtime(true);
while (proc_get_status($script)['running'] && microtime(true) - $since < 5) {
    usleep(50000);
}
$ok(! proc_get_status($script)['running'], 'it ends when it is told to');
echo $fails === 0 ? "All passed.\n" : file_get_contents($dir.'/out')."$fails failed.\n";
array_map('unlink', glob($dir.'/*'));
rmdir($dir);
exit($fails === 0 ? 0 : 1);
