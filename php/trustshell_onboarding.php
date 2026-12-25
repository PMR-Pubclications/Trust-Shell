$cmd = [
    'python3',
    '/opt/trust-shell/gui/submit_wiring_bridge.py',
    '--bridge-url',
    getenv('TRUSTSHELL_BRIDGE_URL') ?: 'http://127.0.0.1:8765/api/v1/bridge/wiring',
];
$proc = proc_open($cmd, [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes);
fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR));
fclose($pipes[0]);
$raw = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($proc);
