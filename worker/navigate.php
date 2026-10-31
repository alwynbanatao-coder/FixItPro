<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);

redirect('/worker/dashboard.php#active-job');
