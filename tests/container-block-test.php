<?php
// Installs stubs at Unraid paths. Run only in the documented disposable container.
if (getenv('NETBIRD_TEST_CONTAINER') !== '1' || !is_file('/.dockerenv')) {
    fwrite(STDERR, "Run this test in the documented disposable Docker container.\n");
    exit(1);
}

$plugin = '/usr/local/emhttp/plugins/netbird';
require_once $plugin . '/include/common.php';
foreach ([Netbird\CFG_FILE, '/usr/local/sbin/iptables', '/usr/local/sbin/ip6tables'] as $path) {
    if (file_exists($path)) {
        throw new RuntimeException("Refusing to replace existing installation: $path");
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

// Fake iptables: one JSON file per command, {chain: [rule, ...]}.
$fake = <<<'STUB'
#!/usr/local/bin/php
<?php
$file = '/tmp/' . basename($argv[0]) . '.json';
$chains = is_file($file) ? json_decode(file_get_contents($file), true) : ['FORWARD' => ['-j EXISTING']];
$args = array_slice($argv, 1);
if (array_splice($args, 0, 4) !== ['-w', '10', '-t', 'mangle']) { exit(2); }
$op = array_shift($args);
$chain = array_shift($args);
if (getenv('NB_TEST_FAIL') === $op) { exit(4); }
if (getenv('NB_TEST_NO_TABLE') === basename($argv[0])) { exit(3); }
if ($op === '-S' && $chain === null) {
    foreach (array_keys($chains) as $name) { echo $name === 'FORWARD' ? "-P FORWARD ACCEPT\n" : "-N $name\n"; }
    exit(0);
}
if ($op === '-N') {
    if (isset($chains[$chain])) { exit(1); }
    $chains[$chain] = [];
} elseif (!isset($chains[$chain])) {
    exit(1);
}
if ($op === '-I') { array_shift($args); }
$rule = implode(' ', $args);
$at = array_search($rule, $chains[$chain], true);
switch ($op) {
    case '-S': case '-N': break;
    case '-C': exit($at === false ? 1 : 0);
    case '-A': $chains[$chain][] = $rule; break;
    case '-I': array_unshift($chains[$chain], $rule); break;
    case '-D': if ($at === false) { exit(1); } array_splice($chains[$chain], $at, 1); break;
    case '-F': $chains[$chain] = []; break;
    case '-X': if ($chains[$chain] !== [] || str_contains(json_encode($chains), "-j $chain\"")) { exit(1); } unset($chains[$chain]); break;
    default: exit(2);
}
file_put_contents($file, json_encode($chains));
STUB;
foreach (['iptables', 'ip6tables'] as $name) {
    @mkdir('/usr/local/sbin', 0755, true);
    file_put_contents("/usr/local/sbin/$name", $fake);
    chmod("/usr/local/sbin/$name", 0755);
}
mkdir(dirname(Netbird\CFG_FILE), 0700, true);

function block(string $cfg, array $args = [], array $env = []): int
{
    file_put_contents(Netbird\CFG_FILE, $cfg);
    return run(array_merge(['sh', '/usr/local/emhttp/plugins/netbird/scripts/container-block.sh'], $args), $env)[0];
}
function rules(string $name = 'iptables'): ?array
{
    $file = "/tmp/$name.json";
    return is_file($file) ? json_decode(file_get_contents($file), true) : null;
}

$on = "ENABLE_NETBIRD=\"1\"\nBLOCK_CONTAINERS=\"1\"\n";
$off = "ENABLE_NETBIRD=\"1\"\nBLOCK_CONTAINERS=\"0\"\n";
$jump = '-o wt0 -j NB-UNRAID-BLOCK';
$blocked = [
    'FORWARD'         => [$jump, '-j EXISTING'],
    'NB-UNRAID-BLOCK' => [
        '-i docker0 -m conntrack --ctstate NEW -j DROP',
        '-i br-+ -m conntrack --ctstate NEW -j DROP',
    ],
];
$clean = ['FORWARD' => ['-j EXISTING']];

check('config without the key exits cleanly', block("ENABLE_NETBIRD=\"1\"\n"), 0);
check('config without the key adds nothing', rules(), null);
check('failed insert is reported', block($on, [], ['NB_TEST_FAIL' => '-I']), 1);
check('retry after a failure', block($on), 0);
check('rules added', rules(), $blocked);
if (is_file('/proc/net/if_inet6')) {
    check('IPv6 rules added', rules('ip6tables'), $blocked);
}
check('repeat exits cleanly', block($on), 0);
check('repeat adds no duplicates', rules(), $blocked);
file_put_contents('/tmp/iptables.json', json_encode(['FORWARD' => ['-j EXISTING'], 'NB-UNRAID-BLOCK' => []]));
block($on);
check('missing rules repaired', rules(), $blocked);
check('turning off exits cleanly', block($off), 0);
check('turning off removes only our rules', rules(), $clean);
block($on);
block("ENABLE_NETBIRD=\"0\"\nBLOCK_CONTAINERS=\"1\"\n");
check('disabling NetBird removes the rules', rules(), $clean);
block($on);
block($on, ['remove']);
check('plugin removal removes the rules', rules(), $clean);

foreach (['-S', '-D', '-F', '-X'] as $op) {
    block($on);
    check("failed $op on removal is reported", block($off, [], ['NB_TEST_FAIL' => $op]), 1);
    check("retry after failed $op", block($off), 0);
    check("retry after failed $op removes the rules", rules(), $clean);
}

// A kernel without the IPv6 mangle table must not break saving with the block
// off, but turning the block on must not claim success.
if (is_file('/proc/net/if_inet6')) {
    check('missing IPv6 table is fine when off', block($off, [], ['NB_TEST_NO_TABLE' => 'ip6tables']), 0);
    check('missing IPv6 table is reported when on', block($on, [], ['NB_TEST_NO_TABLE' => 'ip6tables']), 1);
    block($off);
}

// A run that waits for the lock must use the settings saved while it waited.
block($off);
$lock = fopen('/var/run/netbird-container-block.lock', 'c');
flock($lock, LOCK_EX);
$waiting = proc_open(['sh', $plugin . '/scripts/container-block.sh'], [], $pipes);
usleep(500000);
check('second run waits for the lock', proc_get_status($waiting)['running'], true);
file_put_contents(Netbird\CFG_FILE, $on);
flock($lock, LOCK_UN);
fclose($lock);
check('waiting run succeeds', proc_close($waiting), 0);
check('waiting run applies the latest settings', rules(), $blocked);

// The real apply script, disabling NetBird.
file_put_contents(Netbird\CFG_FILE, "ENABLE_NETBIRD=\"0\"\nBLOCK_CONTAINERS=\"1\"\n");
$apply = ['bash', $plugin . '/scripts/apply.sh', 'default'];
check('failed cleanup on disable fails the apply', run($apply, ['NB_TEST_FAIL' => '-F'])[0], 1);
check('failed cleanup on disable is shown', Netbird\readApplyResult()['ok'] ?? null, false);
check('disable succeeds on retry', run($apply)[0], 0);
check('disable success is shown', Netbird\readApplyResult()['ok'] ?? null, true);
check('disable removes the rules', rules(), $clean);

// The real save endpoint. Its background apply.sh runs with NetBird disabled.
$save = '$_SERVER["REQUEST_METHOD"] = "POST"; $_POST = json_decode(getenv("NB_TEST_POST"), true); include ' . var_export($plugin . '/include/action.php', true) . ';';
$basePost = ['action' => 'save', 'name' => 'default', 'ENABLE_NETBIRD' => '0'];
foreach (['0', '1'] as $value) {
    [$exit, $out, $err] = run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost + ['BLOCK_CONTAINERS' => $value])]);
    check("save $value accepted: $err", json_decode($out, true)['pending'] ?? null, true);
    check("save $value persisted", Netbird\readCfg()['BLOCK_CONTAINERS'] ?? null, $value);
}
run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost)]);
check('older form preserves the setting', Netbird\readCfg()['BLOCK_CONTAINERS'], '1');
$before = file_get_contents(Netbird\CFG_FILE);
foreach (['yes', '$(touch /tmp/injected)', ['1']] as $invalid) {
    [$exit, $out] = run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost + ['BLOCK_CONTAINERS' => $invalid])]);
    check('invalid value rejected', json_decode($out, true)['type'] ?? null, 'error');
    check('invalid value leaves config untouched', file_get_contents(Netbird\CFG_FILE), $before);
}
file_put_contents(Netbird\CFG_FILE, "ENABLE_NETBIRD=\"0\"\n");
run(['php', '-r', $save], ['NB_TEST_POST' => json_encode($basePost)]);
check('older config and form default to off', Netbird\readCfg()['BLOCK_CONTAINERS'], '0');

echo "$checks checks, $failures failures\n";
exit($failures === 0 ? 0 : 1);
