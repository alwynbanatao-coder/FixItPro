<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_ADMIN);

// Backward compatibility redirect to consolidated Complaints & Disputes center
$params = $_GET;
if (!isset($params['tab'])) {
    $params['tab'] = 'reports';
}
redirect('/admin/complaints.php?' . http_build_query($params));
