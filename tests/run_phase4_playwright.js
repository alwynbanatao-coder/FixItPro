const fs=require('fs'),path=require('path'),net=require('net'),{spawn,execFileSync}=require('child_process');
if(process.env.DB_NAME!=='fixitpro_phase4_integration_test')throw Error('Exact isolated profile database required');
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.PHASE4_PRIVATE_DIR,root=path.resolve(__dirname,'..');if(!cli||!dir)throw Error('Installed CLI and private fixture directory required');
const artifact=path.join(path.dirname(dir),'output','playwright','phase4','run-'+Date.now());fs.mkdirSync(artifact,{recursive:true});
const config=path.join(artifact,'cli.config.json');fs.writeFileSync(config,JSON.stringify({browser:{browserName:'chromium',launchOptions:{channel:'msedge',headless:true},contextOptions:{viewport:{width:1280,height:960}}}}));
const code=path.join(artifact,'run-code.js');fs.writeFileSync(code,'async(page)=>('+require('./phase4_playwright.js').toString()+')(page,'+JSON.stringify({artifact,stage:process.argv[2]||'full',png:path.join(dir,'synthetic.png'),pdf:path.join(dir,'synthetic.pdf'),invalid:path.join(dir,'invalid.txt')})+')');
const call=args=>execFileSync(process.execPath,[cli,'-s=phase4',...args],{cwd:artifact,encoding:'utf8',timeout:600000,maxBuffer:2000000});
(async()=>{
 const probe=net.createServer();await new Promise((r,j)=>{probe.once('error',j);probe.listen(8046,'127.0.0.1',r);});await new Promise(r=>probe.close(r));
 const server=spawn('C:/xampp/php/php.exe',['-d','auto_prepend_file='+path.join(__dirname,'phase4_bootstrap.php'),'-S','127.0.0.1:8046','-t',path.dirname(root),path.join(__dirname,'phase4_router.php')],{stdio:'ignore',windowsHide:true});
 try{
  let ready=false;for(let i=0;i<80;i++){try{const r=await fetch('http://127.0.0.1:8046/__phase4/fixture');if(r.ok&&(await r.json()).tag){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,100));}if(!ready)throw Error('Test server unavailable');
  call(['open','about:blank','--config',config]);call(['snapshot']);let output;try{output=call(['run-code','--filename',code]);}catch(e){output=String(e.stdout||'CLI execution failed');}fs.writeFileSync(path.join(artifact,'cli-result.txt'),output);
  const line=output.match(/### Result\s*\n([^\n]+)/)?.[1],result=line?JSON.parse(line):{success:false,error:'CLI execution failed'};console.log(JSON.stringify(result));console.log('Evidence: '+artifact);if(!result.success)process.exitCode=1;
 }finally{try{call(['close']);}catch{}server.kill();}
})().catch(()=>{console.error('Isolated profile browser verification could not complete.');process.exitCode=1;});
