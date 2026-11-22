<?php
session_start();

require 'includes/db.php';
require_once 'includes/mailer.php';

if (isset($_SESSION['admin'])) {
    header('Location: dashboard.php?tab=' . urlencode(authTabId()));
    exit;
}

$error = '';
$success = '';
$resetError = '';
$loginTimerSeconds = 0;
$loginTimerType = '';
$activePanel = 'login';
$loginUsername = '';
$resetUsername = '';
$resetEmail = '';
$resetOtp = '';
$resetStage = 'request';

function clearPendingPasswordReset(): void {
    unset($_SESSION['password_reset']);
}

function normalizePasswordResetIdentity(string $value): string {
    return strtolower(trim($value));
}

if (isset($_GET['cancel_reset']) || isset($_GET['cancel_forgot'])) {
    clearPendingPasswordReset();
    $pendingPasswordReset = null;
    $activePanel = 'login';
    $resetStage = 'request';
    $resetEmail = '';
    $resetOtp = '';
    $resetError = '';
}

$pendingPasswordReset = $_SESSION['password_reset'] ?? null;
if (is_array($pendingPasswordReset)) {
    $expiresAt = (int) ($pendingPasswordReset['expires_at'] ?? 0);
    if ($expiresAt <= time()) {
        clearPendingPasswordReset();
        $pendingPasswordReset = null;
    } else {
        $activePanel = 'forgot';
        $resetStage = !empty($pendingPasswordReset['verified']) ? 'reset' : 'verify';
        $resetUsername = (string) ($pendingPasswordReset['username'] ?? '');
        $resetEmail = (string) ($pendingPasswordReset['email'] ?? '');
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = trim((string) ($_POST['action'] ?? 'login'));

    if (isset($_POST['resend_otp'])) {
        $action = 'request_password_otp';
    }

    if ($action === 'request_password_otp') {
        $activePanel = 'forgot';
        $resetEmail = trim((string) ($_POST['reset_email'] ?? ($pendingPasswordReset['email'] ?? '')));
        $resetToken = (string) ($_POST['csrf_token'] ?? '');
        $resetStage = 'request';

        if (!csrfValidate($resetToken, 'forgot_password')) {
            $resetError = 'Security validation failed. Refresh the page and try again.';
        } elseif ($resetEmail === '') {
            $resetError = 'Enter your email address.';
        } else {
            $normalizedResetEmail = normalizePasswordResetIdentity($resetEmail);

            $stmt = $pdo->prepare('SELECT id, username, email, is_active FROM users WHERE LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1');
            $stmt->execute([$normalizedResetEmail, $normalizedResetEmail]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || empty($user['is_active'])) {
                $resetError = 'We could not find an active account with that email address.';
            } else {
                $otp = generatePasswordResetOtp();
                $otpMeta = createPasswordResetOtp($pdo, (int) $user['id'], (string) $user['email'], $otp, 300);

                $htmlBody = '<div style="font-family:Arial,sans-serif;max-width:480px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;border-radius:12px;background:#ffffff;">'
                    . '<div style="text-align:center;margin-bottom:20px;"><div style="display:inline-block;width:56px;height:56px;line-height:56px;border-radius:50%;background:#e8f1fd;color:#0056b3;font-size:24px;">&#9993;</div></div>'
                    . '<h2 style="color:#0a2540;text-align:center;margin:0 0 10px;font-size:22px;">Verification Code</h2>'
                    . '<p style="color:#556987;text-align:center;margin:0 0 24px;font-size:15px;">Your verification code for Kin Caf&eacute; password reset is:</p>'
                    . '<div style="text-align:center;margin:0 0 24px;padding:16px;background:#f8fafc;border:2px dashed #0056b3;border-radius:10px;font-size:32px;letter-spacing:0.25em;font-weight:bold;color:#0056b3;">'
                    . htmlspecialchars($otp)
                    . '</div>'
                    . '<p style="color:#64748b;font-size:13px;text-align:center;margin:0;">This code expires in 5 minutes. If you did not request this code, you can ignore this email.</p>'
                    . '</div>';

                $mailResult = sendProjectEmail($pdo, [
                    'to_email' => (string) $user['email'],
                    'to_name' => (string) $user['username'],
                    'subject' => 'Kin Cafe Verification Code: ' . $otp,
                    'html_body' => $htmlBody,
                    'text_body' => "Your Kin Cafe verification code is {$otp}.\n\nThis code expires in 5 minutes. If you did not request this code, you can ignore this email.",
                ]);

                if (empty($mailResult['success'])) {
                    clearPasswordResetOtps($pdo, (int) $user['id'], (string) $user['email']);
                    $resetError = (string) ($mailResult['message'] ?? 'Unable to send the verification code.');
                } else {
                    $_SESSION['password_reset'] = [
                        'user_id' => (int) $user['id'],
                        'username' => (string) $user['username'],
                        'email' => (string) $user['email'],
                        'expires_at' => strtotime((string) $otpMeta['expires_at']),
                        'verified' => false,
                    ];
                    $pendingPasswordReset = $_SESSION['password_reset'];
                    $resetStage = 'verify';
                    $resetUsername = (string) $user['username'];
                    $resetEmail = (string) $user['email'];
                    $resetOtp = '';
                    $resetError = '';
                    if (!empty($mailResult['outbox'])) {
                        $success = 'Verification code logged to local outbox: ' . $otp . ' (outbox.php)';
                    }
                    logAuditEvent($pdo, 'password_reset_otp_requested', 'user', (int) $user['id'], [
                        'username' => $user['username'],
                        'method' => 'login_forgot_password',
                    ]);
                }
            }
        }
    } elseif ($action === 'verify_password_otp') {
        $activePanel = 'forgot';
        $resetStage = 'verify';
        $resetOtp = trim((string) ($_POST['reset_otp'] ?? ''));
        $resetToken = (string) ($_POST['csrf_token'] ?? '');

        $pendingPasswordReset = $_SESSION['password_reset'] ?? null;
        if (!csrfValidate($resetToken, 'forgot_password')) {
            $resetError = 'Security validation failed. Refresh the page and try again.';
        } elseif (!is_array($pendingPasswordReset)) {
            $resetError = 'Your verification session has expired. Request a new code.';
            clearPendingPasswordReset();
            $resetStage = 'request';
        } elseif ((int) ($pendingPasswordReset['expires_at'] ?? 0) <= time()) {
            clearPasswordResetOtps($pdo, (int) ($pendingPasswordReset['user_id'] ?? 0), (string) ($pendingPasswordReset['email'] ?? ''));
            clearPendingPasswordReset();
            $pendingPasswordReset = null;
            $resetError = 'Your verification code has expired. Request a new code.';
            $resetStage = 'request';
        } elseif ($resetOtp === '') {
            $resetError = 'Enter the 6-digit verification code.';
        } else {
            $verifyResult = verifyPasswordResetOtp(
                $pdo,
                (int) ($pendingPasswordReset['user_id'] ?? 0),
                (string) ($pendingPasswordReset['email'] ?? ''),
                $resetOtp
            );

            if (empty($verifyResult['success'])) {
                $resetError = (string) ($verifyResult['message'] ?? 'Unable to verify the code.');
                if (strpos(strtolower($resetError), 'request a new otp') !== false) {
                    clearPendingPasswordReset();
                    $pendingPasswordReset = null;
                    $resetStage = 'request';
                }
            } else {
                $_SESSION['password_reset']['verified'] = true;
                $pendingPasswordReset = $_SESSION['password_reset'];
                $resetStage = 'reset';
                $resetError = '';
            }
        }
    } elseif ($action === 'set_new_password') {
        $activePanel = 'forgot';
        $resetStage = 'reset';
        $resetToken = (string) ($_POST['csrf_token'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        $pendingPasswordReset = $_SESSION['password_reset'] ?? null;
        if (!csrfValidate($resetToken, 'forgot_password')) {
            $resetError = 'Security validation failed. Refresh the page and try again.';
        } elseif (!is_array($pendingPasswordReset) || empty($pendingPasswordReset['verified'])) {
            $resetError = 'Your session has expired. Please request a new code.';
            clearPendingPasswordReset();
            $pendingPasswordReset = null;
            $resetStage = 'request';
        } elseif (strlen($newPassword) < 8) {
            $resetError = 'New password must be at least 8 characters.';
        } elseif (passwordContainsWhitespace($newPassword)) {
            $resetError = 'Password cannot contain spaces.';
        } elseif ($newPassword !== $confirmPassword) {
            $resetError = 'Passwords do not match.';
        } else {
            $updatePasswordStmt = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
            $updatePasswordStmt->execute([
                password_hash($newPassword, PASSWORD_DEFAULT),
                (int) $pendingPasswordReset['user_id'],
            ]);
            clearPasswordResetOtps($pdo, (int) $pendingPasswordReset['user_id'], (string) $pendingPasswordReset['email']);
            logAuditEvent($pdo, 'password_reset', 'user', (int) $pendingPasswordReset['user_id'], [
                'username' => $pendingPasswordReset['username'],
                'method' => 'login_forgot_password_otp',
            ]);

            $success = 'Password reset successfully! You can now sign in with your new password.';
            $mailResult = sendProjectEmail($pdo, [
                'to_email' => (string) $pendingPasswordReset['email'],
                'to_name' => (string) $pendingPasswordReset['username'],
                'subject' => 'Kin Cafe Password Reset Confirmation',
                'html_body' => '<p>Your Kin Cafe account password was reset successfully.</p><p>If you did not make this change, contact a supervisor immediately.</p>',
                'text_body' => "Your Kin Cafe account password was reset successfully.\n\nIf you did not make this change, contact a supervisor immediately.",
            ]);

            $loginUsername = (string) $pendingPasswordReset['username'];
            clearPendingPasswordReset();
            $pendingPasswordReset = null;
            $resetUsername = '';
            $resetEmail = '';
            $resetOtp = '';
            $resetStage = 'request';
            $activePanel = 'login';
        }
    } else {
        $loginUsername = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $loginToken = (string) ($_POST['csrf_token'] ?? '');

        if (!csrfValidate($loginToken, 'login')) {
            $error = 'Security validation failed. Refresh the page and try again.';
        } else {
            $lockStatus = getLoginLockoutStatus($pdo, $loginUsername);
            if (!empty($lockStatus['locked'])) {
                $loginTimerSeconds = (int) $lockStatus['remaining_seconds'];
                $loginTimerType = 'lockout';
                $error = formatLoginCooldownMessage($loginTimerSeconds);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
                $stmt->execute([$loginUsername]);
                $user = $stmt->fetch();

                if ($user && !empty($user['is_active']) && password_verify($password, $user['password'])) {
                    clearFailedLoginAttempts($pdo, $loginUsername);
                    $tabId = authTabId();
                    authLoginToTab($pdo, $tabId, $user);
                    authBootstrap($pdo);
                    logAuditEvent($pdo, 'login', 'user', (int) $user['id'], ['username' => $user['username'], 'tab' => $tabId]);
                    header('Location: dashboard.php?tab=' . urlencode($tabId));
                    exit;
                }

                $lockStatus = recordFailedLoginAttempt($pdo, $loginUsername);
                if (!empty($lockStatus['locked'])) {
                    $loginTimerSeconds = (int) $lockStatus['remaining_seconds'];
                    $loginTimerType = 'lockout';
                    $error = formatLoginCooldownMessage($loginTimerSeconds);
                } else {
                    $attemptsLeft = (int) ($lockStatus['attempts_remaining'] ?? 0);
                    $loginTimerSeconds = 0;
                    $loginTimerType = '';
                    $error = 'Invalid username, password, or inactive account.';
                    if ($attemptsLeft > 0) {
                        $error .= ' ' . $attemptsLeft . ' attempt' . ($attemptsLeft === 1 ? '' : 's') . ' remaining before a 2-minute cooldown.';
                    }
                }
            }
        }
    }
} else {
    // Check if the current client is locked out on initial page load
    $ipLockStatus = getLoginLockoutStatus($pdo, '', authClientIp());
    if (!empty($ipLockStatus['locked'])) {
        $loginTimerSeconds = (int) $ipLockStatus['remaining_seconds'];
        $loginTimerType = 'lockout';
        $error = formatLoginCooldownMessage($loginTimerSeconds);
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <?php
    $brandLogoPath = 'assets/images/kin-cafe-logo.jpg';
    $brandLogoVersion = @filemtime(__DIR__ . '/assets/images/kin-cafe-logo.jpg') ?: time();
    $brandLogoUrl = $brandLogoPath . '?v=' . $brandLogoVersion;
    ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kin Café</title>
    <link rel="icon" type="image/jpeg" href="<?php echo htmlspecialchars($brandLogoUrl); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,600;9..144,700&family=Manrope:wght@500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --ink: #2a1d16;
            --muted: rgba(255, 247, 240, 0.72);
            --glass: rgba(255, 252, 248, 0.88);
            --line: rgba(42, 29, 22, 0.12);
            --accent: #6f4a33;
            --accent-deep: #563828;
        }

        * { box-sizing: border-box; }

        body.login-page {
            margin: 0;
            min-height: 100vh;
            font-family: 'Manrope', sans-serif;
            color: var(--ink);
            background-color: #2a1d16;
            background-image: url('assets/images/KinBG.png');
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
        }

        body.login-page::before {
            content: '';
            position: fixed;
            inset: 0;
            background:
                radial-gradient(circle at 18% 20%, rgba(255, 214, 170, 0.18), transparent 36%),
                linear-gradient(180deg, rgba(18, 12, 9, 0.42), rgba(18, 12, 9, 0.72));
            pointer-events: none;
        }

        .login-shell {
            position: relative;
            z-index: 1;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: clamp(20px, 4vw, 48px);
        }

        .login-panel {
            width: min(100%, 420px);
            animation: loginRise 520ms cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        @keyframes loginRise {
            from { opacity: 0; transform: translateY(18px) scale(0.985); }
            to { opacity: 1; transform: none; }
        }

        .login-card {
            background: var(--glass);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            border: 1px solid rgba(255, 255, 255, 0.35);
            border-radius: 28px;
            box-shadow: 0 24px 60px rgba(10, 6, 4, 0.35);
            overflow: hidden;
        }

        .login-card-head {
            padding: 28px 28px 8px;
            text-align: center;
        }

        .brand-logo img {
            width: min(148px, 46vw);
            height: auto;
            display: block;
            margin: 0 auto 14px;
            border-radius: 50%;
            box-shadow: 0 10px 28px rgba(42, 29, 22, 0.18);
        }

        .brand-title {
            margin: 0;
            font-family: 'Fraunces', Georgia, serif;
            font-size: clamp(1.7rem, 4vw, 2rem);
            font-weight: 700;
            letter-spacing: -0.03em;
            color: var(--ink);
        }

        .login-card-body {
            padding: 18px 28px 28px;
        }

        .login-form-stack,
        .forgot-password-panel .login-form-stack {
            display: grid;
            gap: 14px;
        }

        .login-field label {
            display: block;
            margin: 0 0 6px;
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: rgba(42, 29, 22, 0.58);
        }

        .login-field input {
            width: 100%;
            min-height: 52px;
            border-radius: 14px;
            border: 1px solid var(--line);
            background: rgba(255, 255, 255, 0.72);
            padding: 0 16px;
            font: inherit;
            font-size: 1rem;
            color: var(--ink);
            outline: none;
            transition: border-color 160ms ease, box-shadow 160ms ease, background 160ms ease;
        }

        .login-field input::placeholder {
            color: var(--ink);
            opacity: 0.38;
        }

        .login-field .kc-password-wrap {
            position: relative;
        }

        .login-field .kc-password-wrap input {
            padding-right: 52px;
        }

        .kc-password-toggle {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            width: 36px;
            height: 36px;
            border: 0;
            background: transparent;
            color: rgba(42, 29, 22, 0.55);
            cursor: pointer;
            display: grid;
            place-items: center;
            padding: 0;
        }

        .kc-password-toggle svg {
            width: 20px;
            height: 20px;
        }

        .login-form-meta {
            display: flex;
            justify-content: flex-end;
            min-height: 20px;
        }

        .forgot-password-trigger {
            border: 0;
            background: transparent;
            padding: 0;
            color: var(--accent);
            font: inherit;
            font-size: 0.9rem;
            font-weight: 700;
            cursor: pointer;
        }

        .forgot-password-trigger:hover,
        .forgot-password-trigger:focus {
            color: var(--accent-deep);
            text-decoration: underline;
        }

        .login-submit {
            width: 100%;
            min-height: 52px;
            border: 0;
            border-radius: 14px;
            background: linear-gradient(135deg, var(--accent) 0%, var(--accent-deep) 100%);
            color: #fffaf4;
            font: inherit;
            font-size: 1rem;
            font-weight: 700;
            cursor: pointer;
            transition: transform 160ms ease, filter 160ms ease;
        }

        .login-submit:hover {
            filter: brightness(1.05);
            transform: translateY(-1px);
        }

        .login-alert {
            margin: 0 0 14px;
            padding: 12px 14px;
            border-radius: 14px;
            font-size: 0.92rem;
            line-height: 1.45;
        }

        .login-alert.is-error {
            background: rgba(176, 58, 46, 0.1);
            color: #8a2f26;
        }

        .login-alert.is-success {
            background: rgba(34, 120, 78, 0.1);
            color: #1f6b45;
        }

        .login-cooldown-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 0 0 16px;
            padding: 10px 14px;
            background: #fff7ed;
            border: 1px solid #fed7aa;
            border-radius: 12px;
            box-shadow: 0 2px 6px rgba(234, 88, 12, 0.05);
            transition: all 0.3s ease;
        }

        .login-cooldown-label {
            font-size: 0.92rem;
            font-weight: 700;
            color: #9a3412;
            letter-spacing: -0.01em;
        }

        .login-cooldown-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 60px;
            padding: 4px 12px;
            background: #ffedd5;
            border-radius: 8px;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-weight: 800;
            font-size: 0.96rem;
            color: #c2410c;
            letter-spacing: 0.04em;
        }

        .login-cooldown-card.is-success-state {
            background: #f0fdf4;
            border-color: #bbf7d0;
        }

        .login-cooldown-card.is-success-state .login-cooldown-label {
            color: #166534;
        }

        .login-cooldown-card.is-success-state .login-cooldown-badge {
            background: #dcfce7;
            color: #15803d;
        }

        .login-submit:disabled {
            opacity: 0.55;
            cursor: not-allowed;
            filter: grayscale(0.5);
        }

        .login-card {
            border-top: 5px solid transparent;
            transition: border-color 0.25s ease;
        }

        .login-card.is-forgot-mode {
            border-top: 5px solid var(--accent);
            background: var(--glass);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
        }

        .login-card.is-forgot-mode .login-card-head {
            display: none;
        }

        .login-card.is-forgot-mode .login-card-body {
            padding-top: 34px;
        }

        .forgot-password-panel {
            display: none;
        }

        .forgot-password-panel.is-open {
            display: block;
            animation: loginRise 360ms ease both;
        }

        /* Kin Cafe Warm Theme - Forgot Password */
        .fp-badge {
            width: 58px;
            height: 58px;
            border-radius: 50%;
            background: #f5ece2;
            border: 1px solid rgba(111, 74, 51, 0.16);
            color: var(--accent);
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 16px;
            box-shadow: 0 6px 16px rgba(42, 29, 22, 0.08);
        }

        .fp-title {
            margin: 0 0 6px;
            font-family: 'Fraunces', Georgia, serif;
            font-size: 1.85rem;
            font-weight: 700;
            color: var(--ink);
            text-align: center;
            letter-spacing: -0.02em;
        }

        .fp-subtitle {
            margin: 0 auto 24px;
            font-size: 0.92rem;
            color: rgba(42, 29, 22, 0.68);
            text-align: center;
            line-height: 1.5;
            max-width: 320px;
        }

        .fp-subtitle strong {
            color: var(--ink);
            font-weight: 700;
        }

        .fp-field {
            margin-bottom: 6px;
            text-align: left;
        }

        .fp-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
            color: var(--ink);
            font-size: 0.92rem;
            letter-spacing: -0.01em;
        }

        .fp-input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .fp-input-icon {
            position: absolute;
            left: 14px;
            width: 18px;
            height: 18px;
            color: rgba(42, 29, 22, 0.45);
            pointer-events: none;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .fp-input {
            width: 100%;
            min-height: 52px;
            border: 1px solid var(--line);
            border-radius: 14px;
            background: rgba(255, 255, 255, 0.75);
            padding: 0 16px 0 44px;
            font: inherit;
            font-size: 0.98rem;
            color: var(--ink);
            outline: none;
            transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
        }

        .fp-input:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(111, 74, 51, 0.15);
            background: rgba(255, 255, 255, 0.95);
        }

        .fp-input::placeholder {
            color: rgba(42, 29, 22, 0.4);
            letter-spacing: normal;
        }

        .fp-input.is-otp {
            letter-spacing: 0.24em;
            font-weight: 700;
            font-size: 1.2rem;
            text-align: center;
            padding: 0 14px 0 38px;
        }

        .fp-btn-primary {
            width: 100%;
            min-height: 52px;
            border: none;
            border-radius: 14px;
            background: linear-gradient(135deg, var(--accent) 0%, var(--accent-deep) 100%);
            color: #fffaf4;
            font: inherit;
            font-size: 1rem;
            font-weight: 700;
            cursor: pointer;
            margin-top: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: filter 160ms ease, transform 160ms ease, box-shadow 160ms ease;
            box-shadow: 0 8px 18px rgba(86, 56, 40, 0.22);
        }

        .fp-btn-primary:hover {
            filter: brightness(1.08);
            transform: translateY(-1px);
            box-shadow: 0 10px 22px rgba(86, 56, 40, 0.32);
        }

        .fp-btn-primary:active {
            transform: scale(0.99);
        }

        .fp-footer {
            border-top: 1px solid var(--line);
            margin-top: 24px;
            padding-top: 18px;
            text-align: center;
            font-size: 0.9rem;
            color: rgba(42, 29, 22, 0.65);
        }

        .fp-link {
            color: var(--accent);
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            border: none;
            background: none;
            padding: 0;
            font: inherit;
        }

        .fp-link:hover {
            color: var(--accent-deep);
            text-decoration: underline;
        }

        .login-form-stack.is-hidden {
            display: none;
        }

        @media (max-width: 480px) {
            .login-card-head,
            .login-card-body {
                padding-left: 20px;
                padding-right: 20px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .login-panel,
            .forgot-password-panel.is-open {
                animation: none;
            }
        }
    </style>
</head>
<body class="login-page">
    <div class="login-shell">
        <div class="login-panel">
            <div class="login-card<?php echo $activePanel === 'forgot' ? ' is-forgot-mode' : ''; ?>">
                <div class="login-card-head">
                    <div class="brand-logo">
                        <img src="<?php echo htmlspecialchars($brandLogoUrl); ?>" alt="Kin Café">
                    </div>
                    <h1 class="brand-title">Kin Café</h1>
                </div>
                <div class="login-card-body">
                    <?php if ($success): ?>
                        <div class="login-alert is-success"><?php echo htmlspecialchars($success); ?></div>
                    <?php endif; ?>
                    <?php if ($error): ?>
                        <div class="login-alert is-error">
                            <?php echo htmlspecialchars($error); ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($loginTimerSeconds > 0): ?>
                        <div class="login-cooldown-card" id="loginAlertTimer" data-timer="<?php echo (int) $loginTimerSeconds; ?>" data-timer-type="<?php echo htmlspecialchars($loginTimerType); ?>">
                            <span class="login-cooldown-label">
                                <?php echo $loginTimerType === 'lockout' ? 'Cooldown active - try again in:' : 'Attempts reset in:'; ?>
                            </span>
                            <span class="login-cooldown-badge" id="loginTimerDigits">02:00</span>
                        </div>
                    <?php endif; ?>
                    <?php if ($resetError): ?>
                        <div class="login-alert is-error"><?php echo htmlspecialchars($resetError); ?></div>
                    <?php endif; ?>

                    <form method="post" class="login-form-stack<?php echo $activePanel === 'forgot' ? ' is-hidden' : ''; ?>" id="loginForm">
                        <input type="hidden" name="action" value="login">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken('login')); ?>">
                        <div class="login-field">
                            <label for="username">Username</label>
                            <input type="text" name="username" id="username" value="<?php echo htmlspecialchars($loginUsername); ?>" required autocomplete="username" placeholder="Username">
                        </div>
                        <div class="login-field">
                            <label for="password">Password</label>
                            <input type="password" name="password" id="password" required autocomplete="current-password" placeholder="••••••••" data-no-spaces="1">
                        </div>
                        <div class="login-form-meta">
                            <button type="button" class="forgot-password-trigger" id="forgotPasswordTrigger" aria-controls="forgotPasswordPanel" aria-expanded="<?php echo $activePanel === 'forgot' ? 'true' : 'false'; ?>">Forgot password?</button>
                        </div>
                        <button type="submit" class="login-submit">Sign In</button>
                    </form>

                    <div class="forgot-password-panel<?php echo $activePanel === 'forgot' ? ' is-open' : ''; ?>" id="forgotPasswordPanel">
                        <?php if ($resetStage === 'verify'): ?>
                            <!-- STEP 2: ENTER VERIFICATION CODE -->
                            <div class="fp-badge">
                                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                </svg>
                            </div>
                            <h2 class="fp-title">Enter verification code</h2>
                            <p class="fp-subtitle">An OTP was sent to <strong><?php echo htmlspecialchars($resetEmail); ?></strong>. It expires in 5 minutes.</p>

                            <form method="post" class="fp-form" id="verifyOtpForm">
                                <input type="hidden" name="action" value="verify_password_otp">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken('forgot_password')); ?>">
                                
                                <div class="fp-field">
                                    <label class="fp-label" for="reset_otp">6-Digit Code</label>
                                    <div class="fp-input-wrap">
                                        <span class="fp-input-icon">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <circle cx="12" cy="12" r="10"></circle>
                                                <polyline points="12 6 12 12 16 14"></polyline>
                                            </svg>
                                        </span>
                                        <input type="text" name="reset_otp" id="reset_otp" class="fp-input is-otp" placeholder="Enter 6-digit code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required autofocus>
                                    </div>
                                </div>

                                <button type="submit" class="fp-btn-primary">Verify OTP</button>

                                <div class="fp-footer">
                                    Need a new code? <button type="submit" name="resend_otp" value="1" class="fp-link" formnovalidate>Send again</button>
                                </div>
                                <div style="text-align: center; margin-top: 12px;">
                                    <a href="index.php?cancel_reset=1" class="fp-link" style="color: rgba(42, 29, 22, 0.7); font-size: 0.88rem; font-weight: normal;">Back to <strong style="color: var(--accent);">Login</strong></a>
                                </div>
                            </form>

                        <?php elseif ($resetStage === 'reset'): ?>
                            <!-- STEP 3: CREATE NEW PASSWORD -->
                            <div class="fp-badge">
                                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M21 2l-2 2m-1.5 1.5L16 7l-1.5-1.5L13 7l-2-2"></path>
                                    <circle cx="7.5" cy="15.5" r="5.5"></circle>
                                </svg>
                            </div>
                            <h2 class="fp-title">Reset password</h2>
                            <p class="fp-subtitle">Your code was verified. Create a new password for <strong><?php echo htmlspecialchars($resetUsername ?: $resetEmail); ?></strong>.</p>

                            <form method="post" class="fp-form" id="setNewPasswordForm">
                                <input type="hidden" name="action" value="set_new_password">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken('forgot_password')); ?>">

                                <div class="fp-field">
                                    <label class="fp-label" for="new_password">New Password</label>
                                    <div class="fp-input-wrap">
                                        <span class="fp-input-icon">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                            </svg>
                                        </span>
                                        <input type="password" name="new_password" id="new_password" class="fp-input" placeholder="At least 8 characters" minlength="8" required data-no-spaces="1" autofocus>
                                    </div>
                                </div>

                                <div class="fp-field" style="margin-top: 14px;">
                                    <label class="fp-label" for="confirm_password">Confirm Password</label>
                                    <div class="fp-input-wrap">
                                        <span class="fp-input-icon">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                            </svg>
                                        </span>
                                        <input type="password" name="confirm_password" id="confirm_password" class="fp-input" placeholder="Repeat your new password" minlength="8" required data-no-spaces="1">
                                    </div>
                                </div>

                                <button type="submit" class="fp-btn-primary">Update Password</button>

                                <div class="fp-footer">
                                    Back to <a href="index.php?cancel_reset=1" class="fp-link">Login</a>
                                </div>
                            </form>

                        <?php else: ?>
                            <!-- STEP 1: FORGOT PASSWORD (REQUEST EMAIL) -->
                            <div class="fp-badge">
                                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                                    <polyline points="22,6 12,13 2,6"></polyline>
                                </svg>
                            </div>
                            <h2 class="fp-title">Forgot password?</h2>
                            <p class="fp-subtitle">Enter your email to receive a verification code.</p>

                            <form method="post" class="fp-form" id="requestOtpForm">
                                <input type="hidden" name="action" value="request_password_otp">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken('forgot_password')); ?>">

                                <div class="fp-field">
                                    <label class="fp-label" for="reset_email">Email Address</label>
                                    <div class="fp-input-wrap">
                                        <span class="fp-input-icon">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                                                <polyline points="22,6 12,13 2,6"></polyline>
                                            </svg>
                                        </span>
                                        <input type="text" name="reset_email" id="reset_email" class="fp-input" value="<?php echo htmlspecialchars($resetEmail); ?>" placeholder="Enter your email" required autofocus>
                                    </div>
                                </div>

                                <button type="submit" class="fp-btn-primary">Send OTP</button>

                                <div class="fp-footer">
                                    Back to <button type="button" class="fp-link" id="fpBackToLogin">Login</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
    (function () {
        const key = 'kc_tab_id';
        const params = new URLSearchParams(window.location.search);
        const isSessionTab = function (value) {
            return /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(String(value || '')) || String(value || '') === 'default' || /^[0-9a-f]{20,}$/i.test(String(value || ''));
        };
        let tab = params.get('tab');
        if (!tab || !isSessionTab(tab)) {
            tab = sessionStorage.getItem(key);
            if (!tab || !isSessionTab(tab)) {
                tab = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : (Math.random().toString(16).slice(2) + Date.now().toString(16));
                sessionStorage.setItem(key, tab);
            }
            params.set('tab', tab);
            window.location.replace(window.location.pathname + '?' + params.toString() + window.location.hash);
            return;
        }
        sessionStorage.setItem(key, tab);
    })();

    (function () {
        const params = new URLSearchParams(window.location.search);
        if (params.get('logged_out') === '1') {
            try {
                sessionStorage.removeItem('kc_tab_id');
            } catch (e) {}
            params.delete('logged_out');
            const next = window.location.pathname + (params.toString() ? '?' + params.toString() : '') + window.location.hash;
            window.history.replaceState({}, '', next);
        }
        // After logout, Back should not restore a cached admin page.
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                window.location.reload();
            }
        });
    })();

    (function () {
        const trigger = document.getElementById('forgotPasswordTrigger');
        const panel = document.getElementById('forgotPasswordPanel');
        const backBtn = document.getElementById('fpBackToLogin');
        const loginForm = document.getElementById('loginForm');
        const loginCard = document.querySelector('.login-card');
        if (!trigger || !panel) return;

        function setPanelState(isOpen) {
            panel.classList.toggle('is-open', isOpen);
            trigger.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            if (loginForm) loginForm.classList.toggle('is-hidden', isOpen);
            if (loginCard) loginCard.classList.toggle('is-forgot-mode', isOpen);
        }

        trigger.addEventListener('click', function (e) {
            e.preventDefault();
            setPanelState(true);
        });
        if (backBtn) {
            backBtn.addEventListener('click', function (e) {
                e.preventDefault();
                setPanelState(false);
            });
        }
    })();

    (function () {
        const timerCard = document.getElementById('loginAlertTimer');
        const timerDigits = document.getElementById('loginTimerDigits');
        const submitBtn = document.querySelector('.login-submit');
        const loginForm = document.getElementById('loginForm');
        if (!timerCard || !timerDigits) return;

        let remaining = parseInt(timerCard.getAttribute('data-timer') || '0', 10);
        const type = timerCard.getAttribute('data-timer-type') || 'reset';
        if (remaining <= 0) return;

        function formatTime(sec) {
            const m = Math.floor(sec / 60);
            const s = sec % 60;
            return String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
        }

        function tick() {
            if (remaining <= 0) {
                timerDigits.textContent = '00:00';
                timerCard.classList.add('is-success-state');
                const label = timerCard.querySelector('.login-cooldown-label');
                if (label) {
                    label.textContent = type === 'lockout'
                        ? 'Cooldown expired - you may now sign in'
                        : 'Attempts reset - 3 attempts available';
                }
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Sign In';
                }
                return;
            }

            timerDigits.textContent = formatTime(remaining);
            if (type === 'lockout' && submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Locked (' + formatTime(remaining) + ')';
            }
            remaining--;
            setTimeout(tick, 1000);
        }

        tick();

        if (type === 'lockout' && loginForm) {
            loginForm.addEventListener('submit', function (e) {
                if (remaining > 0) {
                    e.preventDefault();
                    return false;
                }
            });
        }
    })();
    </script>
    <script src="assets/js/password-toggle.js"></script>
</body>
</html>
