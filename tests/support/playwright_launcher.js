'use strict';
// Infrastructure only. Suite wrappers retain their exact DB/private-directory
// preconditions; PHP bootstraps still validate connections and install test mail.
const fs = require('fs');
const path = require('path');
const net = require('net');
const {spawn, execFileSync} = require('child_process');

function prepareArtifacts(artifact, code, {files = [], codeFirst = false} = {}) {
  fs.mkdirSync(artifact, {recursive:true});
  for (const file of files) fs.writeFileSync(path.join(artifact, file.name), file.contents);
  const config = path.join(artifact, 'cli.config.json');
  const codeFile = path.join(artifact, 'run-code.js');
  const writeConfig = () => fs.writeFileSync(config, JSON.stringify({browser:{
    browserName:'chromium', launchOptions:{channel:'msedge',headless:true},
    contextOptions:{viewport:{width:1280,height:960}}
  }}));
  const writeCode = () => fs.writeFileSync(codeFile, typeof code==='function' ? code() : code);
  if (codeFirst) { writeCode(); writeConfig(); }
  else { writeConfig(); writeCode(); }
  return {config, codeFile};
}

async function runGuardedBrowser(options) {
  const {root, scriptDir, cli, artifact, session, port, bootstrap, router,
    readinessPath, requireTag = false, config, codeFile,
    serverFailureMessage = 'Test server unavailable', captureCliFailure = false,
    cliFailureMessage = 'CLI execution failed', missingResult = {success:false}} = options;
  const call = args => execFileSync(process.execPath, [cli, '-s='+session, ...args], {
    cwd:artifact, encoding:'utf8', timeout:600000, maxBuffer:2000000
  });
  const probe = net.createServer();
  await new Promise((resolve, reject) => { probe.once('error', reject); probe.listen(port, '127.0.0.1', resolve); });
  await new Promise(resolve => probe.close(resolve));
  const server = spawn('C:/xampp/php/php.exe', [
    '-d', 'auto_prepend_file='+path.join(scriptDir, bootstrap),
    '-S', '127.0.0.1:'+port, '-t', path.dirname(root), path.join(scriptDir, router)
  ], {stdio:'ignore', windowsHide:true});
  try {
    let ready = false;
    for (let i=0; i<80; i++) {
      try {
        const response = await fetch('http://127.0.0.1:'+port+readinessPath);
        if (response.ok && (!requireTag || (await response.json()).tag)) { ready=true; break; }
      } catch (_) {}
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    if (!ready) throw Error(serverFailureMessage);
    call(['open','about:blank','--config',config]);
    call(['snapshot']);
    let output;
    if (captureCliFailure) {
      try { output=call(['run-code','--filename',codeFile]); }
      catch (error) { output=String(error.stdout || cliFailureMessage); }
    } else output=call(['run-code','--filename',codeFile]);
    fs.writeFileSync(path.join(artifact, 'cli-result.txt'), output);
    const line=output.match(/### Result\s*\n([^\n]+)/)?.[1];
    const result=line ? JSON.parse(line) : missingResult;
    console.log(JSON.stringify(result));
    console.log('Evidence: '+artifact);
    if (!result.success) process.exitCode=1;
  } finally {
    try { call(['close']); } catch (_) {}
    server.kill();
  }
}

module.exports = {prepareArtifacts, runGuardedBrowser};
