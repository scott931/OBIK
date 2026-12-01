<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
  http_response_code(404);
  exit;
}

return [
  'host' => 'mail.obik.africa',
  'port' => 465,
  'username' => 'info@obik.africa',
  'password' => '',
  'from' => 'info@obik.africa',
  'to' => 'info@obik.africa',
];
