<?php
// Run only in the disposable, network-disabled container documented in README.md.
// The integration checks install a fake CLI, service script, and configuration at
// Unraid paths, then drive the real save endpoint, `up` argument builder, and
// apply script.
if (getenv('NETBIRD_TEST_CONTAINER') !== '1' || !is_file('/.dockerenv')) {
    fwrite(STDERR, "Run this test in the documented disposable Docker container.\n");
    exit(1);
}

$plugin = '/usr/local/emhttp/plugins/netbird';
require_once $plugin . '/include/common.php';
foreach ([Netbird\NETBIRD_BIN, Netbird\CFG_FILE, Netbird\RC_SCRIPT, Netbird\HTTP_SOCK, '/var/run/netbird.sock'] as $path) {
    if (file_exists($path)) {
        fwrite(STDERR, "Refusing to replace existing installation: $path\n");
        exit(1);
    }
}

$checks = 0;
$failures = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL $name: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n";
    }
}

function run(array $command, array $env = []): array
{
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $env));
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out, $err];
}

// A NetBird CLI with or without the ML-KEM flags (NB_TEST_MLKEM), recording calls.
$tmp = sys_get_temp_dir() . '/netbird-pq-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
putenv('NB_TEST_CALLS=' . $tmp . '/calls');
putenv('NB_TEST_STATUS=' . $tmp . '/status.json');
@mkdir(dirname(Netbird\NETBIRD_BIN), 0755, true);
file_put_contents(Netbird\NETBIRD_BIN, <<<'SH'
#!/bin/sh
printf '%s\n' "$*" >> "$NB_TEST_CALLS"
case "$1" in
    up)
        if [ "$2" = --help ]; then
            [ "${NB_TEST_MLKEM:-1}" = 1 ] && echo '      --enable-pq-mlkem   [Experimental] Enable the ML-KEM post-quantum key exchange.'
            echo '      --enable-rosenpass  [Experimental] Enable Rosenpass feature.'
        fi
        exit 0 ;;
    status) if [ "$2" = --json ]; then cat "$NB_TEST_STATUS"; else echo 'Management: Connected'; fi ;;
    down|profile) exit 0 ;;
    *) exit 1 ;;
esac
SH
);
chmod(Netbird\NETBIRD_BIN, 0700);
// One peer with a fresh post-quantum handshake, so the strict guard confirms.
file_put_contents($tmp . '/status.json', json_encode([
    'quantumResistance' => true, 'quantumResistancePermissive' => false,
    'mlkemEnabled' => true, 'mlkemStrict' => true,
    'peers' => ['total' => 1, 'details' => [[
        'status' => 'Connected', 'quantumResistance' => true,
        'lastWireguardHandshake' => gmdate('Y-m-d\TH:i:s\Z'),
    ]]],
], JSON_THROW_ON_ERROR));
mkdir(dirname(Netbird\CFG_FILE), 0700, true);
mkdir(dirname(Netbird\RC_SCRIPT), 0700, true);
file_put_contents(Netbird\RC_SCRIPT, "#!/bin/sh\nexit 0\n");
chmod(Netbird\RC_SCRIPT, 0700);
$socket = stream_socket_server('unix:///var/run/netbird.sock', $errno, $error);
if ($socket === false) {
    throw new RuntimeException($error);
}

$modes = [
    'off'                  => ['false', 'false', 'false', 'false'],
    'mlkem-permissive'     => ['false', 'false', 'true',  'false'],
    'mlkem-strict'         => ['false', 'false', 'true',  'true'],
    'rosenpass-permissive' => ['true',  'true',  'false', 'false'],
    'rosenpass-strict'     => ['true',  'false', 'false', 'false'],
];
// The post-quantum flags `up` should get for a choice, with and without ML-KEM support.
function pqFlags(string $mode, bool $mlkem): string
{
    global $modes;
    [$rp, $rpPermissive, $kem, $kemStrict] = $modes[$mode];
    if (!$mlkem && str_starts_with($mode, 'mlkem-')) {
        [$rp, $rpPermissive] = ['false', 'false'];
    }
    $flags = "--enable-rosenpass=$rp --rosenpass-permissive=$rpPermissive";
    return $mlkem ? "$flags --enable-pq-mlkem=$kem --pq-mlkem-strict=$kemStrict" : $flags;
}
function writeCfg(string $mode, string $enable = '1'): void
{
    $cfg = "ENABLE_NETBIRD=\"$enable\"\nMANAGE_DNS=\"0\"\n";
    foreach (Netbird\pqModeCfg($mode) as $key => $value) {
        $cfg .= "$key=\"$value\"\n";
    }
    file_put_contents(Netbird\CFG_FILE, $cfg);
}

