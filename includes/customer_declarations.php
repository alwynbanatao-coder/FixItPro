<?php
function customerDeclarationsReady(PDO $pdo): bool {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='customer_declarations'")->fetchColumn() === 1;
    }
    return (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customer_declarations'")->fetchColumn()===1;
}
function validateCustomerDeclarations(array $data): void {
    foreach(['adult_declared','terms_accepted','safety_accepted'] as $key) if(!in_array($data[$key]??null,[true,1,'1'],true))throw new DomainException('Confirm that you are at least 18 and accept the terms and safety responsibilities.');
}
function saveCustomerDeclarations(PDO $pdo,int $uid,array $data): void {
    validateCustomerDeclarations($data);
    if(!customerDeclarationsReady($pdo))throw new DomainException('Customer declarations are awaiting a database upgrade.');
    $pdo->prepare("INSERT INTO customer_declarations(user_id,policy_version,declared_at) SELECT id,'20261125',NOW() FROM users WHERE id=? AND role='customer' ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)")->execute([$uid]);
}
function loadCustomerDeclarations(PDO $pdo,int $uid): ?array {
    if($uid<1||!customerDeclarationsReady($pdo))return null;
    $q=$pdo->prepare('SELECT policy_version,declared_at FROM customer_declarations WHERE user_id=?');
    $q->execute([$uid]);
    $declarations=$q->fetch(PDO::FETCH_ASSOC);
    return is_array($declarations)?$declarations:null;
}
function assertCustomerDeclarations(PDO $pdo,int $uid): void {
    if(!customerDeclarationsReady($pdo))throw new DomainException('Customer declarations cannot be verified because the declarations table is unavailable. Booking creation is disabled until the approved database update is installed.',503);
    if(loadCustomerDeclarations($pdo,$uid)===null)throw new DomainException('Complete the age, terms and safety declarations in My Profile before requesting a new booking.');
}
