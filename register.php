<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/mailer.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$pdo = get_db();

/* ---------- Email OTP settings ---------- */
const OTP_TTL = 600;             // a code is valid for 10 minutes
const OTP_MAX_ATTEMPTS = 5;      // wrong guesses allowed per code
const OTP_RESEND_COOLDOWN = 60;  // seconds the student must wait before a resend
const OTP_MAX_RESENDS = 3;       // resends allowed per registration

function generate_otp()
{
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function mask_email($email)
{
    $parts = explode('@', $email, 2);
    $user = $parts[0];
    $domain = $parts[1] ?? '';
    return substr($user, 0, 2) . '***@' . $domain;
}

// Loads the pending registration (if any) that belongs to this browser session.
function load_pending($pdo)
{
    if (empty($_SESSION['reg_verification_id'])) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT * FROM email_verifications WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['reg_verification_id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        unset($_SESSION['reg_verification_id']);
        return null;
    }
    return $row;
}

function clear_pending($pdo)
{
    if (!empty($_SESSION['reg_verification_id'])) {
        $pdo->prepare("DELETE FROM email_verifications WHERE id = ?")
            ->execute([$_SESSION['reg_verification_id']]);
    }
    unset($_SESSION['reg_verification_id']);
}

// Checks the submitted details against the official student whitelist.
function check_whitelist($pdo, $data, $lock)
{
    $sql = "
        SELECT id, student_id, firstname, lastname, course, is_registered
        FROM student_whitelist
        WHERE student_id = ?
        LIMIT 1" . ($lock ? " FOR UPDATE" : "");

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$data['student_id']]);
    $official = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$official) {
        throw new Exception('Your Student ID is not found in the official student records.');
    }

    // Normalize names and course to avoid case-related mismatches.
    if (
        strtoupper(trim($data['first_name'])) !== strtoupper(trim($official['firstname'])) ||
        strtoupper(trim($data['last_name'])) !== strtoupper(trim($official['lastname'])) ||
        strtoupper(trim($data['course'])) !== strtoupper(trim($official['course']))
    ) {
        throw new Exception('Your name or course does not match the official student records. Please check your information.');
    }

    // Prevent a student from registering more than once.
    if ((int) $official['is_registered'] === 1) {
        throw new Exception('This Student ID has already been registered.');
    }

    return $official;
}

$error = '';
$notice = $_SESSION['reg_notice'] ?? '';
unset($_SESSION['reg_notice']);

$firstName = '';
$lastName = '';
$email = '';
$course = '';
$yearLevel = '';
$studentId = '';

// "Use a different email" link: drop the pending registration and start over.
if (isset($_GET['restart'])) {
    clear_pending($pdo);
    header('Location: register.php');
    exit();
}

$pending = load_pending($pdo);
$action = ($_SERVER['REQUEST_METHOD'] === 'POST') ? ($_POST['action'] ?? 'register') : '';

/* =====================================================
   STEP 1: validate the form, then email the OTP code
   ===================================================== */
