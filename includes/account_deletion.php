<?php

function submitAccountDeletionRequest(PDO $pdo, int $userId): int {
    if ($userId <= 0) {
        throw new InvalidArgumentException('A signed-in account is required.');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $userStmt = $pdo->prepare("
            SELECT id, name, email, role, is_active
            FROM users
            WHERE id=?
            FOR UPDATE
        ");
        $userStmt->execute([$userId]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || !(int)$user['is_active'] || !in_array($user['role'], ['customer', 'worker'], true)) {
            throw new RuntimeException('Only an active customer or worker can request account deletion.');
        }

        $pendingStmt = $pdo->prepare("
            SELECT id FROM account_deletion_requests
            WHERE user_id=? AND status='pending'
            ORDER BY id DESC
            LIMIT 1
        ");
        $pendingStmt->execute([$userId]);
        $requestId = (int)($pendingStmt->fetchColumn() ?: 0);
        if ($requestId === 0) {
            $pdo->prepare("
                INSERT INTO account_deletion_requests (user_id, status)
                VALUES (?, 'pending')
            ")->execute([$userId]);
            $requestId = (int)$pdo->lastInsertId();
        }

        $admins = $pdo->query("
            SELECT id FROM users
            WHERE role='admin' AND is_active=1
            ORDER BY id
        ")->fetchAll(PDO::FETCH_COLUMN);
        $notification = $pdo->prepare("
            INSERT IGNORE INTO notifications (user_id,title,message,type,dedupe_key)
            VALUES (?, 'Account deletion request', ?, 'account', ?)
        ");
        foreach ($admins as $adminId) {
            $notification->execute([
                (int)$adminId,
                'Account deletion request #' . $requestId . ' from ' . $user['role']
                    . ' user #' . $userId . ' (' . $user['email'] . '). Administrator follow-up is required.',
                'account-deletion-request:' . $requestId . ':admin:' . (int)$adminId,
            ]);
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $requestId;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
