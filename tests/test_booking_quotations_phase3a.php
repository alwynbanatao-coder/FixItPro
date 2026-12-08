<?php
declare(strict_types=1);
require __DIR__.'/test_guard.php';require __DIR__.'/../includes/db.php';require __DIR__.'/../db/migration_20261126_01_booking_quotations.php';
$p=getDB();if($p->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test'||(int)$p->query('SELECT @@port')->fetchColumn()!==3307)throw new RuntimeException('Isolation');
$p->exec("SET time_zone='+08:00'");$checks=0;
function q3check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo "PASS: $label\n";}
function q3reject(PDO $p,string $sql,array $args,string $label):void{try{$p->prepare($sql)->execute($args);}catch(PDOException $e){q3check(in_array((int)$e->errorInfo[1],[1062,1451,1452,4025,1644,1264],true),$label);return;}throw new RuntimeException('FAIL: accepted '.$label);}
function q3snapshot(PDO $p,?array $projection=null):array{
    $p->exec('SET TRANSACTION READ ONLY');$p->beginTransaction();
    try{
        if($projection===null){$projection=[];foreach($p->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $t){$projection[$t]=$p->query('SHOW COLUMNS FROM `'.$t.'`')->fetchAll(PDO::FETCH_COLUMN);}}
        $result=[];
        foreach($projection as $table=>$cols){$columns=implode(',',array_map(fn($c)=>'`'.$c.'`',$cols));$where=$table==='schema_migrations'?" WHERE version<>'20261126_01_booking_quotations'":'';$rows=$p->query("SELECT $columns FROM `$table`$where")->fetchAll(PDO::FETCH_ASSOC);$hashes=array_map(fn($r)=>hash('sha256',serialize($r)),$rows);sort($hashes);$result[$table]=['count'=>count($rows),'hash'=>hash('sha256',serialize($hashes))];}
        $objects=$p->query("SELECT TABLE_NAME,TABLE_TYPE,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
        $triggers=$p->query('SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME')->fetchAll(PDO::FETCH_ASSOC);
        $booking=$p->query('SHOW CREATE TABLE bookings')->fetch(PDO::FETCH_NUM)[1];
        return ['columns'=>$projection,'rows'=>$result,'objects'=>$objects,'triggers'=>$triggers,'booking_schema'=>$booking];
    }finally{$p->rollBack();}
}
$before=q3snapshot($p);
$dev=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname=skilledworker_backupdb',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
if($dev->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb')throw new RuntimeException('Development read-only identity');$devBefore=q3snapshot($dev);
$evidence=sys_get_temp_dir().'/fixitpro_phase3a_'.bin2hex(random_bytes(8));mkdir($evidence,0700);
file_put_contents($evidence.'/before.json',json_encode($before,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
// Neither target-name changes nor development promotion without authorization can write.
foreach(['skilledworkers','skilledworker_backupdb','wrong_test'] as $target){try{migrateBookingQuotations($p,$target);throw new RuntimeException('Target guard failed');}catch(RuntimeException $e){q3check(str_contains($e->getMessage(),'Unauthorized'),'Unauthorized target rejected: '.$target);}}
$later=$p->query("SELECT * FROM schema_migrations WHERE version='20261126_02_quotation_materials' AND state='applied'")->fetch();
if(!$later)migrateBookingQuotations($p,'skilledworker_backupdb_test');
else echo "Phase 3A whole-object replay deferred: verified later material migration owns the extended item schema.\n";
q3check(q3snapshot($p,$before['columns'])['rows']===$before['rows'],'Every legacy row and hourly snapshot preserved using pre-migration column projections');
$state=$p->query("SELECT * FROM schema_migrations WHERE version='20261126_01_booking_quotations'")->fetch();
q3check($state['state']==='applied'&&hash_equals($state['checksum'],hash_file('sha256',__DIR__.'/../db/migration_20261126_01_booking_quotations.php')),'Applied ledger checksum matches immutable definition');
if(!$later)migrateBookingQuotations($p,'skilledworker_backupdb_test');
q3check($state===$p->query("SELECT * FROM schema_migrations WHERE version='20261126_01_booking_quotations'")->fetch(),$later?'Historical migration ledger unchanged during version-aware verification':'Migration replay preserves ledger timestamps and data');
$laterRev=$p->query("SELECT * FROM schema_migrations WHERE version='20261126_03_quotation_revisions' AND state='applied'")->fetch();
$laterImm=$p->query("SELECT * FROM schema_migrations WHERE version='20261126_04_quotation_revision_immutability' AND state='applied'")->fetch();
foreach(json_decode($state['completed_steps'],true) as $step=>$hash){
    if($later&&$step==='booking_quotation_items'){
        require_once __DIR__.'/../db/migration_20261126_02_quotation_materials.php';
        q3check(hash_equals($later['checksum'],hash_file('sha256',__DIR__.'/../db/migration_20261126_02_quotation_materials.php')),'Later material definition checksum is immutable');
        $current=hash('sha256',preg_replace('/ AUTO_INCREMENT=\d+/','',$p->query('SHOW CREATE TABLE booking_quotation_items')->fetch(PDO::FETCH_NUM)[1]));
        q3check((json_decode($later['completed_steps'],true)['materials']??null)===$current,'Extended item schema matches its applied later migration');
    }elseif($laterRev&&$step==='booking_quotations'){
        q3check(hash_equals($laterRev['checksum'],hash_file('sha256',__DIR__.'/../db/migration_20261126_03_quotation_revisions.php')),'Later revision definition checksum is immutable');
        $current=hash('sha256',preg_replace('/ AUTO_INCREMENT=\d+/','',$p->query('SHOW CREATE TABLE booking_quotations')->fetch(PDO::FETCH_NUM)[1]));
        q3check((json_decode($laterRev['completed_steps'],true)['quotes']??null)===$current,'Extended quotation schema matches its applied later migration');
    }elseif($laterImm&&$step==='booking_requested_services'){
        q3check(hash_equals($laterImm['checksum'],hash_file('sha256',__DIR__.'/../db/migration_20261126_04_quotation_revision_immutability.php')),'Later immutability definition checksum is immutable');
        $current=hash('sha256',preg_replace('/ AUTO_INCREMENT=\d+/','',$p->query('SHOW CREATE TABLE booking_requested_services')->fetch(PDO::FETCH_NUM)[1]));
        q3check((json_decode($laterImm['completed_steps'],true)['requested_services']??null)===$current,'Extended requested_services schema matches its applied later migration');
    }else q3check(phase3aSignature($p,$step)===$hash,'Verified schema step: '.$step);
}
$p->beginTransaction();
try{
    $uids=[];foreach(['customer','worker','customer'] as $role){$p->prepare('INSERT INTO users(name,email,password,role) VALUES (?,?,?,?)')->execute(['Synthetic quotation fixture',bin2hex(random_bytes(10)).'@example.test','disabled',$role]);$uids[]=(int)$p->lastInsertId();}[$customer,$worker,$other]=$uids;
    $book=function()use($p,$customer,$worker):int{$p->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,address,status,booking_model,lat,lng,destination_confirmed,service_barangay,service_street) VALUES (?,?,NULL,NOW()+INTERVAL 5 DAY,'Synthetic service destination','quotation_pending','specific_quote',10.6765,122.9509,1,'Barangay 1','Synthetic street')")->execute([$customer,$worker]);return (int)$p->lastInsertId();};
    $b=$book();$otherBooking=$book();
    $services=array_map('intval',$p->query("SELECT id FROM service_catalog WHERE service_code IN ('general_house_cleaning','furniture_assembly') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));[$s1,$s2]=$services;
    $request=$p->prepare('INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity_unit) SELECT ?,id,name,\'Item\' FROM service_catalog WHERE id=?');foreach($services as $s)$request->execute([$b,$s]);$request->execute([$otherBooking,$s1]);
    q3check((int)$p->query('SELECT COUNT(*) FROM booking_requested_services WHERE booking_id='.$b)->fetchColumn()===2,'One booking contains two distinct catalog services');
    q3reject($p,"INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity_unit) VALUES (?,?,'Duplicate','Item')",[$b,$s1],'Duplicate service selection rejected');
    q3reject($p,"INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity_unit) VALUES (?,-1,'Invalid','Item')",[$b],'Nonexistent service rejected');
    q3reject($p,'UPDATE booking_requested_services SET quantity=0 WHERE booking_id=?',[$b],'Invalid service quantity rejected');
    q3reject($p,"UPDATE bookings SET category_id=3 WHERE id=?",[$b],'Quotation model cannot use meaningless legacy category');
    q3reject($p,"UPDATE bookings SET hourly_rate_snapshot=500 WHERE id=?",[$b],'Quotation model cannot acquire hourly snapshots');
    q3reject($p,"UPDATE bookings SET recipient_name='Synthetic adult' WHERE id=?",[$b],'Recipient details require contact and consent together');
    $p->prepare("UPDATE bookings SET recipient_name='Synthetic adult',recipient_phone='09123456789',recipient_consent_at=NOW() WHERE id=?")->execute([$b]);
    $quote=function(int $booking,int $version,int $owner)use($p,$worker):int{$p->prepare("INSERT INTO booking_quotations(booking_id,customer_id,worker_id,version,total_amount,estimated_duration_minutes,proposed_scheduled_at,expires_at) VALUES (?,?,?,?,30.30,90,NOW()+INTERVAL 5 DAY,NOW()+INTERVAL 24 HOUR)")->execute([$booking,$owner,$worker,$version]);return (int)$p->lastInsertId();};
    $q1=$quote($b,1,$customer);$q2=$quote($b,2,$customer);$qOther=$quote($otherBooking,1,$customer);
    q3check((int)$p->query('SELECT COUNT(*) FROM booking_quotations WHERE booking_id='.$b)->fetchColumn()===2,'Historical quotation versions coexist');
    q3reject($p,"INSERT INTO booking_quotations(booking_id,customer_id,worker_id,version,total_amount,estimated_duration_minutes,proposed_scheduled_at,expires_at) VALUES (?,?,?,3,1,60,NOW()+INTERVAL 5 DAY,NOW()+INTERVAL 1 HOUR)",[$b,$other,$worker],'Quotation ownership must match booking');
    q3reject($p,'UPDATE bookings SET accepted_quotation_id=? WHERE id=?',[$qOther,$b],'Cross-booking accepted quotation reference rejected');
    foreach(['total_amount=-1','estimated_duration_minutes=0','expires_at=created_at+INTERVAL 25 HOUR','expires_at=proposed_scheduled_at+INTERVAL 1 HOUR'] as $set)q3reject($p,'UPDATE booking_quotations SET '.$set.' WHERE id=?',[$q1],'Invalid quote bound rejected: '.$set);
    $line=$p->prepare("INSERT INTO booking_quotation_items(quotation_id,booking_id,service_id,item_type,description,quantity,unit_amount) VALUES (?,?,?,'labor',?,1,?)");foreach([$q1,$q2] as $q){$line->execute([$q,$b,$s1,'Fixed cleaning labor','10.10']);$line->execute([$q,$b,$s2,'Fixed assembly labor','20.20']);}
    q3check($p->query('SELECT SUM(line_amount) FROM booking_quotation_items WHERE quotation_id='.$q1)->fetchColumn()==='30.30','Fixed decimal labor precision preserved without PHP floating point');
    q3reject($p,"INSERT INTO booking_quotation_items(quotation_id,booking_id,service_id,item_type,description,unit_amount) VALUES (?,?,?,'labor','Second labor charge',1)",[$q1,$b,$s1],'Duplicate labor charge rejected');
    q3reject($p,"INSERT INTO booking_quotation_items(quotation_id,booking_id,service_id,item_type,description,unit_amount) VALUES (?,?,?,'material','Cross booking',1)",[$q1,$otherBooking,$s1],'Items cannot cross quotation booking');
    $unrequested=(int)$p->query("SELECT id FROM service_catalog WHERE service_code='bathroom_cleaning'")->fetchColumn();
    q3reject($p,"INSERT INTO booking_quotation_items(quotation_id,booking_id,service_id,item_type,description,unit_amount) VALUES (?,?,?,'material','Not requested',1)",[$q1,$b,$unrequested],'Unrequested quotation service rejected');
    foreach(['quantity=0','quantity=-1','unit_amount=-1'] as $set)q3reject($p,'UPDATE booking_quotation_items SET '.$set.' WHERE quotation_id=?',[$q1],'Invalid item amount/quantity rejected: '.$set);
    $p->prepare("INSERT INTO booking_quotation_items(quotation_id,booking_id,service_id,item_type,description,quantity,unit_amount) VALUES (?,?,?,'material','Synthetic material',1.500,2.00)")->execute([$q1,$b,$s1]);
    q3check($p->query("SELECT line_amount FROM booking_quotation_items WHERE quotation_id=$q1 AND item_type='material'")->fetchColumn()==='3.00','Materials support exact quantities and fixed unit amounts');
    $p->prepare("UPDATE booking_quotations SET total_amount=33.30,status='offered' WHERE id=?")->execute([$q1]);
    q3check($p->query('SELECT reservation_confirmed_at FROM bookings WHERE id='.$b)->fetchColumn()===null,'Offering a quotation creates no confirmed appointment reservation');
    $p->prepare("UPDATE booking_quotations SET status='accepted',accepted_by=?,accepted_at=NOW() WHERE id=?")->execute([$customer,$q1]);
    q3reject($p,'UPDATE bookings SET accepted_quotation_id=?,reservation_confirmed_at=NOW() WHERE id=?',[$q1,$b],'Quotation-pending booking cannot have a confirmed reservation');
    $p->prepare('UPDATE bookings SET accepted_quotation_id=? WHERE id=?')->execute([$q1,$b]);
    q3check((int)$p->query('SELECT accepted_quotation_id FROM bookings WHERE id='.$b)->fetchColumn()===$q1,'Header identifies exact accepted version');
    q3reject($p,"UPDATE booking_quotations SET status='accepted',accepted_by=?,accepted_at=NOW() WHERE id=?",[$customer,$q2],'Two accepted versions for one booking rejected');
    q3reject($p,'UPDATE booking_quotations SET total_amount=1 WHERE id=?',[$q1],'Accepted quotation money is immutable');
    q3reject($p,'UPDATE booking_quotation_items SET unit_amount=1 WHERE quotation_id=?',[$q1],'Accepted quotation item money is immutable');
    q3reject($p,"UPDATE booking_quotation_items SET quotation_id=? WHERE quotation_id=? AND item_type='material'",[$q2,$q1],'Accepted quotation items cannot be moved to draft version');
    q3reject($p,"UPDATE booking_quotation_items SET quotation_id=? WHERE quotation_id=? AND service_id=?",[$q1,$q2,$s2],'Draft quotation items cannot be moved into published version');
    q3reject($p,"INSERT INTO booking_quotation_items(quotation_id,booking_id,service_id,item_type,description,unit_amount) VALUES (?,?,?,'material','Late addition',1)",[$q1,$b,$s1],'Accepted quotation cannot acquire new charges');
    q3reject($p,'DELETE FROM booking_quotation_items WHERE quotation_id=?',[$q1],'Accepted quotation lines cannot be removed');
    q3reject($p,'DELETE FROM booking_quotations WHERE id=?',[$q1],'Published quotation history cannot be deleted');
    $p->prepare("UPDATE booking_quotations SET status='superseded' WHERE id=?")->execute([$q1]);$p->prepare("UPDATE booking_quotations SET status='accepted',accepted_by=?,accepted_at=NOW() WHERE id=?")->execute([$customer,$q2]);
    q3check($p->query('SELECT accepted_at FROM booking_quotations WHERE id='.$q1)->fetchColumn()!==null,'Superseded version retains historical acceptance');
}finally{if($p->inTransaction())$p->rollBack();}
$after=q3snapshot($p,$before['columns']);file_put_contents($evidence.'/after.json',json_encode($after,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
q3check($before['rows']===$after['rows'],'All pre-existing application rows restored after constraint tests');
q3check($devBefore===q3snapshot($dev),'Development objects and data remain unchanged');
foreach($before['triggers'] as $trigger)q3check(in_array($trigger,$after['triggers'],true),'Existing trigger preserved: '.$trigger['TRIGGER_NAME']);
$installer=file_get_contents(__DIR__.'/../db/install.sql');$expected="\n-- Phase 3A booking and quotation foundation (fresh installations only).\n";
foreach(phase3aSteps() as $sql){$expected.=str_starts_with($sql,'CREATE TRIGGER')?"DELIMITER ;;\n$sql;;\nDELIMITER ;\n":"$sql;\n";}
q3check(str_contains($installer,$expected),'Fresh installer contains the exact rehearsed definitions in dependency order');
echo "$checks Phase 3A checks passed. Evidence: $evidence\n";
