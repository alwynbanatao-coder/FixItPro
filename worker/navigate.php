<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);

$bookingId = filter_var($_GET['booking_id'] ?? null, FILTER_VALIDATE_INT);
redirect('/worker/dashboard.php' . ($bookingId > 0 ? '?booking_id=' . $bookingId : '') . '#activeJobHandoffSection');
