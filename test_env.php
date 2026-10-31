<?php
require_once __DIR__ . '/includes/auth.php';
echo "isLoggedIn: " . (isLoggedIn() ? 'yes' : 'no') . "\n";
echo "hasRole: " . (hasRole(ROLE_WORKER) ? 'yes' : 'no') . "\n";
requireLogin(ROLE_WORKER);
echo "SUCCESS: did not redirect!\n";
