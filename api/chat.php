<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/messaging.php';
requireLogin();
$action=$_GET['action']??'';$userId=(int)$_SESSION['user_id'];$role=(string)($_SESSION['user_role']??'');$pdo=getDB();
try{
 if($_SERVER['REQUEST_METHOD']==='GET'&&$action==='unread_count'){
  if(!in_array($role,[ROLE_CUSTOMER,ROLE_WORKER],true))throw new DomainException('Chat is available to customers and workers only.');
  echo json_encode(['success'=>true,'unread_total'=>getUnreadChatMessageCount($pdo,$userId)]);exit;
 }
 $rawBookingId=$_GET['booking_id']??'';
 $jsonBody=null;
 if($_SERVER['REQUEST_METHOD']==='POST'){
  $jsonBody=json_decode(file_get_contents('php://input'),true);$jsonBody=is_array($jsonBody)?$jsonBody:[];
  if($rawBookingId===''&&isset($jsonBody['booking_id'])&&(is_int($jsonBody['booking_id'])||is_string($jsonBody['booking_id']))){
   $rawBookingId=(string)$jsonBody['booking_id'];
  }
 }
 if(!is_string($rawBookingId)||!preg_match('/^[1-9]\d*$/D',$rawBookingId)||(float)$rawBookingId>PHP_INT_MAX){http_response_code(400);echo json_encode(['success'=>false,'error'=>'A valid booking is required.']);exit;}
 $bookingId=(int)$rawBookingId;
 if($_SERVER['REQUEST_METHOD']==='POST'&&$action==='send'){
  if(!isValidCsrfToken($_SERVER['HTTP_X_CSRF_TOKEN']??($jsonBody['csrf_token']??''))){http_response_code(403);echo json_encode(['success'=>false,'error'=>'Your security token expired. Reload this page; keep a copy of your draft.']);exit;}
  $message=sendBookingMessage($pdo,$userId,$bookingId,$jsonBody['message']??null,$jsonBody['request_id']??null);
  echo json_encode(['success'=>true,'message'=>$message]);exit;
 }
 if($_SERVER['REQUEST_METHOD']==='POST'&&$action==='mark_read'){
  if(!isValidCsrfToken($_SERVER['HTTP_X_CSRF_TOKEN']??($jsonBody['csrf_token']??''))){http_response_code(403);echo json_encode(['success'=>false,'error'=>'Your security token expired. Reload this page to sync read status.']);exit;}
  $upTo=null;
  if(isset($jsonBody['last_id'])&&(is_int($jsonBody['last_id'])||(is_string($jsonBody['last_id'])&&preg_match('/^[1-9]\d*$/D',$jsonBody['last_id'])))){
   $upTo=(int)$jsonBody['last_id'];
  }
  $marked=markBookingMessagesRead($pdo,$userId,$bookingId,$upTo);
  echo json_encode(['success'=>true,'marked'=>$marked,'unread_total'=>getUnreadChatMessageCount($pdo,$userId)]);exit;
 }
 if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);echo json_encode(['success'=>false,'error'=>'Method not allowed.']);exit;}
 if($action!=='fetch')throw new InvalidArgumentException('Invalid chat action.');
 $q=$pdo->prepare('SELECT customer_id,worker_id FROM bookings WHERE id=?');$q->execute([$bookingId]);$booking=$q->fetch();
 if(!$booking||!in_array($userId,[(int)$booking['customer_id'],(int)$booking['worker_id']],true))throw new DomainException('You cannot access this conversation.');
 $last=$_GET['last_id']??'0';if(!is_string($last)||!preg_match('/^\d+$/D',$last)||(float)$last>PHP_INT_MAX)throw new InvalidArgumentException('Invalid message position.');
 $q=$pdo->prepare('SELECT id,sender_id,message,created_at FROM messages WHERE booking_id=? AND id>? ORDER BY id');$q->execute([$bookingId,(int)$last]);$rows=$q->fetchAll();
 foreach($rows as&$row){$row['id']=(int)$row['id'];$row['is_mine']=(int)$row['sender_id']===$userId;$row['time']=date('g:i A',strtotime($row['created_at']));unset($row['sender_id']);}unset($row);
 echo json_encode(['success'=>true,'messages'=>$rows]);
}catch(InvalidArgumentException $e){http_response_code(400);echo json_encode(['success'=>false,'error'=>$e->getMessage()]);}
catch(DomainException $e){http_response_code($e->getCode()===409?409:403);echo json_encode(['success'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('Chat operation failed.');http_response_code(500);echo json_encode(['success'=>false,'error'=>'Chat is temporarily unavailable. Keep your draft and try again.']);}
