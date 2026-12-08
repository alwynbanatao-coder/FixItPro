<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirectToDashboard();
verifyCsrf();
$user=getCurrentUser();
try {
    $sent=sendAccountToken(getDB(),(int)$user['id'],'verify');
    flash($sent?'success':'info',$sent?'Verification email sent — check your inbox.':'Your email is already verified.');
} catch (Throwable $exception) {
    flash('error',$exception instanceof DomainException?$exception->getMessage():'We could not prepare a verification email. Please try again later.');
    if (!$exception instanceof DomainException) error_log('Verification email could not be prepared or sent.');
}
redirectToDashboard();