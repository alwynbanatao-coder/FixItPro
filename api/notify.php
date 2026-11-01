<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/booking_maintenance.php';
require_once __DIR__.'/../includes/notification_workflows.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, private');requireLogin();
$pdo=getDB();$userId=(int)$_SESSION['user_id'];$role=(string)$_SESSION['user_role'];
try{
 if($_SERVER['REQUEST_METHOD']==='POST'){
  verifyCsrf();if(($_POST['action']??'')!=='read')throw new InvalidArgumentException('Unknown notification action.');
  acknowledgeNotifications($pdo,$userId,$_POST);
 }elseif($_SERVER['REQUEST_METHOD']==='GET')runNotificationPollMaintenance($pdo);
 else{http_response_code(405);echo json_encode(['success'=>false,'error'=>'Method not allowed.']);exit;}
 echo json_encode(notificationFeed($pdo,$userId,$role));
}catch(InvalidArgumentException $e){http_response_code(400);echo json_encode(['success'=>false,'error'=>$e->getMessage()]);}
catch(DomainException $e){http_response_code(403);echo json_encode(['success'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('Notification operation failed.');http_response_code(500);echo json_encode(['success'=>false,'error'=>'Notifications are temporarily unavailable.']);}
