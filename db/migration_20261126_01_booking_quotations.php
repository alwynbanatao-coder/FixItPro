<?php
declare(strict_types=1);

/** Schema only. No booking, approval, eligibility or reservation endpoints. */
function phase3aSteps(): array {
    return [
        'bookings_header'=> <<<'SQL'
ALTER TABLE bookings
 MODIFY category_id INT(11) NULL,
 MODIFY status ENUM('pending','accepted','arrived','in_progress','completed','cancelled','reschedule_requested','declined','overdue','ended_early','unavailable_conflict','quotation_pending') NOT NULL DEFAULT 'pending',
 ADD booking_model ENUM('legacy_hourly','specific_quote') NOT NULL DEFAULT 'legacy_hourly',
 ADD accepted_quotation_id BIGINT UNSIGNED NULL,
 ADD reservation_confirmed_at DATETIME NULL,
 ADD travel_buffer_minutes INT UNSIGNED NULL COMMENT 'NULL means not agreed; no permanent default buffer',
 ADD service_barangay VARCHAR(100) NULL,
 ADD service_street VARCHAR(500) NULL,
 ADD service_house_or_landmark VARCHAR(250) NULL,
 ADD recipient_name VARCHAR(150) NULL,
 ADD recipient_phone VARCHAR(30) NULL,
 ADD recipient_consent_at DATETIME NULL COMMENT 'Customer attests adult recipient consent and permission',
 ADD UNIQUE KEY uq_3a_booking_owner (id,customer_id,worker_id,booking_model),
 ADD UNIQUE KEY uq_3a_booking_model (id,booking_model),
 ADD CONSTRAINT ck_3a_model CHECK (booking_model IN ('legacy_hourly','specific_quote') AND
   ((booking_model='legacy_hourly' AND category_id IS NOT NULL AND accepted_quotation_id IS NULL AND reservation_confirmed_at IS NULL AND status<>'quotation_pending') OR
    (booking_model='specific_quote' AND category_id IS NULL AND hourly_rate_snapshot IS NULL AND minimum_billable_hours_snapshot IS NULL
     AND pricing_method IS NULL AND estimated_labor_cost IS NULL AND estimated_duration_hours IS NULL AND duration_hours IS NULL AND total_price IS NULL))),
 ADD CONSTRAINT ck_3a_reservation CHECK (reservation_confirmed_at IS NULL OR (accepted_quotation_id IS NOT NULL AND status<>'quotation_pending')),
 ADD CONSTRAINT ck_3a_recipient CHECK ((recipient_name IS NULL AND recipient_phone IS NULL AND recipient_consent_at IS NULL) OR
   (COALESCE(CHAR_LENGTH(TRIM(recipient_name)),0)>0 AND COALESCE(CHAR_LENGTH(TRIM(recipient_phone)),0)>0 AND recipient_consent_at IS NOT NULL))
SQL,
        'booking_requested_services'=> <<<'SQL'
CREATE TABLE booking_requested_services (
 booking_id INT(11) NOT NULL,
 booking_model ENUM('legacy_hourly','specific_quote') NOT NULL DEFAULT 'specific_quote' CHECK (booking_model='specific_quote'),
 service_id INT(11) NOT NULL,
 service_name_snapshot VARCHAR(150) NOT NULL,
 quantity DECIMAL(10,3) NOT NULL DEFAULT 1 CHECK (quantity>0),
 quantity_unit VARCHAR(80) NOT NULL,
 progress_status ENUM('requested','in_progress','completed','not_completed','cancelled') NOT NULL DEFAULT 'requested' CHECK (progress_status IN ('requested','in_progress','completed','not_completed','cancelled')),
 progress_notes TEXT NULL,
 completed_at DATETIME NULL,
 PRIMARY KEY (booking_id,service_id),
 CONSTRAINT fk_3a_requested_booking FOREIGN KEY(booking_id,booking_model) REFERENCES bookings(id,booking_model) ON DELETE RESTRICT,
 CONSTRAINT fk_3a_requested_catalog FOREIGN KEY(service_id) REFERENCES service_catalog(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        'booking_quotations'=> <<<'SQL'
CREATE TABLE booking_quotations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 booking_id INT(11) NOT NULL,
 customer_id INT(11) NOT NULL,
 worker_id INT(11) NOT NULL,
 booking_model ENUM('legacy_hourly','specific_quote') NOT NULL DEFAULT 'specific_quote' CHECK (booking_model='specific_quote'),
 version INT UNSIGNED NOT NULL CHECK (version>0),
 status ENUM('draft','offered','accepted','rejected','withdrawn','expired','superseded') NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','offered','accepted','rejected','withdrawn','expired','superseded')),
 total_amount DECIMAL(18,2) NOT NULL CHECK (total_amount>=0),
 currency CHAR(3) NOT NULL DEFAULT 'PHP' CHECK (currency='PHP'),
 estimated_duration_minutes INT UNSIGNED NOT NULL CHECK (estimated_duration_minutes>0),
 proposed_scheduled_at DATETIME NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 decided_at DATETIME NULL,
 accepted_at DATETIME NULL,
 accepted_by INT(11) NULL,
 decision_reason TEXT NULL,
 current_accepted_booking INT(11) GENERATED ALWAYS AS (CASE WHEN status='accepted' THEN booking_id ELSE NULL END) PERSISTENT,
 UNIQUE KEY uq_3a_quote_version (booking_id,version),
 UNIQUE KEY uq_3a_quote_booking (id,booking_id),
 UNIQUE KEY uq_3a_one_accepted (current_accepted_booking),
 KEY idx_3a_quote_expiry (status,expires_at),
 CONSTRAINT fk_3a_quote_owner FOREIGN KEY(booking_id,customer_id,worker_id,booking_model) REFERENCES bookings(id,customer_id,worker_id,booking_model) ON DELETE RESTRICT,
 CONSTRAINT ck_3a_quote_window CHECK (expires_at>created_at AND expires_at<=DATE_ADD(created_at,INTERVAL 24 HOUR) AND expires_at<=proposed_scheduled_at),
 CONSTRAINT ck_3a_quote_accept CHECK ((accepted_at IS NULL AND accepted_by IS NULL AND status<>'accepted') OR
   (accepted_at IS NOT NULL AND accepted_by IS NOT NULL AND accepted_by=customer_id AND accepted_at>=created_at AND accepted_at<expires_at AND status IN ('accepted','superseded')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        'booking_quotation_items'=> <<<'SQL'
CREATE TABLE booking_quotation_items (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 quotation_id BIGINT UNSIGNED NOT NULL,
 booking_id INT(11) NOT NULL,
 service_id INT(11) NOT NULL,
 item_type ENUM('labor','material') NOT NULL CHECK (item_type IN ('labor','material')),
 description VARCHAR(200) NOT NULL CHECK (CHAR_LENGTH(TRIM(description))>0),
 quantity DECIMAL(10,3) NOT NULL DEFAULT 1 CHECK (quantity>0),
 unit_amount DECIMAL(12,2) NOT NULL CHECK (unit_amount>=0),
 line_amount DECIMAL(22,2) GENERATED ALWAYS AS (ROUND(quantity*unit_amount,2)) PERSISTENT,
 labor_service INT(11) GENERATED ALWAYS AS (CASE WHEN item_type='labor' THEN service_id ELSE NULL END) PERSISTENT,
 UNIQUE KEY uq_3a_labor_service (quotation_id,labor_service),
 UNIQUE KEY uq_3a_item_identity (quotation_id,service_id,item_type,description),
 CONSTRAINT fk_3a_item_quote FOREIGN KEY(quotation_id,booking_id) REFERENCES booking_quotations(id,booking_id) ON DELETE RESTRICT,
 CONSTRAINT fk_3a_item_requested FOREIGN KEY(booking_id,service_id) REFERENCES booking_requested_services(booking_id,service_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        'accepted_quote_fk'=> 'ALTER TABLE bookings ADD CONSTRAINT fk_3a_accepted_quote FOREIGN KEY(accepted_quotation_id,id) REFERENCES booking_quotations(id,booking_id) ON DELETE RESTRICT',
        // Published and accepted price payloads never change: create another version.
        'trg_3a_quote_update'=> <<<'SQL'
CREATE TRIGGER trg_3a_quote_update BEFORE UPDATE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' AND (NOT(NEW.id<=>OLD.id) OR NOT(NEW.booking_id<=>OLD.booking_id) OR NOT(NEW.customer_id<=>OLD.customer_id)
  OR NOT(NEW.worker_id<=>OLD.worker_id) OR NOT(NEW.booking_model<=>OLD.booking_model) OR NOT(NEW.version<=>OLD.version)
  OR NOT(NEW.total_amount<=>OLD.total_amount) OR NOT(NEW.currency<=>OLD.currency) OR NOT(NEW.estimated_duration_minutes<=>OLD.estimated_duration_minutes)
  OR NOT(NEW.proposed_scheduled_at<=>OLD.proposed_scheduled_at) OR NOT(NEW.created_at<=>OLD.created_at) OR NOT(NEW.expires_at<=>OLD.expires_at)
  OR NEW.status='draft') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation payload is immutable; create a new version.'; END IF;
 IF OLD.accepted_at IS NOT NULL AND (NOT(NEW.accepted_at<=>OLD.accepted_at) OR NOT(NEW.accepted_by<=>OLD.accepted_by) OR NEW.status NOT IN ('accepted','superseded'))
 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Historical quotation acceptance must be preserved.'; END IF;
END
SQL,
        'trg_3a_quote_delete'=> <<<'SQL'
CREATE TRIGGER trg_3a_quote_delete BEFORE DELETE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation history cannot be deleted.'; END IF;
END
SQL,
        'trg_3a_quote_insert'=> <<<'SQL'
CREATE TRIGGER trg_3a_quote_insert BEFORE INSERT ON booking_quotations FOR EACH ROW
BEGIN
 IF NEW.status<>'draft' OR NEW.accepted_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Create a draft before publishing a quotation.'; END IF;
END
SQL,
    ] + phase3aItemTriggers();
}
function phase3aItemTriggers(): array {
    $out=[];
    foreach(['INSERT','UPDATE','DELETE'] as $event){
        $name='trg_3a_item_'.strtolower($event);
        $parents=$event==='UPDATE'?['LEAST(OLD.quotation_id,NEW.quotation_id)','GREATEST(OLD.quotation_id,NEW.quotation_id)']:[$event==='DELETE'?'OLD.quotation_id':'NEW.quotation_id'];$checks='';
        foreach($parents as $parent)$checks.=" SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=$parent FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF;";
        $out[$name]="CREATE TRIGGER $name BEFORE $event ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); $checks END";
    }
    return $out;
}
function phase3aSignature(PDO $p,string $step): ?string {
    if($step==='bookings_header'){
        $columns=['category_id','status','booking_model','accepted_quotation_id','reservation_confirmed_at','travel_buffer_minutes','service_barangay','service_street','service_house_or_landmark','recipient_name','recipient_phone','recipient_consent_at'];
        $q=$p->query("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' ORDER BY ORDINAL_POSITION");$rows=array_values(array_filter($q->fetchAll(PDO::FETCH_ASSOC),fn($r)=>in_array($r['COLUMN_NAME'],$columns,true)));
        if(count($rows)!==count($columns))return null;
        $indexes=$p->query("SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND INDEX_NAME LIKE 'uq_3a_%' ORDER BY INDEX_NAME,SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
        $checks=$p->query("SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND CONSTRAINT_NAME LIKE 'ck_3a_%' ORDER BY CONSTRAINT_NAME")->fetchAll(PDO::FETCH_ASSOC);
        return hash('sha256',serialize([$rows,$indexes,$checks]));
    }
    if($step==='accepted_quote_fk'){
        $r=$p->query("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND CONSTRAINT_NAME='fk_3a_accepted_quote' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);return $r?hash('sha256',serialize($r)):null;
    }
    if(str_starts_with($step,'trg_')){
        $q=$p->prepare('SELECT ACTION_STATEMENT,ACTION_TIMING,EVENT_MANIPULATION,EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?');$q->execute([$step]);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?hash('sha256',serialize($r)):null;
    }
    $q=$p->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$step]);
    if(!$q->fetchColumn())return null;
    return hash('sha256',preg_replace('/ AUTO_INCREMENT=\d+/','',$p->query('SHOW CREATE TABLE `'.$step.'`')->fetch(PDO::FETCH_NUM)[1]));
}
function migrateBookingQuotations(PDO $p,string $target,bool $authorizeDevelopment=false): void {
    if(!in_array($target,['skilledworker_backupdb_test','skilledworker_backupdb'],true)||($target==='skilledworker_backupdb'&&!$authorizeDevelopment)
      ||$p->query('SELECT DATABASE()')->fetchColumn()!==$target||(int)$p->query('SELECT @@port')->fetchColumn()!==3307||$p->inTransaction())throw new RuntimeException('Unauthorized migration target or enclosing transaction.');
    $version='20261126_01_booking_quotations';$hash=hash_file('sha256',__FILE__);$tracked=false;
    $lock='phase3a:'.$target;$q=$p->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)throw new RuntimeException('Migration locked.');
    try{
        $q=$p->prepare('SELECT * FROM schema_migrations WHERE version=?');$q->execute([$version]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if($r&&!hash_equals($r['checksum'],$hash))throw new RuntimeException('Migration checksum mismatch.');
        $steps=$r?json_decode($r['completed_steps'],true,512,JSON_THROW_ON_ERROR):[];
        if(!$r)$p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")->execute([$version,$hash]);$tracked=true;
        foreach(phase3aSteps() as $step=>$sql){
            $actual=phase3aSignature($p,$step);
            if(isset($steps[$step])){if($actual!==$steps[$step])throw new RuntimeException('Tracked schema drift: '.$step);continue;}
            if($actual!==null)throw new RuntimeException('Untracked object/partial step requires reconciliation: '.$step);
            // MariaDB DDL implicitly commits; persist every verified step separately.
            $p->exec($sql);$signature=phase3aSignature($p,$step);if($signature===null)throw new RuntimeException('Schema verification failed: '.$step);$steps[$step]=$signature;
            $p->prepare("UPDATE schema_migrations SET state='running',completed_steps=?,last_error=NULL WHERE version=?")->execute([json_encode($steps,JSON_THROW_ON_ERROR),$version]);
        }
        foreach($steps as $step=>$signature)if(phase3aSignature($p,$step)!==$signature)throw new RuntimeException('Final schema verification failed: '.$step);
        $p->prepare("UPDATE schema_migrations SET state='applied',last_error=NULL,applied_at=COALESCE(applied_at,NOW()) WHERE version=?")->execute([$version]);
    }catch(Throwable $e){if($tracked)$p->prepare("UPDATE schema_migrations SET state='failed',last_error=? WHERE version=?")->execute([substr($e->getMessage(),0,1500),$version]);throw $e;}
    finally{$q=$p->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
