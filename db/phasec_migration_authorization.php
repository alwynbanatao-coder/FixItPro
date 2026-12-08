<?php
declare(strict_types=1);

function phaseCMigrationTargetAuthorized(PDO $pdo, string $target, array $isolatedTargets): bool {
    if (PHP_SAPI !== 'cli' || getenv('DB_NAME') !== $target || $pdo->inTransaction()) {
        return false;
    }

    $identity = $pdo->query('SELECT DATABASE() db,@@port port')->fetch(PDO::FETCH_ASSOC);
    if (($identity['db'] ?? null) !== $target || (int)($identity['port'] ?? 0) !== 3307) {
        return false;
    }
    if (in_array($target, $isolatedTargets, true)) {
        return true;
    }
    if ($target !== 'skilledworker_backupdb'
        || !defined('DB_NAME') || DB_NAME !== $target
        || !defined('DB_HOST') || DB_HOST !== '127.0.0.1'
        || getenv('FIXITPRO_PHASEC_DEPLOY_APPROVAL') !== 'APPROVED_SKILLEDWORKER_BACKUPDB_3307') {
        return false;
    }

    $activeQueries = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST
        WHERE DB=DATABASE() AND ID<>CONNECTION_ID() AND COMMAND<>'Sleep'")->fetchColumn();
    $activeTransactions = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX t
        JOIN information_schema.PROCESSLIST p ON p.ID=t.trx_mysql_thread_id
        WHERE p.DB=DATABASE() AND p.ID<>CONNECTION_ID()")->fetchColumn();

    return $activeQueries === 0 && $activeTransactions === 0;
}
