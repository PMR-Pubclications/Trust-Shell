<?php
declare(strict_types=1);

function trust_shell_mute_and_exit(): never
{
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    exit(1);
}

function trust_shell_delete_tree(string $dir): void
{
    if ($dir === '' || $dir === '/' || !is_dir($dir)) {
        return;
    }

    $items = scandir($dir);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            trust_shell_delete_tree($path);
        }
    }

    @rmdir($dir);
}

function trust_shell_self_destruct(string $shellRoot): never
{
    $realShell = realpath($shellRoot);
    if ($realShell !== false && $realShell !== '/' && is_dir($realShell)) {
        trust_shell_delete_tree($realShell);
    }
    trust_shell_mute_and_exit();
}

function enforce_trust_shell_gate(
    string $shellRoot,
    string $manifestPath,
    string $attestationJson,
    string $integrityKey,
    string $attestationKey,
    int $maxAgeSeconds = 300
): void {
    if ($integrityKey === '' || $attestationKey === '') {
        trust_shell_mute_and_exit();
    }

    // 1. Verify TrustShell file integrity first; delete entire TrustShell codebase on tamper
    $realShell = realpath($shellRoot);
    if ($realShell === false || !is_dir($realShell) || !is_file($manifestPath) || !is_readable($manifestPath)) {
        trust_shell_self_destruct($shellRoot);
    }

    $manifestRaw = file_get_contents($manifestPath);
    $manifest = $manifestRaw !== false ? json_decode($manifestRaw, true) : null;
    if (
        !is_array($manifest)
        || empty($manifest['signature']) || !is_string($manifest['signature'])
        || empty($manifest['files']) || !is_array($manifest['files'])
    ) {
        trust_shell_self_destruct($shellRoot);
    }

    $filesForSigning = $manifest['files'];
    ksort($filesForSigning, SORT_STRING);
    $canonicalFiles = json_encode($filesForSigning, JSON_UNESCAPED_SLASHES);
    $expectedManifestSig = hash_hmac('sha256', (string) $canonicalFiles, $integrityKey);
    if (!hash_equals(strtolower($expectedManifestSig), strtolower($manifest['signature']))) {
        trust_shell_self_destruct($shellRoot);
    }

    foreach ($manifest['files'] as $relPath => $expectedHash) {
        if (!is_string($relPath) || !is_string($expectedHash)) {
            trust_shell_self_destruct($shellRoot);
        }
        $target = realpath($realShell . DIRECTORY_SEPARATOR . $relPath);
        if ($target === false || !str_starts_with($target, $realShell . DIRECTORY_SEPARATOR) || !is_file($target)) {
            trust_shell_self_destruct($shellRoot);
        }
        $actualHash = hash_file('sha256', $target);
        if ($actualHash === false || !hash_equals(strtolower($expectedHash), strtolower($actualHash))) {
            trust_shell_self_destruct($shellRoot);
        }
    }

    // 2. Verify signed attestation relayed from WardenBot / TrustMain / BankerBot
    if ($attestationJson === '') {
        trust_shell_mute_and_exit();
    }

    $payload = json_decode($attestationJson, true);
    if (!is_array($payload)) {
        trust_shell_mute_and_exit();
    }

    $providedSig = $payload['signature'] ?? null;
    $requestId = $payload['request_id'] ?? null;
    $status = $payload['status'] ?? null;
    $currency = strtoupper((string) ($payload['currency'] ?? 'USD'));
    $source = (string) ($payload['source'] ?? 'wardenbot->trustmain->bankerbot');

    if (!is_string($providedSig) || !is_string($requestId) || trim($requestId) === '') {
        trust_shell_mute_and_exit();
    }
    if (!isset($payload['amount']) || !isset($payload['timestamp']) || !is_numeric($payload['amount']) || !is_numeric($payload['timestamp'])) {
        trust_shell_mute_and_exit();
    }

    $amount = round((float) $payload['amount'], 2);
    $tsNum = (float) $payload['timestamp'];
    $now = microtime(true);

    if ($tsNum > ($now + 30.0) || ($now - $tsNum) > $maxAgeSeconds) {
        trust_shell_mute_and_exit();
    }
    if ($status !== 'PAID' || $currency !== 'USD' || abs($amount - 200.0) >= 0.005) {
        trust_shell_mute_and_exit();
    }

    $unsignedFields = [
        'amount' => $amount,
        'currency' => $currency,
        'request_id' => $requestId,
        'source' => $source,
        'status' => $status,
        'timestamp' => $tsNum,
    ];
    ksort($unsignedFields, SORT_STRING);
    $canonicalMsg = json_encode($unsignedFields, JSON_UNESCAPED_SLASHES);
    $expectedSig = hash_hmac('sha256', (string) $canonicalMsg, $attestationKey);

    if (!hash_equals(strtolower($expectedSig), strtolower($providedSig))) {
        trust_shell_mute_and_exit();
    }
}