// The `up` argument builder used by Connect and profile switching.
$upArgs = '$_SERVER["REQUEST_METHOD"] = "POST"; $_POST = ["action" => "none"]; ob_start(); '
    . 'include ' . var_export($plugin . '/include/action.php', true) . '; ob_end_clean(); '
    . 'echo implode(" ", array_slice(nb_up_args([]), 1));';
foreach ([true, false] as $mlkem) {
    foreach (array_keys($modes) as $mode) {
        writeCfg($mode);
        [$exit, $out, $err] = run(['php', '-r', $upArgs], ['NB_TEST_MLKEM' => $mlkem ? '1' : '0']);
        $name = $mode . ($mlkem ? '' : ' without ML-KEM support');
        check("$name up arguments ($err)", $out, '--disable-dns=true ' . pqFlags($mode, $mlkem));
    }
}

// The real apply script, reconnecting so it always runs `up`.
foreach ([true, false] as $mlkem) {
    foreach (array_keys($modes) as $mode) {
        writeCfg($mode);
        file_put_contents($tmp . '/calls', '');
        [$exit, $out, $err] = run(['timeout', '-k', '1', '60', 'bash', $plugin . '/scripts/apply.sh', 'default', 'reconnect'],
            ['NB_TEST_MLKEM' => $mlkem ? '1' : '0']);
        $name = $mode . ($mlkem ? '' : ' without ML-KEM support');
        check("$name apply exit (" . trim($err) . ')', $exit, 0);
        $result = json_decode((string) file_get_contents(Netbird\RESULT_FILE), true);
        check("$name apply success", [$result['ok'] ?? null, $result['message'] ?? null], [true, 'connected']);
        $ups = array_values(array_filter(explode("\n", (string) file_get_contents($tmp . '/calls')),
            static fn (string $call): bool => str_starts_with($call, 'up ') && $call !== 'up --help'));
        check("$name apply up arguments", $ups, ['up ' . pqFlags($mode, $mlkem) . ' --disable-dns=true']);
    }
}

// The daemon startup environment block: the GUI owns the ML-KEM mode.
$rc = (string) file_get_contents(dirname(__DIR__) . '/src/usr/local/etc/rc.d/rc.netbird');
$begin = strpos($rc, '    # The ML-KEM post-quantum mode is a profile setting');
$end = strpos($rc, '    # Lazy connections are a daemon environment override', (int) $begin);
check('startup environment block found', $begin !== false && $end !== false, true);
$block = substr($rc, (int) $begin, (int) $end - (int) $begin);
[$exit, $out] = run(['sh', '-c', $block . "\nphp -r 'echo json_encode([getenv(\"NB_ENABLE_PQ_MLKEM\"), getenv(\"NB_PQ_MLKEM_STRICT\"), getenv(\"NB_PQ_MLKEM_LOG_LEVEL\")]);'"],
    ['NB_ENABLE_PQ_MLKEM' => 'off', 'NB_PQ_MLKEM_STRICT' => 'true', 'NB_PQ_MLKEM_LOG_LEVEL' => 'trace']);
check('inherited ML-KEM overrides are cleared, log level kept', json_decode($out, true), [false, false, 'trace']);
fclose($socket);

// The real save endpoint. Disabled saves only persist settings; their
// background apply just stops the stub service.
$save = '$_SERVER["REQUEST_METHOD"] = "POST"; $_POST = json_decode(getenv("NB_TEST_POST"), true); include '
    . var_export($plugin . '/include/action.php', true) . ';';
