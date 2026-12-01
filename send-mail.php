<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  http_response_code(405);
  echo json_encode(['success' => 'false', 'message' => 'Send the form to submit a message.']);
  exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
  $data = $_POST;
}

function header_text(string $value): string {
  return trim(str_replace(["\r", "\n", '<', '>', '"'], ' ', $value));
}

$name = header_text((string)($data['name'] ?? ''));
$email = header_text((string)($data['email'] ?? ''));
$subject = header_text((string)($data['subject'] ?? ''));
$message = trim((string)($data['message'] ?? ''));

if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $subject === '' || strlen($message) < 12) {
  http_response_code(400);
  echo json_encode(['success' => 'false', 'message' => 'Please complete every field with a valid email and a short message.']);
  exit;
}

if (strlen($name) > 200 || strlen($subject) > 200 || strlen($message) > 8000) {
  http_response_code(400);
  echo json_encode(['success' => 'false', 'message' => 'That message is too long.']);
  exit;
}

$config = require __DIR__ . '/mail-config.php';
$sent = false;
$error = 'The message could not be delivered. Please email info@obik.africa directly.';

if (($config['password'] ?? '') !== '') {
  try {
    smtp_send($config, $subject, $message, $name, $email);
    $sent = true;
  } catch (Throwable $e) {
    $error = 'The OBIK mail server did not accept the message. Check the mailbox password in mail-config.php.';
  }
} else {
  $headers = implode("\r\n", [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: OBIK <' . $config['from'] . '>',
    'Reply-To: ' . $name . ' <' . $email . '>',
  ]);
  $sent = @mail($config['to'], $subject, $message, $headers, '-f ' . $config['from']);
  if (!$sent) {
    $error = 'Put the info@obik.africa mailbox password in mail-config.php on the server, then send the form again.';
  }
}

if (!$sent) {
  http_response_code(502);
  echo json_encode(['success' => 'false', 'message' => $error]);
  exit;
}

echo json_encode(['success' => 'true']);

function smtp_read($fp): string {
  $response = '';
  while (($line = fgets($fp, 515)) !== false) {
    $response .= $line;
    if (isset($line[3]) && $line[3] === ' ') {
      break;
    }
  }
  return $response;
}

function smtp_expect($fp, array $codes): string {
  $response = smtp_read($fp);
  $code = (int)substr($response, 0, 3);
  if (!in_array($code, $codes, true)) {
    throw new RuntimeException('Mail server rejected the message.');
  }
  return $response;
}

function smtp_cmd($fp, string $command, array $codes): string {
  fwrite($fp, $command . "\r\n");
  return smtp_expect($fp, $codes);
}

function smtp_send(array $config, string $subject, string $body, string $replyName, string $replyEmail): void {
  $socket = stream_socket_client(
    'ssl://' . $config['host'] . ':' . (int)$config['port'],
    $errno,
    $errstr,
    20,
    STREAM_CLIENT_CONNECT,
    stream_context_create([
      'ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
      ],
    ])
  );
  if (!$socket) {
    throw new RuntimeException($errstr !== '' ? $errstr : 'Could not reach the mail server.');
  }

  stream_set_timeout($socket, 20);
  smtp_expect($socket, [220]);
  smtp_cmd($socket, 'EHLO obik.africa', [250]);
  smtp_cmd($socket, 'AUTH LOGIN', [334]);
  smtp_cmd($socket, base64_encode($config['username']), [334]);
  smtp_cmd($socket, base64_encode($config['password']), [235]);
  smtp_cmd($socket, 'MAIL FROM:<' . $config['from'] . '>', [250]);
  smtp_cmd($socket, 'RCPT TO:<' . $config['to'] . '>', [250, 251]);
  smtp_cmd($socket, 'DATA', [354]);

  $lines = preg_split("/\r\n|\n|\r/", $body);
  $stuffed = [];
  foreach ($lines as $line) {
    $stuffed[] = (isset($line[0]) && $line[0] === '.') ? '.' . $line : $line;
  }

  $payload = implode("\r\n", [
    'From: OBIK <' . $config['from'] . '>',
    'To: ' . $config['to'],
    'Reply-To: ' . $replyName . ' <' . $replyEmail . '>',
    'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    '',
    implode("\r\n", $stuffed),
  ]);

  fwrite($socket, $payload . "\r\n.\r\n");
  smtp_expect($socket, [250]);
  smtp_cmd($socket, 'QUIT', [221]);
  fclose($socket);
}
