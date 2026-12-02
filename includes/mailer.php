<?php
// includes/mailer.php
// Sends the OTP verification email using PHPMailer.
//
// Install PHPMailer with ONE of these:
//   1) Composer (recommended), from the project root:  composer require phpmailer/phpmailer
//   2) Manual: download PHPMailer and place its "src" folder at includes/PHPMailer/src/
//      (it must contain PHPMailer.php, SMTP.php and Exception.php)

require_once __DIR__ . '/mail_config.php';

function send_otp_email($toEmail, $toName, $otp, $purpose = 'register')
{
    // Dev mode: log the code instead of sending an email.
    if (OTP_DEV_MODE) {
        error_log("[ScholArchive DEV MODE] OTP for {$toEmail}: {$otp}");
        return true;
    }

    // Load PHPMailer (Composer first, then the manual folder).
    $autoload = __DIR__ . '/../vendor/autoload.php';

    // Manual install: accept either includes/PHPMailer/src/ or includes/PHPMailer/
    $manualDir = null;
    if (file_exists(__DIR__ . '/PHPMailer/src/PHPMailer.php')) {
        $manualDir = __DIR__ . '/PHPMailer/src';
    } elseif (file_exists(__DIR__ . '/PHPMailer/PHPMailer.php')) {
        $manualDir = __DIR__ . '/PHPMailer';
    }

    if (file_exists($autoload)) {
        require_once $autoload;
    } elseif ($manualDir !== null) {
        require_once $manualDir . '/Exception.php';
        require_once $manualDir . '/PHPMailer.php';
        require_once $manualDir . '/SMTP.php';
    } else {
        error_log('[ScholArchive] PHPMailer was not found. Install it with Composer or place it in includes/PHPMailer/.');
        return false;
    }

    $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
    $minutes  = 10;

    // Wording depends on why the code is being sent.
    $isReset = ($purpose === 'reset');
    $subject = $isReset ? 'Your ScholArchive password reset code' : 'Your ScholArchive verification code';
    $intro   = $isReset
        ? 'Use the code below to reset your password:'
        : 'Use the code below to verify your email address and finish creating your account:';
    $outro   = $isReset
        ? 'If you did not request a password reset, you can ignore this email. Your password will not change.'
        : 'If you did not try to register, you can ignore this email.';
    $label   = $isReset ? 'password reset' : 'verification';

    $html = '
    <div style="font-family:Arial,Helvetica,sans-serif;max-width:480px;margin:0 auto;padding:24px;color:#0f172a;">
        <h2 style="margin:0 0 8px;color:#1a01b6;">ScholArchive</h2>
        <p style="margin:0 0 16px;">Hi ' . $safeName . ',</p>
        <p style="margin:0 0 16px;">' . $intro . '</p>
        <div style="font-size:34px;font-weight:800;letter-spacing:10px;text-align:center;background:#f3f3ff;border-radius:12px;padding:18px 0;color:#1a01b6;">' . $otp . '</div>
        <p style="margin:16px 0 0;font-size:13px;color:#64779b;">This code expires in ' . $minutes . ' minutes. ' . $outro . '</p>
        <p style="margin:16px 0 0;font-size:13px;color:#64779b;">Never share this code with anyone.</p>
    </div>';

    $text = "Hi {$toName},\n\nYour ScholArchive {$label} code is: {$otp}\n\n"
          . "It expires in {$minutes} minutes. {$outro}\n"
          . "Never share this code with anyone.";

    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = MAIL_ENCRYPTION;
        $mail->Port       = MAIL_PORT;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(MAIL_FROM_EMAIL, MAIL_FROM_NAME);
        $mail->addAddress($toEmail, $toName);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html;
        $mail->AltBody = $text;

        $mail->send();
        return true;
    } catch (\Throwable $e) {
        error_log('[ScholArchive] OTP email failed: ' . $e->getMessage());
        return false;
    }
}