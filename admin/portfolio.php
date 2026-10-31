<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_ADMIN);

// Backward compatibility redirect to consolidated Verifications hub
$params = $_GET;
if (!isset($params['type'])) {
    $params['type'] = 'portfolio';
}
redirect('/admin/verifications.php?' . http_build_query($params));
