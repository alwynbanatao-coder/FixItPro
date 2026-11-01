<?php
require_once __DIR__ . '/upload_helper.php';

/** Existing protected uploads only; never resolve a client-controlled external path. */
function profileUploadFile(string $relative, ?string $directory = null): string {
    if (str_contains($relative, '..') || !preg_match('~^assets/uploads/(verifications|certifications|portfolio)/[A-Za-z0-9][A-Za-z0-9_.-]*\.(jpg|jpeg|png|webp|pdf)$~D', $relative, $match)
        || ($directory !== null && $match[1] !== $directory)) {
        throw new DomainException('The document is unavailable. Please upload it again.');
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
        });
    }
    public function finish(string $state): void {
        try {$this->append(['event'=>$state]);}
        catch (Throwable $e) {error_log('Upload recovery inventory requires reconciliation: ' . $this->id);}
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
}
