<?php
require_once __DIR__.'/priority1_bootstrap.php';
$pdo = priority1Connection();
if (($argv[1] ?? '') === 'reply') {
    // Exercise the real endpoint with a synthetic session in a dedicated directory.
    priority1Session((int)$argv[2]);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/api/complaints.php';
    $_POST = ['action'=>'reply','complaint_id'=>$argv[3],'reply'=>base64_decode($argv[4],true),'csrf_token'=>$_SESSION['csrf_token']];
    if (($argv[5] ?? '') === 'race') {
        fwrite(STDOUT, getDB()->query('SELECT CONNECTION_ID()')->fetchColumn()."\n");
        fflush(STDOUT);
    }
    ob_start();
    register_shutdown_function(static function (): void {
        $body = ob_get_clean();
        session_abort();
        echo json_encode(['status'=>http_response_code() ?: 200,'body'=>json_decode($body,true)]);
    });
    require __DIR__.'/../api/complaints.php';
    exit;
}
if (($argv[1] ?? '') === 'view') {
    ob_start();
    priority1Session((int)$argv[2]);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/admin/complaints.php';
    $_GET = ['tab'=>'complaints','edit'=>$argv[3]];
    require __DIR__.'/../admin/complaints.php';
    session_abort();
    exit;
}

$customer = priority1User($pdo,'customer');
$worker = priority1User($pdo,'worker');
$outsider = priority1User($pdo,'customer');
$category = (int)$pdo->query('SELECT MIN(id) FROM categories')->fetchColumn();
$booking = $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status)
    VALUES (?,?,?,NOW(),'Synthetic address','cancelled')");
$insert = $pdo->prepare("INSERT INTO complaints (booking_id,complainant_id,against_id,subject,description,complaint_type,status)
    VALUES (?,?,?,'Synthetic subject','Synthetic description',?,?)");
$make = function (string $type, string $status, bool $workerFiled = false) use ($pdo,$booking,$insert,$customer,$worker,$category): int {
    $booking->execute([$customer,$worker,$category]);
    $insert->execute([(int)$pdo->lastInsertId(),$workerFiled ? $worker : $customer,$workerFiled ? $customer : $worker,$type,$status]);
    return (int)$pdo->lastInsertId();
};
$spawn = fn(int $actor,int $case,string $message,string $mode = ''): array => priority1Spawn(__FILE__,['reply',(string)$actor,(string)$case,base64_encode($message),$mode]);
$result = fn(array $child): array => json_decode(priority1Collect($child),true,512,JSON_THROW_ON_ERROR);
$reply = fn(int $actor,int $case,string $message): int => $result($spawn($actor,$case,$message))['status'];
$read = $pdo->prepare('SELECT customer_reply,respondent_reply,customer_replied_at,respondent_replied_at FROM complaints WHERE id=?');
$case = $make('other','under_review',true);
$long = str_repeat('é',2000);
priority1Check($reply($outsider,$case,'Unauthorized statement') === 403, 'Outsider receives HTTP 403');
priority1Check($reply($worker,$case,$long.'é') === 422, '2,001 characters are rejected');
priority1Check($reply($worker,$case,$long) === 200 && $reply($customer,$case,'Customer response') === 200, 'Both actors can submit in under review, including a 2,000-character multibyte statement');
priority1Check($reply($worker,$case,'Overwrite attempt') === 409 && $reply($customer,$case,'Overwrite attempt') === 409, 'Both repeat submissions receive HTTP 409');
$read->execute([$case]);
$saved = $read->fetch();
priority1Check($saved['customer_reply'] === $long && $saved['respondent_reply'] === 'Customer response'
    && $saved['customer_replied_at'] && $saved['respondent_replied_at'], 'Statements are assigned by case participation and preserved with timestamps');
priority1Check($reply($customer,$make('other','resolved'),'Closed case response') === 409, 'Closed cases reject replies');
$noShow = $make('worker_no_show','open');
priority1Check($reply($customer,$noShow,'Customer follow-up') === 403
    && $reply($worker,$noShow,'Worker no-show response') === 200, 'Worker no-show accepts only the accused worker reply');
$admin = priority1User($pdo,'admin');
$view = fn(int $id): string => priority1Collect(priority1Spawn(__FILE__,['view',(string)$admin,(string)$id]));
$bothStatements = $view($case);
$noShowView = $view($noShow);
priority1Check(str_contains($bothStatements,'Complainant Statement:') && str_contains($bothStatements,$long)
    && str_contains($bothStatements,'Respondent Statement:') && str_contains($bothStatements,'Customer response')
    && str_contains($noShowView,'Worker no-show response') && !str_contains($noShowView,'Complainant Statement:'), 'Admin renders both statements and the worker-only no-show reply');
$race = $make('other','open');
$pdo->beginTransaction();
$pdo->query('SELECT id FROM complaints WHERE id='.$race.' FOR UPDATE')->fetch();
$first = $spawn($customer,$race,'Concurrent statement A','race');
$second = $spawn($customer,$race,'Concurrent statement B','race');
$ids = [(int)fgets($first[1][1]),(int)fgets($second[1][1])];
$wait = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID IN (?,?)
    AND INFO LIKE 'SELECT status, customer_reply, respondent_reply FROM complaints WHERE id=%'");
try {
    $deadline = microtime(true)+5;
    do {
        $wait->execute($ids);
        $bothWaiting = (int)$wait->fetchColumn() === 2;
        if (!$bothWaiting) usleep(20000);
    } while (!$bothWaiting && microtime(true)<$deadline);
    $pdo->commit();
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
$responses = [$result($first)['status'],$result($second)['status']];
sort($responses);
$read->execute([$race]);
priority1Check($bothWaiting && $responses === [200,409]
    && in_array($read->fetch()['customer_reply'],['Concurrent statement A','Concurrent statement B'],true), 'Concurrent replies serialize and one receives HTTP 409');
