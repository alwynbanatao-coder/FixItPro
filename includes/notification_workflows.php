<?php
function notificationDestination(array $notification,string $role): string {
    $key=(string)($notification['dedupe_key']??'');
    if(preg_match('/^chat:(\d+):/',$key,$m))return BASE_URL.'/chat.php?booking_id='.$m[1];
    if(preg_match('/^booking:(\d+):/',$key,$m))return BASE_URL.($role==='worker'?'/worker/dashboard.php?booking_id='.$m[1].'#booking-'.$m[1]:($role==='admin'?'/admin/bookings.php?q='.$m[1]:'/customer/history.php#booking-'.$m[1]));
    if($role==='worker'&&$notification['type']==='portfolio')return BASE_URL.'/worker/profile.php';
    if($role==='worker'&&preg_match('/verif|certific|identity/i',$notification['title']??''))return BASE_URL.'/worker/verification.php';
    return BASE_URL.($role==='worker'?'/worker/dashboard.php':($role==='admin'?'/admin/bookings.php':'/customer/history.php'));
}
function notificationFeed(PDO $pdo,int $userId,string $role): array {
    $q=$pdo->prepare('SELECT id,title,message,type,is_read,created_at,dedupe_key FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 20');$q->execute([$userId]);$rows=$q->fetchAll();
    foreach($rows as&$row){$row['id']=(int)$row['id'];$row['is_read']=(int)$row['is_read'];$row['url']=notificationDestination($row,$role);unset($row['dedupe_key']);}unset($row);
    $q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');$q->execute([$userId]);
    return ['success'=>true,'notifications'=>$rows,'unread'=>(int)$q->fetchColumn(),'latest_id'=>$rows?(int)$rows[0]['id']:0];
}
function acknowledgeNotifications(PDO $pdo,int $userId,array $input): void {
    foreach(['id','through_id']as$key)if(array_key_exists($key,$input)&&(!is_string($input[$key])||!preg_match('/^[1-9]\d*$/D',$input[$key])||(float)$input[$key]>PHP_INT_MAX))throw new InvalidArgumentException('Invalid notification selection.');
    if(isset($input['id'])){
        $q=$pdo->prepare('SELECT id FROM notifications WHERE id=? AND user_id=?');$q->execute([$input['id'],$userId]);if(!$q->fetchColumn())throw new DomainException('This notification is unavailable.');
        $pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?')->execute([$input['id'],$userId]);
    }elseif(isset($input['through_id']))$pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=? AND id<=?')->execute([$userId,$input['through_id']]);
    else $pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=?')->execute([$userId]); // Existing clients; new UI always supplies its snapshot.
}
