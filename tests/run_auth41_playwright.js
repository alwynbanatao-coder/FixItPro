const fs=require('fs'),path=require('path'),net=require('net'),{spawn,execFileSync}=require('child_process');
if(process.env.DB_NAME!=='fixitpro_auth41_test')throw Error('Isolated authentication database required');
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.AUTH41_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error('Installed CLI and private fixture directory required');
const artifact=path.join(path.dirname(dir),'output','playwright','task41','run-'+Date.now());fs.mkdirSync(artifact,{recursive:true});
const syntheticDocument=path.join(artifact,'synthetic-document.png');fs.writeFileSync(syntheticDocument,Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII=','base64'));
const codeFile=path.join(artifact,'run-code.js');fs.writeFileSync(codeFile,'async(page)=>('+require('./auth41_playwright.js').toString()+')(page,'+JSON.stringify({artifact,syntheticDocument,stage:process.argv[2]||'full'})+')');
const config=path.join(artifact,'cli.config.json');fs.writeFileSync(config,JSON.stringify({browser:{browserName:'chromium',launchOptions:{channel:'msedge',headless:true},contextOptions:{viewport:{width:1280,height:960}}}}));
const call=(args)=>execFileSync(process.execPath,[cli,'-s=auth41',...args],{cwd:artifact,encoding:'utf8',timeout:600000,maxBuffer:2000000});
(async()=>{
 const probe=net.createServer();await new Promise((r,j)=>{probe.once('error',j);probe.listen(8041,'127.0.0.1',r);});await new Promise(r=>probe.close(r));
 const server=spawn('C:/xampp/php/php.exe',['-d','auto_prepend_file='+path.join(__dirname,'auth41_bootstrap.php'),'-S','127.0.0.1:8041','-t',path.dirname(root),path.join(__dirname,'auth41_router.php')],{stdio:'ignore',windowsHide:true});
 try {
  let ready=false;for(let i=0;i<80;i++){try{const r=await fetch('http://127.0.0.1:8041/__task41/fixture');if(r.ok&&(await r.json()).tag){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,100));}
  if(!ready)throw Error('Guarded auth server unavailable');
  call(['open','about:blank','--config',config]);call(['snapshot']);let output;
  try{output=call(['run-code','--filename',codeFile]);}catch(e){output=String(e.stdout||'Browser command failed');}
  // Code contains no credentials. Runtime secrets remain private to test transport/browser.
  fs.writeFileSync(path.join(artifact,'cli-result.txt'),output);
  const line=output.match(/### Result\s*\n([^\n]+)/)?.[1],data=line?JSON.parse(line):{success:false,error:'CLI execution failed'};
  console.log(JSON.stringify(data));console.log('Evidence: '+artifact);if(!data.success)process.exitCode=1;
 }finally{try{call(['close']);}catch{}server.kill();}
})().catch(()=>{console.error('Isolated Playwright authentication test could not start or complete.');process.exitCode=1;});
