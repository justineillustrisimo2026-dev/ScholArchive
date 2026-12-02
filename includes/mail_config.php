<?php
// includes/mail_config.php
// Email settings used to send the OTP verification code.
// IMPORTANT: keep this file private. Do not upload it to a public repository.

// ---- SMTP server ----
// Gmail example: host smtp.gmail.com, port 587, encryption 'tls'.
// For Gmail you must use an "App Password" (Google Account > Security >
// 2-Step Verification > App passwords), NOT your normal Gmail password.
define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_ENCRYPTION', 'tls');                 // 'tls' (port 587) or 'ssl' (port 465)
define('MAIL_USERNAME', 'justineillustrisimo2022@gmail.com');  // the account that sends the code
define('MAIL_PASSWORD', 'ujbxejvktjxrnhla');     // 16-character app password

// ---- Sender shown to the student ----
define('MAIL_FROM_EMAIL', MAIL_USERNAME);
define('MAIL_FROM_NAME', 'ScholArchive');

// ---- Local testing ----
// When true, no email is sent. The code is written to the PHP error log
// instead, so you can test the flow without SMTP. MUST be false in production.
define('OTP_DEV_MODE', false);