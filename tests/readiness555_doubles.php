<?php
// PDO-shaped test doubles only. Constructors never create a database connection.
class Task555Statement extends PDOStatement {
    private Closure $run;
    private mixed $result = null;
    public function __construct(callable $run) { $this->run=Closure::fromCallable($run); }
    public function execute(?array $params=null): bool { $this->result=($this->run)($params??[]); return true; }
    public function fetchColumn(int $column=0): mixed { return $this->result; }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $orientation=PDO::FETCH_ORI_NEXT,int $offset=0): mixed { return $this->result; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array { return is_array($this->result)?$this->result:[]; }
}
class Task555ReadinessPDO extends PDO {
    public array $counts=['services'=>1,'days'=>7,'documents'=>1,'certifications'=>0];
    public array $worker=[];
    public function __construct() {}
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        return new Task555Statement(function()use($query){
            if(str_contains($query,'SELECT COUNT(*)')) {
                foreach(['worker_services'=>'services','worker_schedule'=>'days','worker_verifications'=>'documents','worker_certifications'=>'certifications'] as $table=>$key) if(str_contains($query,$table))return $this->counts[$key];
            }
            if(str_contains($query,'JOIN worker_profiles'))return $this->worker;
            if(str_contains($query,'worker_unavailable_dates'))return false;
            if(str_contains($query,'worker_schedule'))return ['is_working'=>1,'start_time'=>'08:00:00','end_time'=>'20:00:00'];
            if(str_contains($query,'SELECT c.name'))return ['name'=>'Synthetic service'];
            if(str_contains($query,'FROM bookings'))return [];
            throw new LogicException('Unexpected readiness fixture query.');
        });
    }
}
class Task555MaintenanceState {
    public ?int $lastRun=null;
    public ?int $owner=null;
    public int $now=1000;
    public array $transitions=[];
    public array $notifications=[];
}
class Task555MaintenancePDO extends PDO {
    public Task555MaintenanceState $state;
    public bool $transaction=false,$failCompletion=false,$failRelease=false,$nullLock=false;
    public array $events=[];
    public int $rollbacks=0;
    public function __construct(?Task555MaintenanceState $state=null) { $this->state=$state??new Task555MaintenanceState(); }
    public function inTransaction(): bool { return $this->transaction; }
    public function beginTransaction(): bool { if($this->transaction)throw new LogicException('Nested fixture transaction');$this->transaction=true;$this->events[]='begin';return true; }
    public function commit(): bool { $this->transaction=false;$this->events[]='commit';return true; }
    public function rollBack(): bool { $this->transaction=false;$this->rollbacks++;return true; }
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        return new Task555Statement(function()use($query){
            if(str_contains($query,'GET_LOCK')){
                if($this->nullLock)return null;
                if($this->state->owner!==null && $this->state->owner!==spl_object_id($this))return 0;
                $this->state->owner=spl_object_id($this);return 1;
            }
            if(str_contains($query,'RELEASE_LOCK')){
                if($this->failRelease)throw new PDOException('SYNTHETIC_PRIVATE_RELEASE');
                if($this->state->owner!==spl_object_id($this))return 0;
                $this->state->owner=null;return 1;
            }
            if(str_contains($query,'INSERT IGNORE INTO system_jobs'))return true;
            if(str_contains($query,'SELECT last_run_at'))return ['last_run_at'=>$this->state->lastRun,'ran_recently'=>$this->state->lastRun!==null && $this->state->lastRun>$this->state->now-300?1:0];
            if(str_contains($query,'UPDATE system_jobs')){
                if($this->failCompletion)throw new PDOException('SYNTHETIC_PRIVATE_COMPLETION');
                $this->events[]='completion';$this->state->lastRun=$this->state->now;return true;
            }
            throw new LogicException('Unexpected maintenance fixture query.');
        });
    }
}
