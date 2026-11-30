<?php

/*
 * A one-connection SMTP server for KindleTest, with STARTTLS on a test
 * certificate: php tests/fake-smtp.php <mode> <cert+key.pem> <record.json> [port]
 * It prints its port, serves one client and writes what it saw to the record.
 * Modes: ok, auth-fail, no-starttls, drop-during-data, reject-message.
 */

declare(strict_types=1);

[, $mode, $pem, $recordPath] = $argv;
$port = (int) ($argv[4] ?? 0);
$context = stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false, 'allow_self_signed' => true]]);
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1), "\n";
fflush(STDOUT);

$record = ['commands' => [], 'username' => null, 'password' => null, 'tls' => false, 'message' => null];
$save = static function () use (&$record, $recordPath): void {
    file_put_contents($recordPath, json_encode($record));
};
$client = @stream_socket_accept($server, 15);
if ($client === false) {
    $save();
    exit(0);
}
stream_set_timeout($client, 15);
$say = static function (string $line) use ($client): void {
    fwrite($client, $line . "\r\n");
};
$read = static function () use ($client): ?string {
    $line = fgets($client);
    return $line === false ? null : rtrim($line, "\r\n");
};

$say('220 fake.test ESMTP');
while (($line = $read()) !== null) {
    $verb = strtoupper((string) strtok($line, ' '));
    $record['commands'][] = $verb === 'AUTH' ? $line : $verb;
    switch ($verb) {
        case 'EHLO':
            $say('250-fake.test');
            if ($record['tls']) {
                $say('250 AUTH PLAIN LOGIN');
            } elseif ($mode === 'no-starttls') {
                $say('250 AUTH LOGIN');
            } else {
                $say('250 STARTTLS');
            }
            break;
        case 'STARTTLS':
            $say('220 Go ahead');
            if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                $save();
                exit(0);
            }
            $record['tls'] = true;
            break;
        case 'AUTH':
            $say('334 VXNlcm5hbWU6');
            $record['username'] = base64_decode((string) $read());
            $say('334 UGFzc3dvcmQ6');
            $record['password'] = base64_decode((string) $read());
            $say($mode === 'auth-fail' ? '535 5.7.8 Username and Password not accepted' : '235 2.7.0 Accepted');
            break;
        case 'MAIL':
        case 'RCPT':
            $say('250 OK');
            break;
        case 'DATA':
            $say('354 Go ahead');
            $message = [];
            while (($data = $read()) !== null && $data !== '.') {
                if ($mode === 'drop-during-data') {
                    $save();
                    fclose($client);
                    exit(0);
                }
                $message[] = str_starts_with($data, '..') ? substr($data, 1) : $data;
            }
            $record['message'] = implode("\r\n", $message);
            $say($mode === 'reject-message' ? '554 5.7.1 Message refused' : '250 2.0.0 Queued');
            break;
        case 'QUIT':
            $say('221 Bye');
            $save();
            exit(0);
        default:
            $say('502 Unknown');
    }
}
$save();
