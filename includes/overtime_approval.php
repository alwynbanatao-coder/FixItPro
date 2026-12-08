<?php
/** Legacy entry point retained for callers; overtime billing is no longer supported. */
function approveOvertimeBilling(PDO $pdo, int $adminId, array $input): array {
    throw new DomainException('Overtime billing approval is no longer available.');
}