if ($action === 'register') {

    // Starting a fresh registration discards any older pending one.
    clear_pending($pdo);
    $pending = null;

    $firstName = trim($_POST['firstName'] ?? '');
    $lastName = trim($_POST['lastName'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $course = trim($_POST['course'] ?? '');
    $yearLevel = trim($_POST['yearLevel'] ?? '');
    $studentId = strtoupper(trim($_POST['studentId'] ?? ''));

    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirmPassword'] ?? '';

    $passwordPattern = '/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/';
    $studentIdPattern = '/^C\d{2}-\d{2}-\d{4}-MAN\d{2,4}$/i';

    if (
        $firstName === '' ||
        $lastName === '' ||
        $email === '' ||
        $course === '' ||
        $yearLevel === '' ||
        $studentId === '' ||
        $password === '' ||
        $confirmPassword === ''
    ) {
        $error = 'Please fill in all required fields.';

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';

    } elseif (!preg_match($studentIdPattern, $studentId)) {
        $error = 'Invalid Student ID format. Example: C24-01-9197-MAN121.';

    } elseif (!preg_match($passwordPattern, $password)) {
        $error = 'Password must contain at least 8 characters, one uppercase letter, one lowercase letter, one number, and one special character.';

    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match.';

    } else {

        try {
            // The email must not already belong to an account.
            $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $emailCheck->execute([$email]);

            if ($emailCheck->fetch()) {
                throw new Exception('An account with this email address already exists.');
            }

            $data = [
                'first_name'    => $firstName,
                'last_name'     => $lastName,
                'email'         => $email,
                'course'        => $course,
                'year_level'    => $yearLevel,
                'student_id'    => $studentId,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ];

            // Check name / Student ID / course against the whitelist before sending any email.
            check_whitelist($pdo, $data, false);

            $otp = generate_otp();
            $now = time();

            // Housekeeping: remove old attempts for this email and stale expired rows.
            $pdo->prepare("DELETE FROM email_verifications WHERE email = ? OR expires_at < ?")
                ->execute([$email, $now - 86400]);

            $insert = $pdo->prepare("
                INSERT INTO email_verifications
                    (email, otp_hash, payload, attempts, resend_count, last_sent_at, expires_at, created_at)
                VALUES (?, ?, ?, 0, 0, ?, ?, ?)
            ");
            $insert->execute([
                $email,
                password_hash($otp, PASSWORD_DEFAULT),
                json_encode($data),
                $now,
                $now + OTP_TTL,
                $now
            ]);
            $newId = (int) $pdo->lastInsertId();

            if (!send_otp_email($email, $firstName, $otp)) {
                $pdo->prepare("DELETE FROM email_verifications WHERE id = ?")->execute([$newId]);
                throw new Exception('We could not send the verification email. Please check your email address and try again.');
            }

            $_SESSION['reg_verification_id'] = $newId;
            $_SESSION['reg_notice'] = 'We sent a 6-digit code to ' . mask_email($email) . '.';

            header('Location: register.php');
            exit();

        } catch (PDOException $e) {
            error_log($e->getMessage());
            $error = 'A database error occurred. Please try again.';

        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}

/* =====================================================
   STEP 2: check the code and create the account
   ===================================================== */
elseif ($action === 'verify') {

    if (!$pending) {
        $error = 'Your verification session has expired. Please register again.';

    } elseif (time() > (int) $pending['expires_at']) {
        $error = 'This code has expired. Please request a new one.';

    } elseif ((int) $pending['attempts'] >= OTP_MAX_ATTEMPTS) {
        $error = 'Too many incorrect attempts. Please request a new code.';

    } else {

        $code = preg_replace('/\D/', '', $_POST['otp'] ?? '');

        if (strlen($code) !== 6 || !password_verify($code, $pending['otp_hash'])) {

            $pdo->prepare("UPDATE email_verifications SET attempts = attempts + 1 WHERE id = ?")
                ->execute([$pending['id']]);

            $left = OTP_MAX_ATTEMPTS - ((int) $pending['attempts'] + 1);
            $error = $left > 0
                ? "Incorrect code. You have {$left} attempt" . ($left === 1 ? '' : 's') . ' left.'
                : 'Too many incorrect attempts. Please request a new code.';

        } else {

            // Code is correct: create the account.
            $data = json_decode($pending['payload'], true);

            try {
                if (!is_array($data)) {
                    throw new Exception('Your registration data could not be read. Please register again.');
                }

                $pdo->beginTransaction();

                $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                $emailCheck->execute([$data['email']]);

                if ($emailCheck->fetch()) {
                    throw new Exception('An account with this email address already exists.');
                }

                // Lock the whitelist row and re-check it, since time has passed.
                $official = check_whitelist($pdo, $data, true);

                $insertUser = $pdo->prepare("
                    INSERT INTO users
                    (first_name, last_name, email, course, year_level, student_id, password, role, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'student', 'active')
                ");
                $insertUser->execute([
                    $data['first_name'],
                    $data['last_name'],
                    $data['email'],
                    $data['course'],
                    $data['year_level'],
                    $data['student_id'],
                    $data['password_hash']
                ]);

                $pdo->prepare("UPDATE student_whitelist SET is_registered = 1 WHERE id = ?")
                    ->execute([$official['id']]);

                $pdo->prepare("DELETE FROM email_verifications WHERE id = ?")
                    ->execute([$pending['id']]);

                $pdo->commit();

                unset($_SESSION['reg_verification_id']);
                header('Location: index.php');
                exit();

            } catch (PDOException $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($e->getCode() == '23000') {
                    $error = 'This email address or Student ID is already associated with an account.';
                } else {
                    error_log($e->getMessage());
                    $error = 'A database error occurred. Please try again.';
                }

                clear_pending($pdo);
                $pending = null;

            } catch (Exception $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = $e->getMessage();

                // The pending registration can no longer succeed, so return to the form.
                clear_pending($pdo);
                $pending = null;
            }

            if (is_array($data)) {
                $firstName = $data['first_name'];
                $lastName = $data['last_name'];
                $email = $data['email'];
                $course = $data['course'];
                $yearLevel = $data['year_level'];
                $studentId = $data['student_id'];
            }
        }
    }
}

/* =====================================================
   RESEND: send a fresh code
   ===================================================== */
elseif ($action === 'resend') {

    if (!$pending) {
        $error = 'Your verification session has expired. Please register again.';

    } elseif ((int) $pending['resend_count'] >= OTP_MAX_RESENDS) {
        $error = 'You have reached the maximum number of resends. Please start over with "Use a different email".';

    } else {

        $wait = (int) $pending['last_sent_at'] + OTP_RESEND_COOLDOWN - time();
        $data = json_decode($pending['payload'], true);

        if ($wait > 0) {
            $error = "Please wait {$wait} second" . ($wait === 1 ? '' : 's') . ' before requesting another code.';

        } elseif (!is_array($data)) {
            $error = 'Your registration data could not be read. Please register again.';

        } else {
            $otp = generate_otp();
            $now = time();

            if (!send_otp_email($pending['email'], $data['first_name'], $otp)) {
                $error = 'We could not send the verification email. Please try again in a moment.';

            } else {
                $pdo->prepare("
                    UPDATE email_verifications
                    SET otp_hash = ?, attempts = 0, resend_count = resend_count + 1,
                        last_sent_at = ?, expires_at = ?
                    WHERE id = ?
                ")->execute([
                    password_hash($otp, PASSWORD_DEFAULT),
                    $now,
                    $now + OTP_TTL,
                    $pending['id']
                ]);

                $_SESSION['reg_notice'] = 'A new code has been sent to ' . mask_email($pending['email']) . '.';
                header('Location: register.php');
                exit();
            }
        }
    }
}

// Decide which screen to show.
$pending = load_pending($pdo);
$step = $pending ? 'verify' : 'form';

$maskedEmail = '';
$resendWait = 0;
$resendsLeft = 0;

if ($pending) {
    $maskedEmail = mask_email($pending['email']);
    $resendWait = max(0, (int) $pending['last_sent_at'] + OTP_RESEND_COOLDOWN - time());
    $resendsLeft = OTP_MAX_RESENDS - (int) $pending['resend_count'];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Sign Up · ScholArchive</title>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --primary: #1a01b6;
            --vivid: #2300ff;
            --deep: #001cae;
            --lavender: #f3f3ff;
            --primary-light: #e0e7ff;
            --navy: #090d38;
            --text-dark: #0f172a;
            --text-muted: #64779b;
            --border: #dfe3ee;
            --success: #10b981;
            --font: 'Inter', sans-serif;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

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
            grid-template-columns: 1fr 1.1fr;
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
            top: 22px;
            left: 22px;
            width: 170px;
            height: 120px;
            pointer-events: none;
            color: rgba(255, 255, 255, 0.25);
            background-image: radial-gradient(circle, currentColor 1.5px, transparent 1.6px);
            background-size: 22px 22px;
        }

        .hero > *:not(.dots) {
            position: relative;
            z-index: 1;
        }

        .top-brand {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .top-brand img {
            width: 72px;
            height: 72px;
            border-radius: 50%;
            background: #fff;
            padding: 2px;
            object-fit: contain;
            flex-shrink: 0;
        }

        .top-brand .name {
            font-size: 1.5rem;
            font-weight: 800;
            line-height: 1.1;
            letter-spacing: 0.3px;
        }

        .top-brand .name small {
            display: block;
            font-size: 0.9rem;
            font-weight: 500;
            letter-spacing: 3px;
            opacity: .85;
            margin-top: 5px;
        }

        .brand-underline {
            width: 90px;
            height: 3px;
            border-radius: 2px;
            margin: 2rem 0 1.8rem;
            background: linear-gradient(90deg, #c026d3, #3b82f6);
        }

        .welcome-sub {
            font-size: 1.3rem;
            opacity: .95;
            margin-bottom: .2rem;
        }

        .main-title {
            font-size: clamp(2.8rem, 5vw, 4.4rem);
            font-weight: 800;
            line-height: 1.05;
            letter-spacing: -2px;
            margin-bottom: 1.2rem;
        }

        .main-title .grad { color: #f03f3f; }

        .description {
            font-size: 1rem;
            line-height: 1.65;
            max-width: 440px;
            color: rgba(255, 255, 255, .88);
            margin-bottom: 2.2rem;
        }

        .features {
            width: 100%;
            max-width: 460px;
            border: 1px solid rgba(255, 255, 255, .22);
            border-radius: 14px;
            background: rgba(255, 255, 255, .06);
            backdrop-filter: blur(6px);
        }

        .feature {
            display: flex;
            align-items: center;
            gap: .9rem;
            padding: .9rem 1.1rem;
        }

        .feature + .feature { border-top: 1px solid rgba(255, 255, 255, .18); }

        .feature .ico {
            width: 44px;
            height: 44px;
            flex-shrink: 0;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(99, 102, 241, .28);
            color: #b4b8ff;
        }

        .feature .ico svg { width: 22px; height: 22px; }
        .feature strong { display: block; font-size: .9rem; font-weight: 700; color: #fff; margin-bottom: 2px; }
        .feature span { display: block; font-size: .75rem; line-height: 1.45; color: rgba(255, 255, 255, .75); }

        /* ---------- Right: form on white ---------- */
        .auth {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: clamp(1.25rem, 3vw, 2.5rem);
        }

        .auth-inner {
            width: 100%;
            max-width: 560px;
        }

        .card-header {
            display: flex;
            align-items: center;
            gap: .9rem;
            padding-bottom: 1rem;
            margin-bottom: 1rem;
            border-bottom: 1px solid var(--border);
        }

        .school-logo {
            width: 50px;
            height: 50px;
            object-fit: contain;
            border-radius: 50%;
            flex-shrink: 0;
        }

        .card-header h3 {
            font-size: 1.5rem;
            font-weight: 800;
            color: var(--navy);
        }

        .card-header h3 .grad { color: var(--primary); }

        .card-header p {
            color: var(--text-muted);
            font-size: .84rem;
            margin-top: 3px;
        }

        .alert {
            padding: .7rem .9rem;
            border-radius: 10px;
            margin-bottom: 1rem;
            font-size: .8rem;
            line-height: 1.5;
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .section-title {
            font-size: .85rem;
            font-weight: 700;
            color: var(--primary);
            margin-bottom: .75rem;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .section-title svg { width: 17px; height: 17px; }

        .form-section { margin-bottom: 1.2rem; }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: .8rem;
        }

        .field {
            display: flex;
            flex-direction: column;
            min-width: 0;
        }

        .field label {
            font-size: .74rem;
            font-weight: 600;
            margin-bottom: .3rem;
            color: var(--text-dark);
        }

        .span-2 { grid-column: 1 / -1; }

        .input {
            width: 100%;
            height: 42px;
            padding: 0 .8rem;
            border: 1px solid var(--border);
            border-radius: 9px;
            font-family: inherit;
            font-size: .84rem;
            background: #fbfbfe;
            color: var(--text-dark);
            transition: .2s;
        }

        .input::placeholder { color: #a6aec4; }

        .input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px var(--primary-light);
            background: #fff;
        }

        select.input { cursor: pointer; }

        .login-badge {
            font-size: .6rem;
            color: var(--primary);
            background: var(--primary-light);
            padding: 2px 7px;
            border-radius: 20px;
            font-weight: 700;
            margin-left: 5px;
        }

        .password-reqs-container {
            background: #f6f7fd;
            padding: .65rem .7rem;
            border-radius: 9px;
            border: 1px solid var(--border);
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 7px;
        }

        .req-item {
            display: flex;
            align-items: center;
            gap: 5px;
            font-size: .68rem;
            color: var(--text-muted);
        }

        .req-item svg {
            width: 13px;
            height: 13px;
            color: #cbd5e1;
        }

        .req-item.met {
            color: var(--success);
            font-weight: 600;
        }

        .req-item.met svg { color: var(--success); }

        .verification-note {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: .8rem;
            border: 1px solid #dbeafe;
            background: #eff6ff;
            border-radius: 10px;
            color: #1e40af;
            font-size: .75rem;
            line-height: 1.5;
            margin-bottom: 1rem;
        }

        .verification-note svg {
            width: 20px;
            height: 20px;
            flex-shrink: 0;
        }

        .btn {
            width: 100%;
            height: 46px;
            background: var(--primary);
            color: #fff;
            border: none;
            border-radius: 10px;
            font-family: inherit;
            font-size: .95rem;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 10px;
            box-shadow: 0 8px 18px rgba(26, 1, 182, .30);
            transition: .2s;
        }

        .btn:hover {
            background: var(--vivid);
            transform: translateY(-1px);
            box-shadow: 0 12px 22px rgba(35, 0, 255, .34);
        }

        .btn:focus-visible { outline: 3px solid #c7d2fe; outline-offset: 2px; }

        .btn:disabled {
            opacity: .7;
            cursor: wait;
            transform: none;
        }

        .auth-foot {
            text-align: center;
            color: var(--text-muted);
            font-size: .85rem;
            margin-top: 1.1rem;
        }

        .auth-foot a {
            color: var(--vivid);
            text-decoration: none;
            font-weight: 700;
            margin-left: 4px;
        }

        .auth-foot a:hover { text-decoration: underline; }

        /* ---------- Email OTP verification ---------- */
        .alert-info {
            background: #eff6ff;
            color: #1e40af;
            border: 1px solid #dbeafe;
        }

        .otp-icon {
            width: 58px;
            height: 58px;
            border-radius: 50%;
            background: var(--primary-light);
            color: var(--primary);
            display: flex;
            align-items: center;
            justify-content: center;
            margin: .2rem auto .9rem;
        }

        .otp-icon svg {
            width: 28px;
            height: 28px;
        }

        .otp-text {
            text-align: center;
            font-size: .85rem;
            color: var(--text-muted);
            line-height: 1.6;
            margin-bottom: 1.2rem;
        }

        .otp-text strong { color: var(--navy); }

        .otp-input {
            height: 62px;
            text-align: center;
            font-size: 1.8rem;
            font-weight: 800;
            letter-spacing: .7rem;
            padding-left: .7rem;
            font-variant-numeric: tabular-nums;
        }

        .otp-meta {
            text-align: center;
            font-size: .76rem;
            color: var(--text-muted);
            margin: .85rem 0 1.1rem;
        }

        .otp-actions {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 1.1rem;
        }

        .otp-actions a {
            color: var(--text-muted);
            font-size: .82rem;
            font-weight: 600;
            text-decoration: none;
        }

        .otp-actions a:hover {
            color: var(--primary);
            text-decoration: underline;
        }

        .link-btn {
            background: none;
            border: none;
            padding: 0;
            font-family: inherit;
            font-size: .82rem;
            font-weight: 700;
            color: var(--vivid);
            cursor: pointer;
        }

        .link-btn:hover:not(:disabled) { text-decoration: underline; }

        .link-btn:disabled {
            color: #a6aec4;
            cursor: not-allowed;
        }

        /* ---------- Tablet / mobile ---------- */
        @media (max-width: 960px) {
            .page { align-items: flex-start; }

            .shell {
                grid-template-columns: 1fr;
                min-height: 0;
                max-width: 600px;
            }

            .hero {
                padding: 2rem 1.5rem;
                text-align: center;
                align-items: center;
            }

            .top-brand {
                justify-content: center;
                text-align: left;
            }

            .brand-underline {
                margin-left: auto;
                margin-right: auto;
            }

            .description {
                margin-left: auto;
                margin-right: auto;
                margin-bottom: 1.6rem;
            }

            .features { text-align: left; }
            .auth { padding: 2rem 1rem 1.5rem; }
        }

        @media (max-width: 480px) {
            .features { display: none; }

            .shell {
                padding: 10px;
                border-radius: 20px;
            }

            .form-row { grid-template-columns: 1fr; }
            .span-2 { grid-column: auto; }

            .top-brand img {
                width: 60px;
                height: 60px;
            }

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
                    <div class="ico">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><rect x="9" y="11" width="6" height="5" rx="1"/><path d="M10 11V9a2 2 0 0 1 4 0v2"/></svg>
                    </div>
                    <div><strong>Secure Access</strong><span>Your data is protected with enterprise-grade security.</span></div>
                </div>
                <div class="feature">
                    <div class="ico">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M15 14c.2-1 .7-1.7 1.5-2.5 1-.9 1.5-2.2 1.5-3.5A6 6 0 0 0 6 8c0 1 .2 2.2 1.5 3.5.7.9 1.2 1.5 1.5 2.5"/><path d="M9 18h6"/><path d="M10 22h4"/></svg>
                    </div>
                    <div><strong>Explore Knowledge</strong><span>Discover innovative projects and valuable research.</span></div>
                </div>
                <div class="feature">
                    <div class="ico">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/><path d="M22 10v6"/></svg>
                    </div>
                    <div><strong>Empower Learning</strong><span>Learn, collaborate, and create a better future together.</span></div>
                </div>
            </div>
        </div>

        <!-- RIGHT: REGISTRATION / VERIFICATION -->
        <div class="auth">
            <div class="auth-inner">

                <div class="card-header">
                    <img src="assets/logo1.png" alt="School Logo" class="school-logo">

                    <div>
                        <?php if ($step === 'verify'): ?>
                            <h3>Verify <span class="grad">Email</span></h3>
                        <?php else: ?>
                            <h3>Create <span class="grad">Account</span></h3>
                        <?php endif; ?>
                        <p><?= $step === 'verify' ? 'One last step to secure your account' : 'Register to access the repository' ?></p>
                    </div>
                </div>

                <?php if (!empty($notice)): ?>
                    <div class="alert alert-info" role="status">
                        <?= e($notice) ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($error)): ?>
                    <div class="alert" role="alert">
                        <?= e($error) ?>
                    </div>
                <?php endif; ?>

                <?php if ($step === 'form'): ?>

                <form method="POST" action="" id="registerForm">
                    <input type="hidden" name="action" value="register">

                    <!-- STUDENT PROFILE -->
                    <div class="form-section">

                        <div class="section-title">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                                <circle cx="12" cy="7" r="4"/>
                            </svg>

                            1. Student Profile
                        </div>

                        <div class="form-row">

                            <div class="field">
                                <label for="firstName">First Name</label>

                                <input
                                    type="text"
                                    class="input"
                                    id="firstName"
                                    name="firstName"
                                    placeholder="Juan"
                                    required
                                    value="<?= e($firstName) ?>"
                                >
                            </div>

                            <div class="field">
                                <label for="lastName">Last Name</label>

                                <input
                                    type="text"
                                    class="input"
                                    id="lastName"
                                    name="lastName"
                                    placeholder="Dela Cruz"
                                    required
                                    value="<?= e($lastName) ?>"
                                >
                            </div>

                            <div class="field span-2">
                                <label for="studentId">Student ID No.</label>

                                <input
                                    type="text"
                                    class="input"
                                    id="studentId"
                                    name="studentId"
                                    placeholder="C24-01-9197-MAN121"
                                    required
                                    value="<?= e($studentId) ?>"
                                >
                            </div>

                            <div class="field span-2">
                                <label for="email">
                                    Email Address
                                    <span class="login-badge">Sign-in</span>
                                </label>

                                <input
                                    type="email"
                                    class="input"
                                    id="email"
                                    name="email"
                                    placeholder="student@example.com"
                                    required
                                    value="<?= e($email) ?>"
                                >
                            </div>

                            <div class="field">
                                <label for="course">Course / Program</label>

                                <select class="input" id="course" name="course" required>
                                    <option value="">Select course</option>

                                    <?php
                                    $courses = ['BSIT', 'BSCS', 'BSA', 'BSBA', 'BSHM'];

                                    foreach ($courses as $c):
                                    ?>
                                        <option
                                            value="<?= e($c) ?>"
                                            <?= $course === $c ? 'selected' : '' ?>
                                        >
                                            <?= e($c) ?>
                                        </option>
                                    <?php endforeach; ?>

                                </select>
                            </div>

                            <div class="field">
                                <label for="yearLevel">Year Level</label>

                                <select class="input" id="yearLevel" name="yearLevel" required>
                                    <option value="">Select year level</option>

                                    <?php
                                    $years = [
                                        '1st Year',
                                        '2nd Year',
                                        '3rd Year',
                                        '4th Year'
                                    ];

                                    foreach ($years as $year):
                                    ?>
                                        <option
                                            value="<?= e($year) ?>"
                                            <?= $yearLevel === $year ? 'selected' : '' ?>
                                        >
                                            <?= e($year) ?>
                                        </option>
                                    <?php endforeach; ?>

                                </select>
                            </div>

                        </div>
                    </div>

                    <!-- PASSWORD SECTION -->
                    <div class="form-section">

                        <div class="section-title">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <rect x="3" y="11" width="18" height="11" rx="2"/>
                                <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                            </svg>

                            2. Account Security
                        </div>

                        <div class="form-row">

                            <div class="field">
                                <label for="password">Password</label>

                                <input
                                    type="password"
                                    class="input"
                                    id="password"
                                    name="password"
                                    placeholder="Create password"
                                    required
                                >
                            </div>

                            <div class="field">
                                <label for="confirmPassword">Confirm Password</label>

                                <input
                                    type="password"
                                    class="input"
                                    id="confirmPassword"
                                    name="confirmPassword"
                                    placeholder="Confirm password"
                                    required
                                >
                            </div>

                            <div class="span-2 password-reqs-container">

                                <div class="req-item" id="req-length">
                                    ✓ 8+ characters
                                </div>

                                <div class="req-item" id="req-upper">
                                    ✓ 1 uppercase
                                </div>

                                <div class="req-item" id="req-lower">
                                    ✓ 1 lowercase
                                </div>

                                <div class="req-item" id="req-num-spec">
                                    ✓ 1 number & symbol
                                </div>

                            </div>

                        </div>
                    </div>

                    <!-- AUTOMATIC VERIFICATION NOTICE -->
                    <div class="verification-note">

                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <path d="m8 12 3 3 5-6"/>
                        </svg>

                        <div>
                            <strong>Student Verification</strong><br>
                            Your information will be checked against the
                            official ACLC student records. Make sure your
                            name, Student ID, and course are correct.
                        </div>

                    </div>

                    <button type="submit" class="btn" id="submitBtn">
                        Create Account

                        <svg width="18" height="18" viewBox="0 0 24 24"
                             fill="none" stroke="currentColor"
                             stroke-width="2.2" stroke-linecap="round"
                             stroke-linejoin="round">
                            <line x1="4" y1="12" x2="20" y2="12"/>
                            <polyline points="13 5 20 12 13 19"/>
                        </svg>
                    </button>

                </form>

                <?php else: ?>

                <!-- EMAIL OTP VERIFICATION -->
                <div class="otp-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="2" y="4" width="20" height="16" rx="2"/>
                        <path d="m22 7-10 6L2 7"/>
                    </svg>
                </div>

                <p class="otp-text">
                    Enter the 6-digit code we sent to
                    <strong><?= e($maskedEmail) ?></strong>.<br>
                    The code expires in <strong><?= (int) (OTP_TTL / 60) ?> minutes</strong>.
                </p>

                <form method="POST" action="" id="verifyForm" autocomplete="off">
                    <input type="hidden" name="action" value="verify">

                    <div class="field">
                        <label for="otp">Verification Code</label>
                        <input
                            type="text"
                            class="input otp-input"
                            id="otp"
                            name="otp"
                            inputmode="numeric"
                            pattern="\d{6}"
                            maxlength="6"
                            placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"
                            autocomplete="one-time-code"
                            autofocus
                            required
                        >
                    </div>

                    <p class="otp-meta">Didn't receive it? Check your spam or junk folder.</p>

                    <button type="submit" class="btn" id="verifyBtn">
                        Verify &amp; Create Account

                        <svg width="18" height="18" viewBox="0 0 24 24"
                             fill="none" stroke="currentColor"
                             stroke-width="2.2" stroke-linecap="round"
                             stroke-linejoin="round">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                            <polyline points="22 4 12 14.01 9 11.01"/>
                        </svg>
                    </button>
                </form>

                <div class="otp-actions">
                    <form method="POST" action="" style="margin:0;">
                        <input type="hidden" name="action" value="resend">
                        <button type="submit" class="link-btn" id="resendBtn"
                                data-wait="<?= (int) $resendWait ?>"
                                <?= $resendsLeft <= 0 ? 'disabled' : '' ?>>
                            Resend code
                        </button>
                    </form>

                    <a href="register.php?restart=1">Use a different email</a>
                </div>

                <?php endif; ?>

                <p class="auth-foot">
                    Already have an account?
                    <a href="index.php">Sign In</a>
                </p>

            </div>
        </div>

    </div>
</div>

<script>
(function () {

    // ----- Registration form (step 1) -----
    const studentIdInput = document.getElementById('studentId');

    if (studentIdInput) {
        // Automatically format the ACLC Student ID.
        studentIdInput.addEventListener('input', function () {

            let raw = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '');

            let formatted = '';

            if (raw.length > 0) formatted += raw.substring(0, 3);
            if (raw.length > 3) formatted += '-' + raw.substring(3, 5);
            if (raw.length > 5) formatted += '-' + raw.substring(5, 9);
            if (raw.length > 9) formatted += '-' + raw.substring(9, 15);

            this.value = formatted;
        });
    }

    const passwordInput = document.getElementById('password');

    if (passwordInput) {
        // Live password requirement indicators.
        const requirements = {
            length: document.getElementById('req-length'),
            upper: document.getElementById('req-upper'),
            lower: document.getElementById('req-lower'),
            numberSymbol: document.getElementById('req-num-spec')
        };

        passwordInput.addEventListener('input', function () {

            const value = this.value;

            requirements.length.classList.toggle('met', value.length >= 8);
            requirements.upper.classList.toggle('met', /[A-Z]/.test(value));
            requirements.lower.classList.toggle('met', /[a-z]/.test(value));

            requirements.numberSymbol.classList.toggle(
                'met',
                /\d/.test(value) && /[\W_]/.test(value)
            );
        });
    }

    const registerForm = document.getElementById('registerForm');

    if (registerForm) {
        // Prevent accidental repeated submission.
        registerForm.addEventListener('submit', function () {

            const button = document.getElementById('submitBtn');

            button.disabled = true;
            button.textContent = 'Verifying Student Information...';
        });
    }

    // ----- OTP verification (step 2) -----
    const otpInput = document.getElementById('otp');

    if (otpInput) {
        // Digits only.
        otpInput.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').substring(0, 6);
        });

        const verifyForm = document.getElementById('verifyForm');

        verifyForm.addEventListener('submit', function () {
            const button = document.getElementById('verifyBtn');

            button.disabled = true;
            button.textContent = 'Verifying...';
        });
    }

    // Resend button cooldown timer.
    const resendBtn = document.getElementById('resendBtn');

    if (resendBtn && !resendBtn.disabled) {
        let wait = parseInt(resendBtn.dataset.wait, 10) || 0;

        if (wait > 0) {
            resendBtn.disabled = true;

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

            resendBtn.textContent = 'Resend code in ' + wait + 's';
        }
    }

})();
</script>

</body>
</html>