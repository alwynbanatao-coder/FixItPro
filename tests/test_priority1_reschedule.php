<?php
require_once __DIR__.'/priority1_bootstrap.php';
require_once __DIR__.'/../includes/classes/BookingService.php';

final class Priority1RescheduleService extends BookingService {
    public int $now;
    public array $clockReadings = [];
    protected function acceptanceNow(): int { return array_shift($this->clockReadings) ?? $this->now; }
}

$pdo = priority1Connection();
$pdo->beginTransaction();
try {
    $customer = priority1User($pdo, 'customer');
    $worker = priority1User($pdo, 'worker');
    $category = (int)$pdo->query('SELECT MIN(id) FROM categories')->fetchColumn();
    $pdo->prepare('INSERT INTO worker_profiles (user_id,is_available) VALUES (?,1)')->execute([$worker]);
    $profile = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_services (worker_id,category_id) VALUES (?,?)')->execute([$profile,$category]);
    $day = date('Y-m-d', strtotime('+2 days'));
    $slot = "$day 10:00:00";
    $start = strtotime($slot);
    $pdo->prepare("INSERT INTO worker_schedule (worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00','20:00')")
        ->execute([$profile,(int)date('w',$start)]);
    $service = new Priority1RescheduleService($pdo,$customer,'customer');
    $service->now = $start-1800;
    $insert = $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,proposed_time,proposal_expires_at,address,status,estimated_duration_hours)
        VALUES (?,?,?,?,?,?,'Synthetic address',?,2)");
    $create = function (string $status, string $scheduled, ?string $proposal = null) use ($pdo,$insert,$customer,$worker,$category,$day): array {
        $insert->execute([$customer,$worker,$category,$scheduled,$proposal,$proposal ? "$day 16:00:00" : null,$status]);
        return ['id'=>(int)$pdo->lastInsertId(),'worker_id'=>$worker];
    };
    $original = "$day 17:00:00";
    $proposal = $create('reschedule_requested',$original,$slot);
    $read = $pdo->prepare('SELECT status,scheduled_at,proposed_time FROM bookings WHERE id=?');
    $verify = function (array $booking, string $reason) use ($service,$read,$original,$slot): void {
        try {
            $service->acceptReschedule($booking);
            throw new LogicException('Expected proposal rejection');
        } catch (Exception $e) {
            if (!str_contains($e->getMessage(), $reason)) throw $e;
        }
        $read->execute([$booking['id']]);
        priority1Check($read->fetch() === ['status'=>'reschedule_requested','scheduled_at'=>$original,'proposed_time'=>$slot], $reason.' leaves original booking intact');
    };
    $service->now = $start+1;
    $verify($proposal, 'already started');
    $service->now = $start-1800;
    $conflict = $create('accepted',$slot);
    $verify($proposal, 'conflicting appointment');
    $pdo->prepare("UPDATE bookings SET status='cancelled' WHERE id=?")->execute([$conflict['id']]);
    $service->clockReadings = [$start-1,$start];
    $verify($proposal, 'already started');
    $validator = new AppointmentValidator($pdo, fn(): int => $service->now);
    $creation = $validator->validateAppointment($worker,$slot,['category_id'=>$category,'estimated_duration_hours'=>2]);
    priority1Check(!$creation['valid'] && str_contains($creation['reason'],'in advance'), 'Creation lead time still blocks a new appointment');
    $status = $service->acceptReschedule($proposal);
    $read->execute([$proposal['id']]);
    priority1Check($status === 'accepted' && $read->fetch() === ['status'=>'accepted','scheduled_at'=>$slot,'proposed_time'=>null], 'Existing proposal accepted 30 minutes before start');
} finally {
    $pdo->rollBack();
}
