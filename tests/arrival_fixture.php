<?php
require_once __DIR__ . '/test_guard.php';
/** Independent synthetic customer confirmation for lifecycle tests; never self-report arrival. */
function confirmSyntheticArrival(PDO $pdo, BookingService $worker, int $bookingId): string {
    if (!preg_match('/_test$/D', (string)$pdo->query('SELECT DATABASE()')->fetchColumn())) throw new RuntimeException('Test DB required.');
    $worker->requestManualArrival($bookingId, 'Synthetic arrival at the service destination', 'Synthetic GPS unavailable');
    $q = $pdo->prepare("SELECT ar.id,b.customer_id FROM booking_arrival_requests ar JOIN bookings b ON b.id=ar.booking_id WHERE ar.booking_id=? AND ar.status='pending' ORDER BY ar.id DESC LIMIT 1");
    $q->execute([$bookingId]); $request = $q->fetch();
    return (new BookingService($pdo, (int)$request['customer_id'], ROLE_CUSTOMER))->resolveManualArrival($bookingId, (int)$request['id'], true);
}
