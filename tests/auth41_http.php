<?php
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/../includes/auth.php';
if(!in_array(DB_NAME,['fixitpro_auth41_test','fixitpro_profile42_test','fixitpro_phase4_integration_test','fixitpro_discovery52_test','fixitpro_eligibility53_test','fixitpro_scoring54_test','fixitpro_explanation55_test','fixitpro_phase5_final_run_test'],true)||getDB()->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Auth test database required.');
final class Auth41HttpServer {
    public int $port; private $process;
    public function __construct(){
        if(!getenv('AUTH41_PRIVATE_DIR'))throw new RuntimeException('Private test mail directory required.');
        $socket=stream_socket_server('tcp://127.0.0.1:0');$this->port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
        $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
        $this->process=proc_open([PHP_BINARY,'-d','auto_prepend_file='.__DIR__.'/auth41_bootstrap.php','-S','127.0.0.1:'.$this->port,'-t',dirname(__DIR__,2),__DIR__.'/auth41_router.php'],[0=>['pipe','r'],1=>['file',$null,'a'],2=>['file',$null,'a']],$pipes);fclose($pipes[0]);
        for($i=0;$i<100;$i++){$s=@fsockopen('127.0.0.1',$this->port,$errno,$error,.1);if($s){fclose($s);return;}usleep(50000);}throw new RuntimeException('Guarded HTTP server not ready.');
    }
    public function close():void{if(is_resource($this->process)){proc_terminate($this->process);proc_close($this->process);}}
    public function __destruct(){$this->close();}
}
final class Auth41HttpClient {
    private string $cookie='';
    public function __construct(private Auth41HttpServer $server,?string $sid=null){if($sid)$this->cookie='PHPSESSID='.$sid;}
    public function request(string $path,?array $form=null):array{
        $headers=[];$c=curl_init('http://127.0.0.1:'.$this->server->port.'/Skilledworkers2'.$path);
        curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>20,CURLOPT_COOKIE=>$this->cookie,CURLOPT_HEADERFUNCTION=>function($c,$line)use(&$headers){$headers[]=$line;return strlen($line);}]);
        if($form!==null)curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($form)]);
        $body=curl_exec($c);$status=(int)curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);$location='';
        foreach($headers as$line){if(preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/i',$line,$m))$this->cookie=$m[1];if(str_starts_with(strtolower($line),'location:'))$location=trim(substr($line,9));}
        return ['status'=>$status,'location'=>$location,'body'=>$body===false?'':$body];
    }
    public function csrf(string $path='/login.php'):string{$r=$this->request($path);if(!preg_match('/name="csrf_token"[^>]*value="([^"]+)"/',$r['body'],$m))throw new RuntimeException('No test CSRF field.');return html_entity_decode($m[1],ENT_QUOTES);}
}
function auth41CapturedMail(string $email):array{
    $file=getenv('AUTH41_PRIVATE_DIR').'/mail-'.hash('sha256',$email).'.json';$mail=is_file($file)?json_decode(file_get_contents($file),true):[];$html=$mail['html']??'';
    preg_match('/<strong>(\d{6})<\/strong>/',$html,$otp);preg_match('/href="([^"]+)"/',$html,$url);
    return ['otp'=>$otp[1]??null,'url'=>isset($url[1])?html_entity_decode($url[1],ENT_QUOTES):null,'count'=>(int)($mail['count']??0)];
}
