<?php

declare(strict_types=1);

/** Read-only support mailbox transport using the OS Python standard library. */
function llama_support_imap_ready(array $config): bool
{
    return !empty($config['support_imap_enabled'])
        && !empty($config['support_imap_password'])
        && strtolower((string) ($config['support_imap_username'] ?? '')) === 'support@llamascout.com';
}

function llama_support_imap_available(): bool
{
    return function_exists('proc_open')
        && is_executable('/usr/bin/python3')
        && is_readable(__DIR__ . '/support-imap-worker.py');
}

function llama_support_imap_close(?object $session): void
{
    if ($session === null) return;
    foreach ($session->pipes as $pipe) {
        if (is_resource($pipe)) fclose($pipe);
    }
    if (is_resource($session->process)) {
        @proc_terminate($session->process);
        @proc_close($session->process);
    }
}

function llama_support_imap_rpc(object $session, array $message): array
{
    $input = json_encode($message, JSON_THROW_ON_ERROR) . "\n";
    $remaining = $input;
    while ($remaining !== '') {
        $written = @fwrite($session->pipes[0], $remaining);
        if (!$written) throw new RuntimeException('Support inbox worker could not receive a request.');
        $remaining = substr($remaining, $written);
    }
    @fflush($session->pipes[0]);
    // A single message is capped at 24 MB before parsing; allow base64 overhead.
    $response = @fgets($session->pipes[1], 36 * 1024 * 1024);
    if (!is_string($response) || !str_ends_with($response, "\n")) {
        throw new RuntimeException('Support inbox worker timed out or returned an incomplete response.');
    }
    try {
        $result = json_decode($response, true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        throw new RuntimeException('Support inbox worker returned invalid data.');
    }
    if (!is_array($result) || empty($result['ok'])) {
        throw new RuntimeException('Read-only support inbox request failed. Check the configured app password and mailbox availability.');
    }
    return $result;
}

function llama_support_imap_connect(array $config): object
{
    if (!llama_support_imap_ready($config)) {
        throw new RuntimeException('Support inbox IMAP is not configured in private/mail.php.');
    }
    if (!llama_support_imap_available()) {
        throw new RuntimeException('The isolated support inbox reader is unavailable on this server.');
    }

    $process = @proc_open(
        ['/usr/bin/python3', '-I', __DIR__ . '/support-imap-worker.py'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
        $pipes,
        __DIR__,
        ['PATH' => '/usr/bin:/bin']
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start the support inbox reader.');
    }
    $session = (object) ['process' => $process, 'pipes' => $pipes, 'validity' => 0];
    stream_set_timeout($pipes[1], 40);
    try {
        $result = llama_support_imap_rpc($session, [
            'action' => 'connect',
            'username' => 'support@llamascout.com',
            'password' => (string) $config['support_imap_password'],
        ]);
        $session->validity = (int) ($result['validity'] ?? 0);
        if ($session->validity < 1) throw new RuntimeException('Unable to verify IMAP mailbox UID validity.');
        return $session;
    } catch (Throwable $e) {
        llama_support_imap_close($session);
        throw $e;
    }
}

function llama_support_imap_uid_validity(object $session): int
{
    return $session->validity;
}

function llama_support_imap_search(object $session, int $after, int $limit): array
{
    $result = llama_support_imap_rpc($session, [
        'action' => 'search', 'after' => max(0, $after), 'limit' => max(1, min(15, $limit)),
    ]);
    $uids = array_values(array_unique(array_map('intval', (array) ($result['uids'] ?? []))));
    sort($uids, SORT_NUMERIC);
    return array_values(array_filter($uids, static fn(int $uid): bool => $uid > $after));
}

function llama_support_imap_read(object $session, int $uid): array
{
    $result = llama_support_imap_rpc($session, ['action' => 'read', 'uid' => $uid]);
    $mail = $result['mail'] ?? null;
    if (!is_array($mail) || !isset($mail['files'], $mail['sender'], $mail['subject'], $mail['body'])) {
        throw new RuntimeException('Support inbox returned an incomplete message.');
    }
    $mail['sender'] = filter_var($mail['sender'], FILTER_VALIDATE_EMAIL) ? strtolower($mail['sender']) : '';
    $files = [];
    foreach (array_slice((array) $mail['files'], 0, 8) as $file) {
        $bytes = is_string($file['base64'] ?? null) ? base64_decode($file['base64'], true) : false;
        $files[] = [
            'name' => (string) ($file['name'] ?? 'attachment'),
            'bytes' => is_string($bytes) && strlen($bytes) <= 10 * 1024 * 1024 ? $bytes : null,
        ];
    }
    $mail['files'] = $files;
    return $mail;
}
