<?php
// Pure policy checks. No authentication/configuration bootstrap or DB access.
require_once dirname(__DIR__) . '/includes/upload_helper.php';
require_once dirname(__DIR__) . '/includes/auth_workflows.php';
$checks=0;
function registrationCheck(bool $ok, string $label): void {
    global $checks; $checks++; if (!$ok) throw new RuntimeException('FAIL: '.$label);
}
registrationCheck(MAX_UPLOAD_BYTES === 5*1024*1024, 'authoritative upload limit unchanged');
foreach ([UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE,UPLOAD_ERR_NO_FILE] as $code) {
    try { inspectSecureUpload(['error'=>$code]); throw new LogicException('upload unexpectedly accepted'); }
    catch (RuntimeException $e) { registrationCheck(true,'invalid upload refused'); }
}
try { inspectSecureUpload(['error'=>UPLOAD_ERR_OK,'tmp_name'=>null,'name'=>[]]); throw new LogicException('malformed upload accepted'); }
catch (RuntimeException $e) { registrationCheck(true,'malformed upload refused'); }
$fixture=tmpfile();
if ($fixture === false) throw new RuntimeException('Synthetic temporary fixture unavailable');
try {
    fwrite($fixture, "%PDF-1.4\nSynthetic upload validation fixture\n%%EOF"); fflush($fixture);
    $temporaryPath=stream_get_meta_data($fixture)['uri'];
    $file=['error'=>UPLOAD_ERR_OK,'tmp_name'=>$temporaryPath,'name'=>'synthetic.pdf'];
    registrationCheck(inspectSecureUpload($file, ['application/pdf'])['extension']==='pdf', 'valid synthetic PDF accepted');
    try { inspectSecureUpload(array_replace($file,['name'=>'synthetic.php']), ['application/pdf']); throw new LogicException('extension mismatch accepted'); }
    catch (RuntimeException $e) { registrationCheck(true,'extension mismatch refused'); }
    ftruncate($fixture, MAX_UPLOAD_BYTES+1); fflush($fixture); clearstatcache(true,$temporaryPath);
    try { inspectSecureUpload($file,['application/pdf']); throw new LogicException('oversized file accepted'); }
    catch (RuntimeException $e) { registrationCheck(true,'oversized synthetic file refused'); }
} finally { fclose($fixture); } // PHP-owned temporary fixture only, no project upload path.
$root=dirname(__DIR__);
$registration=file_get_contents($root.'/register.php');
registrationCheck(!str_contains($registration,'Max 10MB'), 'old guidance removed');
registrationCheck(str_contains($registration,'5 MB'), 'identity guidance matches upload limit');
foreach (['Philippine Passport','Philippine National ID',"Driver's License",'PRC Professional ID','UMID'] as $type)
    registrationCheck(workerIdentityKinds($type)===['front','selfie'], 'all supported IDs require front and selfie only: ' . $type);
try { workerIdentityKinds('Professional Certificate'); throw new LogicException('certificate accepted as identity'); }
catch (DomainException $exception) { registrationCheck(true, 'certificate cannot replace identity evidence'); }
$cameraScript=file_get_contents($root.'/assets/js/identity_capture.js');
registrationCheck(str_contains($cameraScript,'getUserMedia') && str_contains($registration,'Upload Files'), 'camera capture and explicit fallback exist');
registrationCheck(str_contains($registration,"beginAuthOtp(\$pendingRegistration, 'register')"), 'registration OTP entry retained');
foreach (['09171234567','+639171234567'] as $mobile)
    registrationCheck(normalizeRegistrationMobile($mobile)==='09171234567', 'accepted Philippine mobile uses one stored format');
foreach (['','9171234567','+63917123456','0917123456','099999999999','+63 9171234567',[],null] as $mobile)
    registrationCheck(normalizeRegistrationMobile($mobile)===null, 'missing or malformed registration mobile rejected');
