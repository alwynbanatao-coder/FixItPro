<?php
require_once __DIR__.'/test_http_guard.php';
if(DB_NAME !== 'fixitpro_phase5_final_run_test' || !in_array(PHP_SAPI,['cli','cli-server'],true)) throw new RuntimeException('Exact isolated database required.');
require_once __DIR__.'/../includes/db.php';
if(getDB()->query('SELECT DATABASE()')->fetchColumn() !== DB_NAME) throw new RuntimeException('Connected database mismatch.');
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'] = static function(): bool { return true; }; // Never SMTP.
