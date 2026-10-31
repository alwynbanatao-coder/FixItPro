<?php
/**
 * Descriptive Analytics Page (Deprecated & Removed)
 * Excluded from the research scope; redirects to Admin Dashboard.
 */
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_ADMIN);
redirect('/admin/dashboard.php');