registrationCheck(str_contains($registration,'recordCustomerRegistrationAttempt('), 'customer registration uses shared attempt throttle');
registrationCheck(strpos($registration,'canResumeCustomerRegistration($_SESSION') < strpos($registration,'recordCustomerRegistrationAttempt($pdo'), 'unchanged pending customer OTP checked before registration throttle');
registrationCheck(str_contains($registration,"'terms_accepted'   => \$selectedRole === 'customer'"), 'customer agreement carried to OTP completion');
registrationCheck(str_contains($registration,'required pattern="(?:09[0-9]{9}|\+639[0-9]{9})"'), 'both roles require Philippine mobile format');
$unusedPdo = new class extends PDO { public function __construct() {} };
$pendingCustomer = ['role'=>'customer','name'=>'Synthetic Customer','email'=>'synthetic@example.test',
    'phone'=>'09171234567','terms_accepted'=>true];
foreach ([['phone'=>'123'],['terms_accepted'=>false],['email'=>'invalid'],['name'=>' '],['role'=>'admin']] as $invalid) {
    try { registerVerifiedAccount($unusedPdo, array_replace($pendingCustomer,$invalid)); throw new LogicException('invalid pending account accepted'); }
    catch (DomainException $exception) { registrationCheck(true, 'invalid or unauthorized pending account rejected before database access'); }
}
foreach (['', '123', '+63917123456'] as $invalidWorkerPhone) {
    try { registerVerifiedAccount($unusedPdo, ['role'=>'worker','phone'=>$invalidWorkerPhone]); throw new LogicException('invalid worker phone accepted'); }
    catch (DomainException $exception) { registrationCheck(true, 'invalid worker phone rejected before identity or database access'); }
}
$authSource=file_get_contents($root.'/includes/auth.php');
registrationCheck(str_contains($authSource,"empty(\$user['email_verified_at'])"), 'protected sessions recheck email verification');
$submitted = ['role'=>'customer','name'=>'Synthetic Customer','email'=>'synthetic@example.test',
    'phone'=>'+639171234567','password'=>'SyntheticPassword123!','terms_accepted'=>true];
$challenge = ['otp_mode'=>'register','pending_register'=>[
    'role'=>'customer','name'=>$submitted['name'],'email'=>$submitted['email'],
    'phone'=>'09171234567','password'=>password_hash($submitted['password'], PASSWORD_DEFAULT),
    'terms_accepted'=>true],
    'login_otp'=>'123456','otp_time'=>1000,'otp_attempts'=>0];
registrationCheck(canResumeCustomerRegistration($challenge,$submitted,1299), 'unchanged pending customer challenge resumes before deadline');
foreach ([['name'=>'Changed Name'],['email'=>'other@example.test'],['phone'=>'09181234567'],
          ['password'=>'DifferentPassword123!'],['role'=>'worker'],['terms_accepted'=>false]] as $change)
    registrationCheck(!canResumeCustomerRegistration($challenge,array_replace($submitted,$change),1100), 'changed registration details require new attempt');
foreach ([['otp_mode'=>'email_verify'],['login_otp'=>''],['otp_time'=>1101],['otp_attempts'=>3],['pending_register'=>null]] as $change)
    registrationCheck(!canResumeCustomerRegistration(array_replace($challenge,$change),$submitted,1100), 'unusable or unrelated OTP cannot bypass attempt limit');
