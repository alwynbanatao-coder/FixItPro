<?php
require_once __DIR__ . '/upload_helper.php';

/** Existing protected uploads only; never resolve a client-controlled external path. */
function profileUploadFile(string $relative, ?string $directory = null): string {
    if (str_contains($relative, '..') || !preg_match('~^assets/uploads/(verifications|certifications|portfolio|resumes)/[A-Za-z0-9][A-Za-z0-9_.-]*\.(jpg|jpeg|png|webp|pdf)$~D', $relative, $match)
        || ($directory !== null && $match[1] !== $directory)) {
        throw new DomainException('The document is unavailable. Please upload it again.');
    }
    $subdirectory = $match[1];
    if (in_array($subdirectory, ['verifications', 'resumes'], true)
        && defined('PRIVATE_STORAGE_PATH') && is_string(PRIVATE_STORAGE_PATH)) {
        $privateDir = realpath(PRIVATE_STORAGE_PATH . DIRECTORY_SEPARATOR . $subdirectory);
        $privatePath = realpath(PRIVATE_STORAGE_PATH . DIRECTORY_SEPARATOR . $subdirectory . DIRECTORY_SEPARATOR . basename($relative));
        if ($privateDir && $privatePath
            && str_starts_with($privatePath, $privateDir . DIRECTORY_SEPARATOR)
            && is_file($privatePath) && is_readable($privatePath) && filesize($privatePath) > 0) {
            return $privatePath;
        }
    }
    $root = realpath(__DIR__ . '/../assets/uploads/' . $match[1]);
    $path = realpath(__DIR__ . '/../' . $relative);
    if (!$root || !$path || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path) || !is_readable($path) || filesize($path) < 1) {
        throw new DomainException('The document is unavailable. Please upload it again.');
    }
    return $path;
}

/** Append-only recovery inventory. Files are retained, never automatically removed. */
final class ProfileUploadRecovery {
    private string $path;
    private array $preparedPaths = [];
    public string $id;
    public function __construct(string $purpose, int $userId = 0) {
        $this->id = bin2hex(random_bytes(16));
        $dir = __DIR__ . '/../storage/private/upload_recovery';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Upload recovery storage unavailable.');
        $this->path = $dir . '/' . $this->id . '.jsonl';
        $this->append(['event'=>'created', 'purpose'=>$purpose, 'user_id'=>$userId]);
    }
    private function append(array $event): void {
        $event['at'] = gmdate('c');
        $handle = @fopen($this->path, 'ab');
        if (!$handle) throw new RuntimeException('Upload recovery storage unavailable.');
        try {
            if (!flock($handle, LOCK_EX)) throw new RuntimeException('Upload recovery storage unavailable.');
            $line = json_encode($event, JSON_THROW_ON_ERROR) . "\n";
            if (@fwrite($handle, $line) !== strlen($line) || !@fflush($handle)) throw new RuntimeException('Upload recovery storage unavailable.');
            if (function_exists('fsync') && !fsync($handle)) throw new RuntimeException('Upload recovery storage unavailable.');
        } finally {flock($handle, LOCK_UN); fclose($handle);}
        @chmod($this->path, 0600);
    }
    public function save(array $file, string $directory, array $mimes): string {
        return handleSecureUpload($file, $directory, $mimes, function(string $path): void {
            $this->append(['event'=>'prepared', 'file_path'=>$path]);
            $this->preparedPaths[]=$path;
        });
    }
    /** After SQL rollback, remove only this request's unlinked new identity files. */
    public function cleanupRolledBackIdentityFiles(PDO $pdo): void {
        $linked=$pdo->prepare('SELECT 1 FROM worker_verifications WHERE file_path=? LIMIT 1');
        $profileLinked=$pdo->prepare('SELECT 1 FROM worker_profiles WHERE id_document=? LIMIT 1');
        foreach ($this->preparedPaths as $relative) {
            if (!preg_match('~^assets/uploads/verifications/[a-f0-9]{32}\.(jpg|png)$~D',$relative)) continue;
            try {
                $linked->execute([$relative]); $profileLinked->execute([$relative]);
                if ($linked->fetchColumn() || $profileLinked->fetchColumn()) continue;
                $file=profileUploadFile($relative,'verifications');
                if (@unlink($file)) $this->append(['event'=>'unlinked_after_rollback','file_path'=>$relative]);
            } catch (Throwable $error) {
                error_log('Identity upload recovery requires reconciliation: '.$this->id);
            }
        }
    }
    public function finish(string $state): void {
        try {$this->append(['event'=>$state]);}
        catch (Throwable $e) {error_log('Upload recovery inventory requires reconciliation: ' . $this->id);}
    }
    public function cleanupRolledBackCredentialFiles(PDO $pdo): void {
        // Only randomized paths created by this request; never an existing linked document.
        foreach($this->preparedPaths as $relative) {
            if(!preg_match('~^assets/uploads/certifications/[a-f0-9]{32}\.(jpg|png|pdf)$~D',$relative))continue;
            try {
                $q=$pdo->prepare('SELECT 1 FROM worker_certifications WHERE file_path=? LIMIT 1');$q->execute([$relative]);if($q->fetchColumn())continue;
                $raw=__DIR__.'/../'.$relative;
                if(is_link($raw))continue;
                $root=realpath(__DIR__.'/../assets/uploads/certifications');$path=realpath($raw);
                if(!$root||!$path||!is_file($path)||!str_starts_with($path,$root.DIRECTORY_SEPARATOR))continue;
                if(!unlink($path))throw new RuntimeException('Cleanup failed');
                $this->append(['event'=>'unlinked_after_rollback','file_path'=>$relative]);
            } catch(Throwable $e) {error_log('Credential upload recovery requires reconciliation: '.$this->id);}
        }
    }
    public static function finishRegistration(mixed $id, string $state): void {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) return;
        // Append only; a missing inventory must not create a fictitious recovery record.
        $path = __DIR__ . '/../storage/private/upload_recovery/' . $id . '.jsonl';
        if (!is_file($path)) return;
        if (@file_put_contents($path, json_encode(['event'=>$state,'at'=>gmdate('c')]) . "\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('Upload recovery inventory requires reconciliation: ' . $id);
        }
    }

