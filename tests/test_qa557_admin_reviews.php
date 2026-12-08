<?php
require_once __DIR__.'/qa557_bootstrap.php';
require_once __DIR__.'/auth41_http.php';
$pdo=getDB();$tag=bin2hex(random_bytes(5));$ids=[];$checks=0;
$check=function(bool $ok,string $label)use(&$checks){if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS: '.$label.PHP_EOL;};
foreach(['admin','customer','worker','peer']as$key){$role=$key==='peer'?'customer':$key;$pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')->execute(['Synthetic QA '.$key,'qa557-'.$tag.'-'.$key.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT),$role]);$ids[$key]=(int)$pdo->lastInsertId();}
$pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$ids['worker']]);
$pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address) VALUES (?,?,1,NOW(),'completed','Synthetic QA review')")->execute([$ids['customer'],$ids['worker']]);$booking=(int)$pdo->lastInsertId();
$server=new Auth41HttpServer();$clients=[];
try{
 foreach($ids as$key=>$id){if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$sid=bin2hex(random_bytes(16));session_id($sid);session_start();$_SESSION=['user_id'=>$id,'user_role'=>$key==='peer'?'customer':$key,'csrf_token'=>bin2hex(random_bytes(32))];session_write_close();$clients[$key]=new Auth41HttpClient($server,$sid);}
 $admin=$clients['admin'];$customer=$clients['customer'];$peer=$clients['peer'];
 foreach(['/admin/dashboard.php','/admin/bookings.php','/admin/verifications.php','/admin/complaints.php']as$route)$check($admin->request($route)['status']===200,'authorized admin page loads: '.$route);
 $csrf=$admin->csrf('/admin/categories.php');$name='Synthetic QA category '.$tag;$form=['csrf_token'=>$csrf,'name'=>$name,'icon'=>'wrench','description'=>'Synthetic service fixture','suggested_min_rate'=>'100','suggested_max_rate'=>'300','is_active'=>'1'];
 $response=$admin->request('/admin/categories.php',$form);$q=$pdo->prepare('SELECT id FROM categories WHERE name=?');$q->execute([$name]);$category=(int)$q->fetchColumn();
 $check($response['status']===200&&$category>0,'admin creates synthetic service category');
 $form['id']=(string)$category;$form['description']='Updated synthetic service';$check($admin->request('/admin/categories.php',$form)['status']===200,'admin edits synthetic category');
 $q=$pdo->prepare('SELECT description FROM categories WHERE id=?');$q->execute([$category]);$check($q->fetchColumn()===$form['description'],'category edit persists');
 $bad=$form;$bad['csrf_token']='';$bad['description']='Must not save';$check($admin->request('/admin/categories.php',$bad)['status']===403,'category mutation rejects missing CSRF');
 $check($customer->request('/admin/categories.php',$form)['status']===302,'customer cannot use administrator category controller');
 $check($admin->request('/admin/categories.php?archive='.$category.'&csrf='.rawurlencode($csrf))['status']===302,'admin archives only synthetic category');
 $check((int)$pdo->query('SELECT is_active FROM categories WHERE id='.$category)->fetchColumn()===0,'synthetic category archive persists');
 $path='/customer/reviews.php?booking_id='.$booking;$review=['punctuality_rating'=>'5','quality_rating'=>'4','communication_rating'=>'5','comment'=>'Synthetic QA review'];
 $review['csrf_token']=$peer->csrf('/customer/profile.php');$response=$peer->request($path,$review);$check(str_contains($response['body'],'not eligible for review'),'other customer cannot review booking');
 $review['csrf_token']=$customer->csrf($path);$bad=$review;$bad['quality_rating']='6';$response=$customer->request($path,$bad);
 $check($response['status']===200&&(int)$pdo->query('SELECT COUNT(*) FROM reviews WHERE booking_id='.$booking)->fetchColumn()===0,'invalid review score does not persist');
 $check($customer->request($path,$review)['status']===302,'eligible completed-booking review submits');
 $customer->request($path,$review);$check((int)$pdo->query('SELECT COUNT(*) FROM reviews WHERE booking_id='.$booking)->fetchColumn()===1,'repeated review does not duplicate record');
 $check((float)$pdo->query('SELECT avg_rating FROM worker_profiles WHERE user_id='.$ids['worker'])->fetchColumn()===5.0,'review updates worker rating cache');
 $check((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE dedupe_key='booking:$booking:review:".$ids['worker']."'")->fetchColumn()===1,'review creates one synthetic notification');
 echo 'All '.$checks.' actual HTTP admin/review checks passed.'.PHP_EOL;
}finally{$server->close();}