$basePost = ['action' => 'save', 'name' => 'default', 'ENABLE_NETBIRD' => '0'];
function saved(): string
{
    return Netbird\pqMode(Netbird\readCfg());
}
writeCfg('off', '0');
foreach (Netbird\PQ_MODES as $mode) {
    [$exit, $out, $err] = run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost + ['PQ_MODE' => $mode])]);
    check("save $mode exit: $err", $exit, 0);
    check("save $mode accepted", json_decode($out, true)['pending'] ?? null, true);
    check("save $mode persisted", saved(), $mode);
    $cfg = Netbird\readCfg();
    check("save $mode never turns both on", ($cfg['ENABLE_PQ_MLKEM'] ?? '0') !== '0' && ($cfg['ENABLE_ROSENPASS'] ?? '0') !== '0', false);
}
$before = file_get_contents(Netbird\CFG_FILE);
foreach (['bogus', 'mlkem', '$(touch /tmp/injected)', ['mlkem-strict']] as $invalid) {
    [, $out] = run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost + ['PQ_MODE' => $invalid])]);
    check('invalid choice rejected', json_decode($out, true)['type'] ?? null, 'error');
    check('invalid choice leaves config untouched', file_get_contents(Netbird\CFG_FILE), $before);
}
check('invalid input never evaluated', file_exists('/tmp/injected'), false);

// A save waits for the apply lock: the strict guard holds it while it may
// rewrite the post-quantum keys, and a save in that window must not be lost.
writeCfg('mlkem-strict', '0');
$before = file_get_contents(Netbird\CFG_FILE);
$held = fopen(Netbird\LOCK_FILE, 'c');
flock($held, LOCK_EX);
[, $out] = run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost + ['PQ_MODE' => 'rosenpass-strict'])]);
$busy = json_decode($out, true);
check('save while the guard holds the lock is refused', [$busy['busy'] ?? null, $busy['title'] ?? null], [true, 'NetBird busy']);
check('refused save leaves config untouched', file_get_contents(Netbird\CFG_FILE), $before);
flock($held, LOCK_UN);
fclose($held);
[, $out] = run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost + ['PQ_MODE' => 'rosenpass-strict'])]);
check('save goes through once the lock is free', [json_decode($out, true)['pending'] ?? null, saved()], [true, 'rosenpass-strict']);

// A NetBird without ML-KEM can't be switched to it, but keeps a saved choice.
writeCfg('off', '0');
[, $out] = run(['php', '-r', $save], ['NB_TEST_MLKEM' => '0', 'NB_TEST_POST' => json_encode($basePost + ['PQ_MODE' => 'mlkem-permissive'])]);
check('ML-KEM refused without support', json_decode($out, true)['title'] ?? null, 'ML-KEM unavailable');
check('refused ML-KEM is not saved', saved(), 'off');
writeCfg('mlkem-strict', '0');
[, $out] = run(['php', '-r', $save], ['NB_TEST_MLKEM' => '0', 'NB_TEST_POST' => json_encode($basePost + ['PQ_MODE' => 'mlkem-strict'])]);
check('unchanged ML-KEM saves without support', json_decode($out, true)['pending'] ?? null, true);
check('unchanged ML-KEM is kept', saved(), 'mlkem-strict');

// Forms from before the ML-KEM option post only ENABLE_ROSENPASS.
foreach ([['off', '1', 'rosenpass-strict'], ['mlkem-strict', 'permissive', 'rosenpass-permissive'],
    ['mlkem-permissive', '0', 'mlkem-permissive'], ['rosenpass-strict', '0', 'off'], ['rosenpass-strict', 'bogus', 'off']]
    as [$was, $legacy, $expected]) {
    writeCfg($was, '0');
    run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost + ['ENABLE_ROSENPASS' => $legacy])]);
    check("older form posting Rosenpass $legacy over $was", saved(), $expected);
}
writeCfg('mlkem-strict', '0');
run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost)]);
check('form without either field keeps the saved choice', saved(), 'mlkem-strict');

echo "$checks checks, $failures failures\n";
exit($failures > 0 ? 1 : 0);
