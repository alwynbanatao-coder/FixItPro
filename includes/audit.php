<?php
require_once __DIR__ . '/auth.php';

function recordAdminAudit(PDO $pdo, int $adminId, string $action, string $targetType, int $targetId, ?string $reason, ?array $beforeState, ?array $afterState): void {
    if (!hasRole(ROLE_ADMIN) || $adminId !== (int)($_SESSION['user_id'] ?? 0)) {
        throw new RuntimeException('Administrator audit actor mismatch.');
    }

    $stmt = $pdo->prepare('INSERT INTO admin_audit_log (admin_id, action, target_type, target_id, reason, before_state, after_state) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $adminId,
        $action,
        $targetType,
        $targetId,
        $reason,
        $beforeState === null ? null : json_encode($beforeState, JSON_THROW_ON_ERROR),
        $afterState === null ? null : json_encode($afterState, JSON_THROW_ON_ERROR),
    ]);
}

/**
 * Returns formal human-readable event label and badge class for an audit action.
 */
function getAuditActionDetails(string $action): array {
    $map = [
        'verification.approved'          => ['label' => 'Worker Approved',             'badge' => 'badge-success'],
        'verification.rejected'          => ['label' => 'Worker Verification Rejected', 'badge' => 'badge-danger'],
        'portfolio.approved'             => ['label' => 'Portfolio Approved',          'badge' => 'badge-success'],
        'portfolio.rejected'             => ['label' => 'Portfolio Rejected',          'badge' => 'badge-danger'],
        'complaint.resolved'             => ['label' => 'Dispute Resolved',            'badge' => 'badge-success'],
        'complaint.upheld'               => ['label' => 'Dispute Upheld',              'badge' => 'badge-danger'],
        'complaint.not_upheld'           => ['label' => 'Dispute Dismissed',           'badge' => 'badge-neutral'],
        'complaint.dismissed'            => ['label' => 'Dispute Dismissed',           'badge' => 'badge-neutral'],
        'complaint.under_review'         => ['label' => 'Dispute Under Review',        'badge' => 'badge-warning'],
        'complaint.open'                 => ['label' => 'Dispute Re-opened',           'badge' => 'badge-warning'],
        'user.restrict_booking'          => ['label' => 'Privileges Suspended',        'badge' => 'badge-danger'],
        'user.lift_restriction'          => ['label' => 'Suspension Lifted',           'badge' => 'badge-success'],
        'user.lift_restriction_reversed' => ['label' => 'Suspension Lifted',           'badge' => 'badge-success'],
        'account.suspended'              => ['label' => 'Account Suspended',           'badge' => 'badge-danger'],
        'account.restored'               => ['label' => 'Account Restored',            'badge' => 'badge-success'],
        'account.archived'               => ['label' => 'Account Archived',            'badge' => 'badge-neutral'],
        'review_report.dismissed'        => ['label' => 'Review Dispute Dismissed',    'badge' => 'badge-neutral'],
        'review.removed'                 => ['label' => 'Review Removed',              'badge' => 'badge-danger'],
        'review.hidden'                  => ['label' => 'Review Hidden',               'badge' => 'badge-danger'],
        'review.unhidden'                => ['label' => 'Review Restored',             'badge' => 'badge-success'],
        'booking.overtime_confirmed'     => ['label' => 'Overtime Confirmed',          'badge' => 'badge-info'],
        'booking.billing_adjustment'     => ['label' => 'Billing Adjusted',            'badge' => 'badge-info'],
        'booking.refund_issued'          => ['label' => 'Refund Issued',               'badge' => 'badge-warning'],
        'category.archived'              => ['label' => 'Category Archived',           'badge' => 'badge-neutral'],
        'category.created'               => ['label' => 'Category Created',            'badge' => 'badge-success'],
        'category.updated'               => ['label' => 'Category Updated',            'badge' => 'badge-info'],
    ];

    if (isset($map[$action])) {
        return $map[$action];
    }

    $label = ucwords(str_replace(['.', '_'], ' ', $action));
    return ['label' => $label, 'badge' => 'badge-neutral'];
}

/**
 * Sanitizes and cleans operational rationale, removing developer notes or debug jargon.
 */
function formatAuditReason(?string $reason): string {
    if (!$reason || trim($reason) === '') {
        return '—';
    }
    // Clean developer fix references
    $clean = preg_replace('/Approved Option A billing fix:\s*/i', 'Billing adjustment finalized: ', $reason);
    $clean = preg_replace('/Option A billing fix/i', 'Standard billing adjustment', $clean);
    return trim($clean);
}