    /** Reconcile only old, uncommitted identity files; never touch linked evidence. */
    public static function cleanupAbandonedIdentityUploads(PDO $pdo, int $limit = 20): array {
        $directory = realpath(__DIR__ . '/../storage/private/upload_recovery');
        $privateRoot = realpath(__DIR__ . '/../storage/private');
        if (!$directory || !$privateRoot || !str_starts_with($directory, $privateRoot . DIRECTORY_SEPARATOR))
            return ['status'=>'unavailable','cleaned'=>0];
        $referenced = $pdo->prepare('SELECT 1 FROM worker_verifications WHERE file_path=? LIMIT 1');
        $profileReference = $pdo->prepare('SELECT 1 FROM worker_profiles WHERE id_document=? LIMIT 1');
        $cleaned = 0;
        $checked = 0;
        foreach (new DirectoryIterator($directory) as $entry) {
            if ($checked >= $limit) break;
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile() || !preg_match('/^[a-f0-9]{32}\.jsonl$/D', $entry->getFilename())) continue;
            if ($entry->getMTime() > time() - 86400) continue;
            ++$checked;
            $handle = @fopen($entry->getPathname(), 'r+');
            if (!$handle) continue;
            try {
                if (!flock($handle, LOCK_EX)) continue;
                $lines = stream_get_contents($handle);
                if (!is_string($lines)) continue;
                $events = array_map('json_decode', array_filter(explode("\n", $lines)));
                if (!$events || !is_object($events[0]) || !in_array($events[0]->purpose ?? null,['registration_identity','worker_identity_resubmission'],true)) continue;
                if (count(array_filter($events, 'is_object')) !== count($events)) continue;
                $states = array_map(static fn($event) => is_object($event) ? ($event->event ?? '') : '', $events);
                if (array_intersect($states, ['committed','abandoned_cleaned'])) continue;
                $paths = [];
                foreach ($events as $event) if (is_object($event) && ($event->event ?? null) === 'prepared') $paths[] = $event->file_path ?? null;
                $safe = true;
                $deletable = [];
                foreach (array_unique($paths) as $path) {
                    if (!is_string($path) || !preg_match('~^assets/uploads/verifications/[a-f0-9]{32}\.(jpg|png)$~D', $path)) { $safe = false; break; }
                    $referenced->execute([$path]);$profileReference->execute([$path]);
                    if ($referenced->fetchColumn() || $profileReference->fetchColumn()) { $safe = false; break; }
                    try { $actual = profileUploadFile($path, 'verifications'); }
                    catch (DomainException $exception) { continue; } // A missing file is already reconciled.
                    $deletable[] = $actual;
                }
                if (!$safe) continue;
                foreach ($deletable as $actual) if (!@unlink($actual)) { $safe = false; break; }
                if (!$safe) continue;
                fseek($handle, 0, SEEK_END);
                $event = json_encode(['event'=>'abandoned_cleaned','at'=>gmdate('c')]) . "\n";
                if (fwrite($handle, $event) === strlen($event) && fflush($handle)) ++$cleaned;
            } finally { flock($handle, LOCK_UN); fclose($handle); }
        }
        return ['status'=>'ok','cleaned'=>$cleaned];
    }
}
