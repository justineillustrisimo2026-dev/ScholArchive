<?php
// forgot_password.php
// Password reset with an email OTP:  1) enter email  ->  2) enter code  ->  3) set new password
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/mailer.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$pdo = get_db();

/* ---------- OTP settings ---------- */
const PR_OTP_TTL = 600;           // a code is valid for 10 minutes
const PR_RESET_WINDOW = 600;      // after the code is verified, 10 minutes to choose a new password
const PR_MAX_ATTEMPTS = 5;        // wrong guesses allowed per code
const PR_RESEND_COOLDOWN = 60;    // seconds between codes
const PR_MAX_RESENDS = 3;         // resends allowed per request

function pr_generate_otp()
{
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function pr_mask_email($email)
{
    $parts = explode('@', $email, 2);
    return substr($parts[0], 0, 2) . '***@' . ($parts[1] ?? '');
}

// The reset request that belongs to THIS browser session (never anyone else's).
function pr_load($pdo)
{
    if (empty($_SESSION['pr_id'])) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT * FROM password_reset_otps WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['pr_id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        unset($_SESSION['pr_id']);
        return null;
    }
    return $row;
}

function pr_clear($pdo)
{
    if (!empty($_SESSION['pr_id'])) {
        $pdo->prepare("DELETE FROM password_reset_otps WHERE id = ?")->execute([$_SESSION['pr_id']]);
    }
    unset($_SESSION['pr_id']);
}

function pr_find_user($pdo, $email)
{
    $stmt = $pdo->prepare("SELECT id, first_name FROM users WHERE email = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$email]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

$error = '';
$notice = $_SESSION['pr_notice'] ?? '';
unset($_SESSION['pr_notice']);
$emailValue = '';

// "Use a different email" link
if (isset($_GET['restart'])) {
    pr_clear($pdo);
    header('Location: forgot_password.php');
    exit();
}

$row = pr_load($pdo);
$action = ($_SERVER['REQUEST_METHOD'] === 'POST') ? ($_POST['action'] ?? 'request') : '';

/* =====================================================
   STEP 1: email the code
   The page answers the same way whether or not the email
   exists, so nobody can use it to discover registered emails.
   ===================================================== */
if ($action === 'request') {

    $email = trim($_POST['email'] ?? '');
    $emailValue = $email;

    if ($email === '') {
        $error = 'Please enter your registered email address.';

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please provide a valid email format.';

    } else {
        try {
            $now = time();

            // Housekeeping: remove stale rows.
            $pdo->prepare("DELETE FROM password_reset_otps WHERE expires_at < ?")->execute([$now - 86400]);

            if ($row && $row['email'] === $email && !$row['verified'] && $now - (int) $row['last_sent_at'] < PR_RESEND_COOLDOWN) {
                // Same person pressing the button again: keep their existing code.
                $_SESSION['pr_notice'] = 'If that email is registered, we sent a 6-digit code to ' . pr_mask_email($email) . '.';
                header('Location: forgot_password.php');
                exit();
            }

            // Anyone else's request for this email that is still cooling down.
            $recent = $pdo->prepare("SELECT id FROM password_reset_otps WHERE email = ? AND last_sent_at > ? LIMIT 1");
            $recent->execute([$email, $now - PR_RESEND_COOLDOWN]);

            if ($recent->fetch()) {
                $error = 'Please wait a minute before requesting another code.';

            } else {
                pr_clear($pdo);
                $row = null;

                $user = pr_find_user($pdo, $email);
                $otp = pr_generate_otp();

                // For an unknown email we still store a row (with a code nobody receives),
                // so the screens, timing and lockouts look identical.
                $hash = password_hash($user ? $otp : bin2hex(random_bytes(8)), PASSWORD_DEFAULT);

                $pdo->prepare("DELETE FROM password_reset_otps WHERE email = ?")->execute([$email]);
                $pdo->prepare("
                    INSERT INTO password_reset_otps
                        (email, otp_hash, attempts, resend_count, verified, last_sent_at, expires_at, created_at)
                    VALUES (?, ?, 0, 0, 0, ?, ?, ?)
                ")->execute([$email, $hash, $now, $now + PR_OTP_TTL, $now]);
                $newId = (int) $pdo->lastInsertId();

                if ($user && !send_otp_email($email, $user['first_name'], $otp, 'reset')) {
                    $pdo->prepare("DELETE FROM password_reset_otps WHERE id = ?")->execute([$newId]);
                    throw new Exception('We could not send the email right now. Please try again in a moment.');
                }

                $_SESSION['pr_id'] = $newId;
                $_SESSION['pr_notice'] = 'If that email is registered, we sent a 6-digit code to ' . pr_mask_email($email) . '.';
                header('Location: forgot_password.php');
                exit();
            }

        } catch (PDOException $e) {
            error_log($e->getMessage());
            $error = 'A database error occurred. Please try again.';

        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}

/* =====================================================
   STEP 2: check the code
   ===================================================== */
elseif ($action === 'verify') {

    if (!$row) {
        $error = 'Your reset session has expired. Please start again.';

    } elseif ((int) $row['verified'] === 1) {
        // Already verified: nothing to check, the page will show step 3.

    } elseif (time() > (int) $row['expires_at']) {
        $error = 'This code has expired. Please request a new one.';

    } elseif ((int) $row['attempts'] >= PR_MAX_ATTEMPTS) {
        $error = 'Too many incorrect attempts. Please request a new code.';

    } else {
        $code = preg_replace('/\D/', '', $_POST['otp'] ?? '');

        if (strlen($code) !== 6 || !password_verify($code, $row['otp_hash'])) {

            $pdo->prepare("UPDATE password_reset_otps SET attempts = attempts + 1 WHERE id = ?")
                ->execute([$row['id']]);

            $left = PR_MAX_ATTEMPTS - ((int) $row['attempts'] + 1);
            $error = $left > 0
                ? "Incorrect code. You have {$left} attempt" . ($left === 1 ? '' : 's') . ' left.'
                : 'Too many incorrect attempts. Please request a new code.';

        } else {
            // Correct code: unlock step 3 for this browser session only.
            $now = time();
            $pdo->prepare("UPDATE password_reset_otps SET verified = 1, expires_at = ? WHERE id = ?")
                ->execute([$now + PR_RESET_WINDOW, $row['id']]);

            $_SESSION['pr_notice'] = 'Code verified. Please create your new password.';
            header('Location: forgot_password.php');
            exit();
        }
    }
}

/* =====================================================
   RESEND: send a fresh code
   ===================================================== */
elseif ($action === 'resend') {

    if (!$row || (int) $row['verified'] === 1) {
        $error = 'Your reset session has expired. Please start again.';

    } elseif ((int) $row['resend_count'] >= PR_MAX_RESENDS) {
        $error = 'You have reached the maximum number of resends. Please start again with "Use a different email".';

    } else {
        $wait = (int) $row['last_sent_at'] + PR_RESEND_COOLDOWN - time();

        if ($wait > 0) {
            $error = "Please wait {$wait} second" . ($wait === 1 ? '' : 's') . ' before requesting another code.';

        } else {
            $user = pr_find_user($pdo, $row['email']);
            $otp = pr_generate_otp();
            $now = time();

            if ($user && !send_otp_email($row['email'], $user['first_name'], $otp, 'reset')) {
                $error = 'We could not send the email right now. Please try again in a moment.';

            } else {
                $hash = password_hash($user ? $otp : bin2hex(random_bytes(8)), PASSWORD_DEFAULT);

                $pdo->prepare("
                    UPDATE password_reset_otps
                    SET otp_hash = ?, attempts = 0, resend_count = resend_count + 1,
                        last_sent_at = ?, expires_at = ?
                    WHERE id = ?
                ")->execute([$hash, $now, $now + PR_OTP_TTL, $row['id']]);

                $_SESSION['pr_notice'] = 'If that email is registered, a new code has been sent to ' . pr_mask_email($row['email']) . '.';
                header('Location: forgot_password.php');
                exit();
            }
        }
    }
}

/* =====================================================
   STEP 3: save the new password
   ===================================================== */
elseif ($action === 'reset') {

    if (!$row) {
        $error = 'Your reset session has expired. Please start again.';

    } elseif ((int) $row['verified'] !== 1) {
        // The code has not been verified yet: refuse, but keep the pending request.
        $error = 'Please verify the code we emailed you first.';

    } elseif (time() > (int) $row['expires_at']) {
        $error = 'Your reset session has expired. Please start again.';
        pr_clear($pdo);
        $row = null;

    } else {
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirmPassword'] ?? '';
        $passwordPattern = '/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/';

        if ($password === '' || $confirmPassword === '') {
            $error = 'Please fill in both password fields.';

        } elseif (!preg_match($passwordPattern, $password)) {
            $error = 'Password must contain at least 8 characters, one uppercase letter, one lowercase letter, one number, and one special character.';

        } elseif ($password !== $confirmPassword) {
            $error = 'Passwords do not match.';

        } else {
            try {
                $user = pr_find_user($pdo, $row['email']);

                if (!$user) {
                    throw new Exception('This account can no longer be reset. Please contact the administrator.');
                }

                $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);

                // The code is single-use: remove every reset row for this email.
                $pdo->prepare("DELETE FROM password_reset_otps WHERE email = ?")->execute([$row['email']]);
                unset($_SESSION['pr_id']);

                if (function_exists('flash_set')) {
                    flash_set('success', 'Your password has been updated. You can now sign in.');
                }
                header('Location: index.php');
                exit();

            } catch (PDOException $e) {
                error_log($e->getMessage());
                $error = 'A database error occurred. Please try again.';

            } catch (Exception $e) {
                $error = $e->getMessage();
                pr_clear($pdo);
                $row = null;
            }
        }
    }
}

// Decide which screen to show.
$row = pr_load($pdo);
$step = 'email';

if ($row) {
    if ((int) $row['verified'] === 1) {
        if (time() > (int) $row['expires_at']) {
            pr_clear($pdo);
            $row = null;
            if ($error === '') {
                $error = 'Your reset session has expired. Please start again.';
            }
        } else {
            $step = 'reset';
        }
    } else {
        $step = 'code';
    }
}

$maskedEmail = '';
$resendWait = 0;
$resendsLeft = 0;

if ($row && $step === 'code') {
    $maskedEmail = pr_mask_email($row['email']);
    $resendWait = max(0, (int) $row['last_sent_at'] + PR_RESEND_COOLDOWN - time());
    $resendsLeft = PR_MAX_RESENDS - (int) $row['resend_count'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password · ScholArchive</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #1a01b6;     /* main brand blue: button, links, focus */
            --vivid: #2300ff;       /* bright blue: link hover/button hover */
            --deep: #001cae;
            --lavender: #f3f3ff;
            --navy: #090d38;        /* headings */
            --text-dark: #0f172a;
            --text-muted: #64779b;
            --border: #dfe3ee;
            --error-bg: #fef2f2;
            --success-bg: #ecfdf5;
            --font: 'Inter', sans-serif;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: var(--font);
            color: var(--text-dark);
            -webkit-font-smoothing: antialiased;
            background: #02030f;
        }

        /* ---------- Dark page with a blue glow along the top ---------- */
        .page {
            position: relative;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: clamp(1rem, 4vh, 3rem) clamp(1rem, 4vw, 4rem);
            overflow: hidden;
            background:
                radial-gradient(ellipse 38% 22% at 72% 0%, rgba(99, 102, 241, 0.95) 0%, rgba(35, 0, 255, 0.55) 45%, transparent 100%),
                radial-gradient(ellipse 60% 30% at 55% 0%, rgba(26, 1, 182, 0.65) 0%, transparent 100%),
                radial-gradient(ellipse 25% 45% at 100% 20%, rgba(26, 1, 182, 0.45) 0%, transparent 100%),
                radial-gradient(ellipse 40% 12% at 60% 100%, rgba(26, 1, 182, 0.30) 0%, transparent 100%),
                #02030f;
        }

        /* ---------- Big white rounded shell ---------- */
        .shell {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 1240px;
            min-height: min(820px, calc(100vh - 8vh));
            display: grid;
            grid-template-columns: 1.1fr 1fr;
            gap: 0;
            padding: 14px;
            background: #fff;
            border-radius: 24px;
            box-shadow: 0 40px 90px -30px rgba(35, 0, 255, 0.45);
        }

        /* ---------- Left: rounded brand panel ---------- */
        .hero {
            position: relative;
            overflow: hidden;
            border-radius: 16px;
            color: #fff;
            padding: clamp(2rem, 4vw, 3.4rem);
            display: flex;
            flex-direction: column;
            justify-content: center;
            background:
                linear-gradient(160deg, rgba(48, 34, 168, 0.86) 0%, rgba(22, 24, 170, 0.80) 55%, rgba(6, 22, 143, 0.88) 100%),
                url('assets/backgroundpic.png') center / cover no-repeat,
                #1a01b6;
        }
        .dots {
            position: absolute;
            top: 22px; left: 22px;
            width: 170px; height: 120px;
            pointer-events: none;
            color: rgba(255, 255, 255, 0.25);
            background-image: radial-gradient(circle, currentColor 1.5px, transparent 1.6px);
            background-size: 22px 22px;
        }
        .hero > *:not(.dots) { position: relative; z-index: 1; }

        .top-brand { display: flex; align-items: center; gap: 1rem; }
        .top-brand img { width: 72px; height: 72px; border-radius: 50%; background: #fff; padding: 2px; flex-shrink: 0; }
        .top-brand .name { font-size: 1.5rem; font-weight: 800; line-height: 1.1; letter-spacing: 0.3px; }
        .top-brand .name small { display: block; font-size: 0.9rem; font-weight: 500; letter-spacing: 3px; opacity: 0.85; margin-top: 5px; }
        .brand-underline { width: 90px; height: 3px; border-radius: 2px; margin: 2rem 0 1.8rem; background: linear-gradient(90deg, #f03f3f 0%, #f03f3f 100%); }
        .welcome-sub { font-size: 1.3rem; font-weight: 400; opacity: 0.95; margin-bottom: 0.2rem; }
        .main-title { font-size: clamp(2.8rem, 5vw, 4.4rem); font-weight: 800; line-height: 1.05; letter-spacing: -2px; margin-bottom: 1.2rem; }
        .main-title .grad { color: #f03f3f; }
        .description { font-size: 1rem; line-height: 1.65; max-width: 440px; color: rgba(255, 255, 255, 0.88); margin-bottom: 2.2rem; }

        .features {
            width: 100%;
            max-width: 460px;
            border: 1px solid rgba(255, 255, 255, 0.22);
            border-radius: 14px;
            background: rgba(255, 255, 255, 0.06);
            backdrop-filter: blur(6px);
        }
        .feature { display: flex; align-items: center; gap: 0.9rem; padding: 0.9rem 1.1rem; }
        .feature + .feature { border-top: 1px solid rgba(255, 255, 255, 0.18); }
        .feature .ico { width: 44px; height: 44px; flex-shrink: 0; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: rgba(99, 102, 241, 0.28); color: #b4b8ff; }
        .feature .ico svg { width: 22px; height: 22px; }
        .feature strong { display: block; font-size: 0.9rem; font-weight: 700; color: #fff; margin-bottom: 2px; }
        .feature span { display: block; font-size: 0.75rem; line-height: 1.45; color: rgba(255, 255, 255, 0.75); }

        /* ---------- Right: form on white ---------- */
        .auth {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: clamp(1.5rem, 4vw, 3rem);
        }
        .auth-inner { width: 100%; max-width: 420px; }

        .card-header { text-align: center; margin-bottom: 1.8rem; }
        .lock-icon-wrap { display: inline-flex; align-items: center; justify-content: center; width: 72px; height: 72px; background: #e0e7ff; color: var(--primary); border-radius: 50%; margin-bottom: 1rem; }
        .card-header h3 { font-size: 2rem; font-weight: 800; letter-spacing: -0.5px; color: var(--navy); margin-bottom: 0.45rem; }
        .card-header h3 .grad { color: var(--primary); }
        .card-header p { color: var(--text-muted); font-size: 0.92rem; line-height: 1.55; }

        .alert { padding: 0.9rem 1.1rem; border-radius: 10px; margin-bottom: 1.4rem; font-size: 0.85rem; font-weight: 500; display: flex; align-items: flex-start; gap: 8px; line-height: 1.5; }
        .alert-error { background: var(--error-bg); color: #991b1b; border: 1px solid #fecaca; }
        .alert-success { background: var(--success-bg); color: #065f46; border: 1px solid #a7f3d0; }
        .alert svg { flex-shrink: 0; margin-top: 1px; }

        .field { margin-bottom: 1.4rem; }
        .field label { display: block; font-size: 0.85rem; font-weight: 600; margin-bottom: 0.5rem; }
        .input-wrap { position: relative; display: flex; align-items: center; }
        .input-icon { position: absolute; left: 16px; color: #8796b6; width: 18px; height: 18px; pointer-events: none; }
        .input { width: 100%; height: 52px; padding: 0 1rem 0 2.9rem; border: 1px solid var(--border); border-radius: 10px; font-family: inherit; font-size: 0.95rem; background: #fbfbfe; color: var(--text-dark); transition: border-color 0.2s, box-shadow 0.2s; }
        .input::placeholder { color: #a6aec4; }
        .input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(35, 0, 255, 0.12); background: #fff; }

        .btn { width: 100%; height: 54px; background: var(--primary); color: #fff; border: none; border-radius: 10px; font-family: inherit; font-size: 1rem; font-weight: 700; cursor: pointer; display: flex; justify-content: center; align-items: center; gap: 10px; box-shadow: 0 8px 18px rgba(26, 1, 182, 0.30); transition: transform 0.15s, box-shadow 0.15s, background 0.15s; }
        .btn:hover { background: var(--vivid); transform: translateY(-1px); box-shadow: 0 12px 22px rgba(35, 0, 255, 0.34); }
        .btn:active { transform: translateY(0); }
        .btn:focus-visible { outline: 3px solid #c7d2fe; outline-offset: 2px; }

        .divider { display: flex; align-items: center; gap: 1rem; margin: 1.6rem 0 1.3rem; color: var(--text-muted); font-size: 0.85rem; }
        .divider::before, .divider::after { content: ""; flex: 1; height: 1px; background: var(--border); }
        .auth-foot { text-align: center; font-size: 0.92rem; }
        .auth-foot a { color: var(--vivid); text-decoration: none; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; }
        .auth-foot a:hover { text-decoration: underline; }

        /* ---------- OTP / password reset steps ---------- */
        .input.otp-input { height: 62px; padding: 0 0 0 .7rem; text-align: center; font-size: 1.8rem; font-weight: 800; letter-spacing: .7rem; font-variant-numeric: tabular-nums; }
        .hint { text-align: center; font-size: 0.78rem; color: var(--text-muted); margin: -0.4rem 0 1.3rem; }
        .otp-actions { display: flex; justify-content: space-between; align-items: center; margin-top: 1.2rem; }
        .otp-actions a { color: var(--text-muted); font-size: 0.85rem; font-weight: 600; text-decoration: none; }
        .otp-actions a:hover { color: var(--primary); text-decoration: underline; }
        .link-btn { background: none; border: none; padding: 0; font-family: inherit; font-size: 0.85rem; font-weight: 700; color: var(--vivid); cursor: pointer; }
        .link-btn:hover:not(:disabled) { text-decoration: underline; }
        .link-btn:disabled { color: #a6aec4; cursor: not-allowed; }
        .reqs { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; padding: 0.8rem 0.9rem; margin: -0.4rem 0 1.4rem; background: #f6f7fd; border: 1px solid var(--border); border-radius: 10px; }
        .req-item { display: flex; align-items: center; gap: 6px; font-size: 0.75rem; color: var(--text-muted); }
        .req-item::before { content: "\2022"; color: #cbd5e1; font-weight: 800; }
        .req-item.met { color: #10b981; font-weight: 600; }
        .req-item.met::before { content: "\2713"; color: #10b981; }
        .btn:disabled { opacity: 0.7; cursor: wait; transform: none; }

        /* ---------- Tablet / mobile ---------- */
        @media (max-width: 960px) {
            .page { align-items: flex-start; }
            .shell { grid-template-columns: 1fr; min-height: 0; max-width: 560px; }
            .hero { padding: 2rem 1.5rem; text-align: center; align-items: center; }
            .top-brand { justify-content: center; text-align: left; }
            .brand-underline { margin-left: auto; margin-right: auto; }
            .description { margin-left: auto; margin-right: auto; margin-bottom: 1.6rem; }
            .features { text-align: left; }
            .auth { padding: 2rem 1rem 1.5rem; }
        }
        @media (max-width: 480px) {
            .features { display: none; }
            .shell { padding: 10px; border-radius: 20px; }
            .top-brand img { width: 60px; height: 60px; }
            .top-brand .name { font-size: 1.3rem; }
            .main-title { font-size: 2.5rem; }
        }
    </style>
</head>
<body>

<div class="page">
    <div class="shell">

        <!-- LEFT: BRAND PANEL -->
        <div class="hero">
            <div class="dots"></div>

            <div class="top-brand">
                <img src="assets/logo1.png" alt="ACLC Logo">
                <div class="name">ACLC<br>COLLEGE<small>OF MANDAUE</small></div>
            </div>
            <div class="brand-underline"></div>
            <div class="welcome-sub">Welcome to</div>
            <h1 class="main-title">Schol<span class="grad">Archive</span></h1>
            <p class="description">A digital platform that allows ACLC College of Mandaue students and administrators to securely access, explore, and learn from capstone projects and research papers.</p>

            <div class="features">
                <div class="feature">
                    <div class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><rect x="9" y="11" width="6" height="5" rx="1"/><path d="M10 11V9a2 2 0 0 1 4 0v2"/></svg></div>
                    <div><strong>Secure Access</strong><span>Your data is protected with enterprise-grade security.</span></div>
                </div>
                <div class="feature">
                    <div class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M15 14c.2-1 .7-1.7 1.5-2.5 1-.9 1.5-2.2 1.5-3.5A6 6 0 0 0 6 8c0 1 .2 2.2 1.5 3.5.7.9 1.2 1.5 1.5 2.5"/><path d="M9 18h6"/><path d="M10 22h4"/></svg></div>
                    <div><strong>Explore Knowledge</strong><span>Discover innovative projects and valuable research.</span></div>
                </div>
                <div class="feature">
                    <div class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/><path d="M22 10v6"/></svg></div>
                    <div><strong>Empower Learning</strong><span>Learn, collaborate, and create a better future together.</span></div>
                </div>
            </div>
        </div>

        <!-- RIGHT: PASSWORD RESET STEPS -->
        <div class="auth">
            <div class="auth-inner">

                <div class="card-header">
                    <div class="lock-icon-wrap">
                        <?php if ($step === 'code'): ?>
                            <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>
                        <?php elseif ($step === 'reset'): ?>
                            <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                        <?php else: ?>
                            <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <?php endif; ?>
                    </div>

                    <?php if ($step === 'code'): ?>
                        <h3>Check Your <span class="grad">Email</span></h3>
                        <p>Enter the 6-digit code we sent to <strong><?= e($maskedEmail) ?></strong>. It expires in <?= (int) (PR_OTP_TTL / 60) ?> minutes.</p>
                    <?php elseif ($step === 'reset'): ?>
                        <h3>New <span class="grad">Password</span></h3>
                        <p>Your email is verified. Choose a strong new password for your account.</p>
                    <?php else: ?>
                        <h3>Forgot <span class="grad">Password?</span></h3>
                        <p>Enter your registered email address and we'll send you a 6-digit verification code.</p>
                    <?php endif; ?>
                </div>

                <?php if (!empty($error)): ?>
                    <div class="alert alert-error" role="alert">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <div><?= e($error) ?></div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($notice)): ?>
                    <div class="alert alert-success" role="status">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                        <div><?= e($notice) ?></div>
                    </div>
                <?php endif; ?>

                <?php if ($step === 'email'): ?>

                    <!-- STEP 1: EMAIL -->
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="request">
                        <div class="field">
                            <label for="email">Email Address</label>
                            <div class="input-wrap">
                                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>
                                <input type="email" class="input" name="email" id="email" placeholder="e.g. user@scholarchive.edu" value="<?= e($emailValue) ?>" required autofocus>
                            </div>
                        </div>

                        <button type="submit" class="btn" id="requestBtn">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                            Send Verification Code
                        </button>
                    </form>

                <?php elseif ($step === 'code'): ?>

                    <!-- STEP 2: CODE -->
                    <form method="POST" action="" id="verifyForm" autocomplete="off">
                        <input type="hidden" name="action" value="verify">
                        <div class="field">
                            <label for="otp">Verification Code</label>
                            <input type="text" class="input otp-input" name="otp" id="otp" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;" autocomplete="one-time-code" autofocus required>
                        </div>
                        <p class="hint">Didn't receive it? Check your spam or junk folder.</p>

                        <button type="submit" class="btn" id="verifyBtn">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                            Verify Code
                        </button>
                    </form>

                    <div class="otp-actions">
                        <form method="POST" action="" style="margin:0;">
                            <input type="hidden" name="action" value="resend">
                            <button type="submit" class="link-btn" id="resendBtn" data-wait="<?= (int) $resendWait ?>" <?= $resendsLeft <= 0 ? 'disabled' : '' ?>>Resend code</button>
                        </form>
                        <a href="forgot_password.php?restart=1">Use a different email</a>
                    </div>

                <?php else: ?>

                    <!-- STEP 3: NEW PASSWORD -->
                    <form method="POST" action="" id="resetForm">
                        <input type="hidden" name="action" value="reset">

                        <div class="field">
                            <label for="password">New Password</label>
                            <div class="input-wrap">
                                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                <input type="password" class="input" name="password" id="password" placeholder="Create a new password" required autofocus>
                            </div>
                        </div>

                        <div class="field">
                            <label for="confirmPassword">Confirm New Password</label>
                            <div class="input-wrap">
                                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                <input type="password" class="input" name="confirmPassword" id="confirmPassword" placeholder="Re-enter your new password" required>
                            </div>
                        </div>

                        <div class="reqs">
                            <div class="req-item" id="req-length">8+ characters</div>
                            <div class="req-item" id="req-upper">1 uppercase</div>
                            <div class="req-item" id="req-lower">1 lowercase</div>
                            <div class="req-item" id="req-num-spec">1 number &amp; symbol</div>
                        </div>

                        <button type="submit" class="btn" id="resetBtn">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                            Update Password
                        </button>
                    </form>

                <?php endif; ?>

                <div class="divider">OR</div>

                <div class="auth-foot">
                    <a href="index.php">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
                        Back to Sign In
                    </a>
                </div>

            </div>
        </div>

    </div>
</div>

<script>
(function () {

    // Step 2: digits only, lock the button while submitting.
    const otp = document.getElementById('otp');
    if (otp) {
        otp.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').substring(0, 6);
        });
        document.getElementById('verifyForm').addEventListener('submit', function () {
            const b = document.getElementById('verifyBtn');
            b.disabled = true;
            b.textContent = 'Verifying...';
        });
    }

    // Step 2: resend cooldown timer.
    const resendBtn = document.getElementById('resendBtn');
    if (resendBtn && !resendBtn.disabled) {
        let wait = parseInt(resendBtn.dataset.wait, 10) || 0;
        if (wait > 0) {
            resendBtn.disabled = true;
            resendBtn.textContent = 'Resend code in ' + wait + 's';
            const timer = setInterval(function () {
                wait--;
                if (wait <= 0) {
                    clearInterval(timer);
                    resendBtn.disabled = false;
                    resendBtn.textContent = 'Resend code';
                } else {
                    resendBtn.textContent = 'Resend code in ' + wait + 's';
                }
            }, 1000);
        }
    }

    // Step 3: live password requirements.
    const pw = document.getElementById('password');
    if (pw) {
        const r = {
            length: document.getElementById('req-length'),
            upper: document.getElementById('req-upper'),
            lower: document.getElementById('req-lower'),
            numSym: document.getElementById('req-num-spec')
        };
        pw.addEventListener('input', function () {
            const v = this.value;
            r.length.classList.toggle('met', v.length >= 8);
            r.upper.classList.toggle('met', /[A-Z]/.test(v));
            r.lower.classList.toggle('met', /[a-z]/.test(v));
            r.numSym.classList.toggle('met', /\d/.test(v) && /[\W_]/.test(v));
        });
        document.getElementById('resetForm').addEventListener('submit', function () {
            const b = document.getElementById('resetBtn');
            b.disabled = true;
            b.textContent = 'Updating...';
        });
    }

    // Step 1: lock the button while submitting.
    const reqForm = document.getElementById('requestBtn');
    if (reqForm) {
        reqForm.form.addEventListener('submit', function () {
            reqForm.disabled = true;
            reqForm.textContent = 'Sending...';
        });
    }

})();
</script>

</body>
</html>