<?php
require_once __DIR__ . '/config.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

/**
 * Send an email via Gmail SMTP with fallback to local file logging.
 * 
 * SETUP REQUIRED:
 * 1. Copy includes/config.local.example.php to includes/config.local.php
 * 2. Fill in SMTP_USERNAME and SMTP_APP_PASSWORD with real credentials
 * 3. See config.local.example.php for detailed instructions
 * 
 * FALLBACK:
 * - If SMTP_USERNAME or SMTP_APP_PASSWORD contain placeholders, or if SMTP fails,
 *   the email is logged to storage/mail_log.txt for local testing/debugging unless disabled
 * - This fallback is NOT suitable for production; ensure SMTP credentials are configured
 * 
 * @param string $to       Email address recipient
 * @param string $subject  Email subject
 * @param string $bodyHtml Email body (HTML format)
 * @param bool   $allowFallbackLogging Whether failed email contents may be written to the local fallback log
 * @return bool True if sent via SMTP or logged to file; false if neither succeeded
 */
function sendAppEmail(string $to, string $subject, string $bodyHtml, bool $allowFallbackLogging = true): bool {
    $isTestDatabase = defined('DB_NAME')
        && is_string(DB_NAME)
        && preg_match('/_test$/D', DB_NAME) === 1;

    if ($isTestDatabase) {
        // Explicit isolated-test transport; never enabled for a non-_test database.
        if (is_callable($GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'] ?? null)) {
            return (bool)($GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'])($to, $subject, $bodyHtml);
        }
        if (!$allowFallbackLogging) {
            return false;
        }
        return logAppEmail($to, $subject, $bodyHtml);
    }

    // Demo accounts OTP routing: forward demo accounts (@example.com) to the configured Gmail address
    $originalRecipient = $to;
    $overrideEmail = defined('DEMO_OTP_OVERRIDE_EMAIL') ? DEMO_OTP_OVERRIDE_EMAIL : null;
    if (!empty($overrideEmail)) {
        $lowerTo = strtolower($to);
        $isDemoEmail = str_ends_with($lowerTo, '@example.com')
                    || str_ends_with($lowerTo, '@example.invalid')
                    || str_ends_with($lowerTo, '@example.org');
        if ($isDemoEmail) {
            $to = $overrideEmail;
            $subject = "[Demo: {$originalRecipient}] " . $subject;
            $bodyHtml = "<div style='padding:12px 16px;margin-bottom:18px;background:#fef3c7;border-left:4px solid #f59e0b;color:#92400e;font-size:14px;border-radius:4px;font-family:sans-serif;'>"
                      . "<strong>FixItPro Demo Account OTP Notice:</strong><br>"
                      . "This verification code was generated for demo account: <strong>" . htmlspecialchars($originalRecipient) . "</strong>."
                      . "</div>" . $bodyHtml;
        }
    }

    // Check if SMTP credentials are configured (not placeholders)
    $hasSmtpConfig = (
        defined('SMTP_USERNAME') && 
        defined('SMTP_APP_PASSWORD') && 
        SMTP_USERNAME !== 'your-gmail-address@gmail.com' &&
        SMTP_USERNAME !== 'your-email@gmail.com' &&
        SMTP_APP_PASSWORD !== 'xxxx xxxx xxxx xxxx' &&
        SMTP_APP_PASSWORD !== 'your-16-char-app-password' &&
        !empty(SMTP_USERNAME) &&
        !empty(SMTP_APP_PASSWORD)
    );

    // Try SMTP delivery if configured
    if ($hasSmtpConfig) {
        try {
            require_once BASE_PATH . '/vendor/autoload.php';
            
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = SMTP_HOST;
            $mail->Port       = SMTP_PORT;
            $mail->SMTPAuth   = true;
            $mail->Username   = SMTP_USERNAME;
            $mail->Password   = SMTP_APP_PASSWORD;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;

            $mail->setFrom(SMTP_USERNAME, SMTP_FROM_NAME);
            $mail->addAddress($to);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $bodyHtml;
            $mail->AltBody = strip_tags($bodyHtml); // Plain text fallback

            $mail->send();
            return true;
        } catch (Exception $e) {
            if ($allowFallbackLogging) {
                error_log('PHPMailer Error: ' . $e->getMessage());
            }
        }
    }

    if (!$allowFallbackLogging) {
        return false;
    }

    // Fallback: Log email to file for development/testing
    // This is not a production-suitable delivery method; ensure SMTP is configured for real use
    return logAppEmail($to, $subject, $bodyHtml);
}

function logAppEmail(string $to, string $subject, string $bodyHtml): bool {
    $storageDir = BASE_PATH . '/storage';
    if (!is_dir($storageDir) && !mkdir($storageDir, 0775, true) && !is_dir($storageDir)) {
        return false;
    }
    $logFile = $storageDir . '/mail_log.txt';
    $logEntry = "To: {$to}\nSubject: {$subject}\nBody:\n{$bodyHtml}\n---\n";
    $logWritten = file_put_contents($logFile, $logEntry, FILE_APPEND) !== false;

    return $logWritten;
}
