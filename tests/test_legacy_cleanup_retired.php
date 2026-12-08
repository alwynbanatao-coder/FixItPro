<?php
// Test only the inspected retired stub, never the original destructive script.
$script = __DIR__ . '/execute_cleanup.php';
$source = file_get_contents($script);
$checks = 0;
function retiredCheck(bool $ok, string $label): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
}
// Fail BEFORE starting a subprocess if the stub gains any dependency or call
// capable of reading/writing DBs, directories, arguments, or fixture files.
$tokens = token_get_all($source);
foreach ($tokens as $i => $token) {
    if (!is_array($token)) continue;
    retiredCheck(!in_array($token[0], [T_INCLUDE,T_INCLUDE_ONCE,T_REQUIRE,T_REQUIRE_ONCE,T_NEW,T_EVAL,T_VARIABLE], true), 'stub remains dependency-free and cannot use paths');
    if ($token[0] === T_STRING) {
        $next = $i + 1;
        while (isset($tokens[$next]) && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE,T_COMMENT,T_DOC_COMMENT], true)) $next++;
        if (($tokens[$next] ?? null) === '(') {
            retiredCheck(in_array(strtolower($token[1]), ['http_response_code','fwrite'], true), 'only refusal output functions permitted');
        }
    }
}
// Every path is rejected by design; no authorized root or deletion path exists.
// Traversal, absolute, UNC, drive-relative, stream and link-like inputs never
// reach path resolution. These tests do not create/delete files or symlinks.
$attempts = [
    [], ['--force'], ['--execute','--root','../assets/uploads'],
    ['--root','C:/xampp/htdocs/Skilledworkers2/assets/uploads'],
    ['--root','C:/xampp/htdocs/Skilledworkers2/storage/private'],
    ['--root','/tmp/synthetic','--file','../../private/id.pdf'],
    ['--root','C:\\synthetic','--file','..\\uploads\\id.pdf'],
    ['--root','\\\\server\\share'], ['--root','C:relative'],
    ['--root','/synthetic/link-to-outside'], ['--file','fixture.txt:stream'],
    ['--root','/synthetic','--file','/unrelated/test-artifact.png'],
];
foreach ($attempts as $arguments) {
    $process = proc_open(array_merge([PHP_BINARY,$script],$arguments), [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, __DIR__);
    retiredCheck(is_resource($process), 'start inspected refusal stub');
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    retiredCheck(proc_close($process) === 2, 'all invocation variants refused');
    retiredCheck($out === '' && $err === "Legacy cleanup is retired. No database or filesystem changes were performed.\n", 'fixed refusal output');
}
echo "PASS: {$checks} retired-cleanup checks; no destructive path executed.\n";
