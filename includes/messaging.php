<?php
/** A client request ID identifies one send, including an ambiguous HTTP retry. */
function sendBookingMessage(PDO $pdo,int $userId,int $bookingId,mixed $text,mixed $requestId): array {
    if(!is_string($text)||trim($text)===''||strlen($text)>65535)throw new InvalidArgumentException('Enter a message of up to 65,535 bytes.');
    if(!is_string($requestId)||!preg_match('/^[a-f0-9]{32}$/D',$requestId))throw new InvalidArgumentException('Please reload this chat before sending. Your draft has not been sent.');
    $text=trim($text);$pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT customer_id,worker_id FROM bookings WHERE id=? FOR UPDATE');$q->execute([$bookingId]);$booking=$q->fetch();
        if(!$booking||!in_array($userId,[(int)$booking['customer_id'],(int)$booking['worker_id']],true))throw new DomainException('You cannot access this conversation.');
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1');$q->execute([$userId]);if(!$q->fetchColumn())throw new DomainException('Please sign in again to send messages.');
        $receiver=$userId===(int)$booking['customer_id']?(int)$booking['worker_id']:(int)$booking['customer_id'];
        $prefix='chat:'.$bookingId.':'.$userId.':'.$requestId.':';
        $q=$pdo->prepare('SELECT dedupe_key FROM notifications WHERE user_id=? AND dedupe_key LIKE ?');$q->execute([$receiver,$prefix.'%']);$existing=$q->fetchColumn();
        if($existing!==false){
            $id=(int)substr($existing,strrpos($existing,':')+1);$q=$pdo->prepare('SELECT id,message,created_at FROM messages WHERE id=? AND booking_id=? AND sender_id=?');$q->execute([$id,$bookingId,$userId]);$row=$q->fetch();
            if(!$row)throw new RuntimeException('Message delivery requires review.');
            if(!hash_equals($row['message'],$text))throw new DomainException('This send was already used for a different message. Reload the conversation before sending again.',409);
        }else{
            $pdo->prepare('INSERT INTO messages(booking_id,sender_id,receiver_id,message) VALUES (?,?,?,?)')->execute([$bookingId,$userId,$receiver,$text]);$id=(int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,'New message',?,'message',?)")->execute([$receiver,'New message in booking #'.$bookingId.'. Open the conversation to reply.',$prefix.$id]);
            $q=$pdo->prepare('SELECT id,message,created_at FROM messages WHERE id=?');$q->execute([$id]);$row=$q->fetch();
        }
        $pdo->commit();$row['id']=(int)$row['id'];$row['is_mine']=true;$row['time']=date('g:i A',strtotime($row['created_at']));return $row;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