registrationCheck(!canResumeCustomerRegistration($challenge,$submitted,1300), 'expired OTP cannot resume without new attempt');
registrationCheck(!canResumeCustomerRegistration([], $submitted,1100), 'another session cannot reuse pending OTP allowance');
registrationCheck(pendingRegistrationRestartReason($challenge['pending_register'])===null, 'complete customer pending registration remains valid');
registrationCheck(pendingRegistrationRestartReason(array_replace($challenge['pending_register'],['phone'=>'']))!==null, 'old pending registration without mobile must restart');
registrationCheck(pendingRegistrationRestartReason(array_replace($challenge['pending_register'],['terms_accepted'=>false]))!==null, 'old customer pending registration without agreement must restart');
$workerPending=['role'=>'worker','name'=>'Synthetic Worker','email'=>'worker@example.test','phone'=>'09181234567'];
registrationCheck(pendingRegistrationRestartReason($workerPending)===null, 'complete worker challenge remains available');
registrationCheck(str_contains(file_get_contents($root.'/login.php'), "getFlash('error')"), 'historical verification redirect has visible login explanation');
$otpSession = $_SESSION ?? [];
$_SESSION = ['login_otp'=>'123456','otp_time'=>1000,'otp_attempts'=>0];
validateAuthOtp('123456',1299);
registrationCheck(true, 'existing OTP accepts a correct code before expiry');
try { validateAuthOtp('123456',1300); throw new LogicException('expired OTP accepted'); }
catch (DomainException $exception) { registrationCheck(true, 'existing OTP expires at five minutes'); }
foreach (['000000','999999','12345'] as $invalidCode) {
    try { validateAuthOtp($invalidCode,1100); throw new LogicException('invalid OTP accepted'); }
    catch (DomainException $exception) { registrationCheck(true, 'invalid OTP consumes an attempt'); }
}
try { validateAuthOtp('123456',1100); throw new LogicException('OTP accepted after retry cap'); }
catch (DomainException $exception) { registrationCheck(true, 'correct OTP blocked after three failed attempts'); }
clearAuthChallenge();
try { validateAuthOtp('123456',1100); throw new LogicException('consumed OTP accepted'); }
catch (DomainException $exception) { registrationCheck(true, 'cleared OTP cannot be reused'); }
$_SESSION = $otpSession;
$login=file_get_contents($root.'/login.php');
registrationCheck(str_contains($login,"\$user['role'] !== ROLE_ADMIN && !empty(\$user['email_verified_at'])"), 'verified non-admin login boundary retained');
registrationCheck(str_contains($login,"\$user['role'] === ROLE_ADMIN ? 'login' : 'email_verify'"), 'admin login OTP boundary retained');
// Exercise the real throttle helper with an in-memory statement double; no MariaDB connection.
if (!defined('DB_NAME')) define('DB_NAME', 'synthetic_registration_test');
class RegistrationThrottlePDO extends PDO {
    public array $counts = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return new RegistrationThrottleStatement($this, $query);
    }
}
class RegistrationThrottleStatement extends PDOStatement {
    private RegistrationThrottlePDO $connection;
    private string $queryText;
    private int $result = 0;
    public function __construct(RegistrationThrottlePDO $connection, string $queryText) {
        $this->connection = $connection; $this->queryText = $queryText;
    }
    public function execute(?array $params = null): bool {
        $key = (string)($params[0] ?? '');
        if (str_contains($this->queryText, 'GET_LOCK') || str_contains($this->queryText, 'RELEASE_LOCK')) $this->result = 1;
        elseif (str_contains($this->queryText, 'SELECT COUNT(*)')) $this->result = $this->connection->counts[$key] ?? 0;
        elseif (str_contains($this->queryText, 'INSERT INTO login_attempts')) $this->connection->counts[$key] = ($this->connection->counts[$key] ?? 0) + 1;
        else throw new LogicException('Unexpected throttle query in database-free test.');
        return true;
    }
    public function fetchColumn(int $column = 0): mixed { return $this->result; }
}
$throttle = new RegistrationThrottlePDO();
for ($i=0; $i<30; $i++) registrationCheck(recordCustomerRegistrationAttempt($throttle,"unique-$i@example.test",'192.0.2.4'), 'shared IP remains below allowance');
registrationCheck(!recordCustomerRegistrationAttempt($throttle,'another@example.test','192.0.2.4'), 'shared IP limit applies after 30 new attempts');
$throttle = new RegistrationThrottlePDO();
for ($i=1; $i<=8; $i++) registrationCheck(recordCustomerRegistrationAttempt($throttle,'same@example.test',"192.0.2.$i"), 'email remains below allowance across IPs');
registrationCheck(!recordCustomerRegistrationAttempt($throttle,'same@example.test','192.0.2.9'), 'per-email limit survives IP switching');
registrationCheck(!recordCustomerRegistrationAttempt($throttle,'same@example.test','not-an-ip'), 'unknown client address fails closed');
echo "PASS: {$checks} database-free registration/upload/auth-boundary checks.\n";
