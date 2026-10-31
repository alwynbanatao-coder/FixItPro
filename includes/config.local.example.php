<?php
// ============================================================
// FixItPro — Local Configuration Example
// Copy this file to includes/config.local.php and update credentials.
// ============================================================

// Canonical application origin used for security-sensitive email links.
// Keep the installation path in BASE_URL only; APP_URL must have no path.
// Local development may use HTTP, but only with a loopback hostname.
define('APP_ENV', 'development');
define('APP_URL', 'http://localhost');
define('BASE_URL', '/Skilledworkers2');

// Database Configuration (Optional overrides)
// define('DB_HOST', '127.0.0.1');
// define('DB_PORT', 3307);
// define('DB_NAME', 'skilledworkers');
// define('DB_USER', 'root');
// define('DB_PASS', '');

// Google OAuth
define('GOOGLE_CLIENT_ID', 'YOUR_GOOGLE_CLIENT_ID.apps.googleusercontent.com');
define('GOOGLE_CLIENT_SECRET', 'YOUR_GOOGLE_CLIENT_SECRET');
// Optional only when it exactly matches APP_URL + BASE_URL + /google_login.php.
// Register this exact callback URI with Google Cloud Console.
// define('GOOGLE_REDIRECT_URI', 'http://localhost/Skilledworkers2/google_login.php');

// SMTP Email Configuration (Gmail App Password or custom SMTP)
define('SMTP_USERNAME', 'your-email@gmail.com');
define('SMTP_APP_PASSWORD', 'your-16-char-app-password');
// define('SMTP_HOST', 'smtp.gmail.com');
// define('SMTP_PORT', 587);

// Replace with a monitored address before publishing the legal pages.
define('LEGAL_CONTACT_EMAIL', 'privacy-contact@example.invalid');
