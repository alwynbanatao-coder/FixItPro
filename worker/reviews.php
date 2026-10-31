<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);

// Redirect to unified Reports & Reviews section
header('Location: ' . BASE_URL . '/worker/reports.php#reviews', true, 301);
exit;
