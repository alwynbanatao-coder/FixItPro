<?php
/** Advisory summary only. Booking and availability guards remain authoritative. */
function workerOnboardingSummary(PDO $pdo,array $user,?array $profile): array {
    $id=(int)($profile['id']??0);$q=$pdo->prepare('SELECT COUNT(*) FROM worker_services ws JOIN categories c ON c.id=ws.category_id WHERE ws.worker_id=? AND c.is_active=1');$q->execute([$id]);$services=(int)$q->fetchColumn();
    $q=$pdo->prepare('SELECT COUNT(*) FROM worker_schedule WHERE worker_id=? AND is_working=1 AND start_time<end_time');$q->execute([$id]);$days=(int)$q->fetchColumn();
    $q=$pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status IN ('pending','approved')");$q->execute([$id]);$documents=(int)$q->fetchColumn();
    $q=$pdo->prepare("SELECT COUNT(*) FROM worker_certifications WHERE worker_id=? AND status='pending'");$q->execute([$id]);$pendingCerts=(int)$q->fetchColumn();
    $items=[
        ['label'=>'Email verified','done'=>!empty($user['email_verified_at']),'url'=>'/resend-verification.php','detail'=>!empty($user['email_verified_at'])?'Your email address is verified.':'Verify your email to secure your account.'],
        ['label'=>'Worker profile','done'=>$profile!==null,'url'=>'/worker/profile.php','detail'=>'Review your contact details, rates and experience.'],
        ['label'=>'Services offered','done'=>$services>0,'url'=>'/worker/profile.php#primary_skill','detail'=>$services.' active service(s) selected.'],
        ['label'=>'Working hours','done'=>$days>0,'url'=>'/worker/calendar.php','detail'=>$days.' working day(s) configured.'],
        ['label'=>'Identity documents','done'=>$documents>0,'url'=>'/worker/verification.php','detail'=>$documents>0?'Documents submitted; check their review status.':'Submit your identity document for review.'],
        ['label'=>'Administrator approval','done'=>(bool)$user['is_verified'],'url'=>'/worker/verification.php','detail'=>$user['is_verified']?'Your account is approved.':'Approval is pending. Review any rejection notes.'],
    ];
    return ['items'=>$items,'ready'=>(bool)$user['is_active']&&!empty($user['email_verified_at'])&&(bool)$user['is_verified']&&$profile!==null&&$services>0&&$days>0,
        'pending_certifications'=>$pendingCerts,'availability'=>!empty($profile['is_available'])?'Online for eligible requests.':(!empty($profile['accepts_advance_booking'])?'Offline; advance requests remain available for eligible future schedules.':'Offline; advance requests are turned off.')];
}
