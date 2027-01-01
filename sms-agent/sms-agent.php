<?php

/**
 * Standalone SMS agent: runs on a laptop on the same network as the phone, fetches waiting SMS
 * from the booking site, sends each one through the phone and reports back. The phone's address
 * comes from the site (General Settings → Messaging), so it is changed there, not here.
 * Needs only the PHP CLI with curl. See README.md.
 */

declare(strict_types=1);

function log_line(string $message): void
{
    $line = '['.date('Y-m-d H:i:s').'] '.$message.PHP_EOL;
    file_put_contents(__DIR__.'/agent.log', $line, FILE_APPEND);
    echo $line;
}

function stop(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

/** @return array{status: int, body: string, error: string, connected: bool} */
function request(string $method, string $url, ?array $json = null, ?string $token = null): array
{
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer '.$token;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($json !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    $body = curl_exec($ch);

    return [
        'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'body' => is_string($body) ? $body : '',
        'error' => curl_error($ch),
        'connected' => curl_getinfo($ch, CURLINFO_CONNECT_TIME) > 0,
    ];
}

/** The shape of the phone's answer, for the log: never its full text, which may repeat the message. */
function describe(string $raw, array $body, string $status): string
{
    return $body === []
        ? 'something that is not JSON ('.strlen($raw).' bytes)'
        : 'status "'.substr($status, 0, 40).'" with fields '.implode(', ', array_keys($body));
}

/** Send one message through the phone. @return array{status: string, error?: string, reference?: string} */
function send_sms(array $sms): array
{
    $answer = request('POST', $sms['phone_url'].'/send-sms', ['id' => (string) $sms['id'], 'to' => $sms['to'], 'message' => $sms['message']]);

    if (! $answer['connected']) {
        return ['status' => 'retry', 'error' => "Could not reach the phone at {$sms['phone_url']}: {$answer['error']}"];
    }

    // Connected, but no answer: it may have gone out, so it is not sent again.
    if ($answer['status'] === 0) {
        return ['status' => 'unknown', 'error' => 'The phone did not answer: '.$answer['error']];
    }

    $body = json_decode($answer['body'], true);
    $body = is_array($body) ? $body : [];
    $status = is_scalar($body['status'] ?? null) ? (string) $body['status'] : '';
    $error = $body['error'] ?? null;

    // Some versions of the app do not answer "sent" as their page says, so a 200 that reports no
    // failure counts. A web page does not: another device may have taken over the phone's address.
    if ($answer['status'] === 200 && strtolower($status) !== 'failed' && ! $error && ! str_starts_with(ltrim($answer['body']), '<')) {
        if ($status !== 'sent') {
            log_line("Message {$sms['id']}: taken as sent, the phone answered ".describe($answer['body'], $body, $status));
        }

        return ['status' => 'sent', 'reference' => is_scalar($body['id'] ?? null) ? (string) $body['id'] : ''];
    }

    $reason = is_string($error) && $error !== '' ? $error : "HTTP {$answer['status']}, ".describe($answer['body'], $body, $status);

    return ['status' => 'failed', 'error' => 'The phone did not send the message: '.$reason];
}

if (! extension_loaded('curl')) {
    stop('The PHP "curl" extension is not enabled.');
}

$config = is_file(__DIR__.'/config.ini') ? parse_ini_file(__DIR__.'/config.ini') : false;
if ($config === false) {
    stop('Missing or unreadable config.ini: copy config.example.ini to config.ini and fill it in.');
}

$baseUrl = rtrim((string) ($config['CLOUD_BASE_URL'] ?? ''), '/');
$token = (string) ($config['API_TOKEN'] ?? '');
$interval = max(2, (int) ($config['POLL_INTERVAL_SECONDS'] ?? 5));

if ($baseUrl === '' || $token === '') {
    stop('config.ini is missing CLOUD_BASE_URL or API_TOKEN.');
}

// The token and the messages must not cross the internet unencrypted.
if (! preg_match('#^(https://|http://(localhost|127\.0\.0\.1)(:|/|$))#i', $baseUrl)) {
    stop('CLOUD_BASE_URL must start with https://');
}

log_line("SMS agent started. Asking {$baseUrl} every {$interval}s.");

while (true) {
    $answer = request('GET', $baseUrl.'/sms-agent/messages/next', token: $token);
    $sms = $answer['status'] === 200 ? json_decode($answer['body'], true) : null;

    if (! isset($sms['id'], $sms['phone_url'], $sms['to'], $sms['message'])) {
        if ($answer['status'] !== 204) {
            log_line(match ($answer['status']) {
                0 => 'Could not reach the site: '.$answer['error'],
                401 => 'The site refused the token: check API_TOKEN in config.ini.',
                default => "Unexpected answer from the site (HTTP {$answer['status']}).",
            });
        }
        sleep($interval);

        continue;
    }

    $result = send_sms($sms);
    log_line("Message {$sms['id']}: {$result['status']}".(isset($result['error']) ? ' - '.$result['error'] : ''));

    // The site marks a message "unknown" after two minutes without a report, so keep trying for a while.
    for ($try = 1; $try <= 5; $try++) {
        $ack = request('POST', "{$baseUrl}/sms-agent/messages/{$sms['id']}/ack", $result, $token);
        if ($ack['status'] === 200) {
            break;
        }
        log_line("Message {$sms['id']}: could not report back (HTTP {$ack['status']} {$ack['error']}), try {$try} of 5.");
        sleep(3);
    }

    if ($result['status'] === 'retry') {
        sleep($interval);
    }
}
