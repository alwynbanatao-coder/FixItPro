const fs=require('fs'),path=require('path'),net=require('net'),{spawn,execFileSync}=require('child_process');
if(process.env.DB_NAME!=='fixitpro_discovery52_test')throw Error('Exact isolated database required');
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.DISCOVERY52_PRIVATE_DIR,root=path.resolve(__dirname,'..');if(!cli||!dir)throw Error('CLI and private fixture directory required');
const artifact=path.join(root,'output','playwright','discovery52','run-'+Date.now());fs.mkdirSync(artifact,{recursive:true});
const config=path.join(artifact,'cli.config.json');fs.writeFileSync(config,JSON.stringify({browser:{browserName:'chromium',launchOptions:{channel:'msedge',headless:true},contextOptions:{viewport:{width:1280,height:960}}}}));
const code=path.join(artifact,'run-code.js');fs.writeFileSync(code,'async(page)=>('+require('./discovery52_playwright.js').toString()+')(page,'+JSON.stringify({artifact,review:process.argv[2]==='review'})+')');
const call=args=>execFileSync(process.execPath,[cli,'-s=discovery52',...args],{cwd:artifact,encoding:'utf8',timeout:600000,maxBuffer:2000000});
(async()=>{const probe=net.createServer();await new Promise((r,j)=>{probe.once('error',j);probe.listen(8052,'127.0.0.1',r);});await new Promise(r=>probe.close(r));
 const server=spawn('C:/xampp/php/php.exe',['-d','auto_prepend_file='+path.join(__dirname,'discovery52_bootstrap.php'),'-S','127.0.0.1:8052','-t',path.dirname(root),path.join(__dirname,'discovery52_router.php')],{stdio:'ignore',windowsHide:true});
 try{let ready=false;for(let i=0;i<80;i++){try{const r=await fetch('http://127.0.0.1:8052/__discovery52/fixture');if(r.ok){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,100));}if(!ready)throw Error('Test server unavailable');
 call(['open','about:blank','--config',config]);call(['snapshot']);const output=call(['run-code','--filename',code]);fs.writeFileSync(path.join(artifact,'cli-result.txt'),output);const line=output.match(/### Result\s*\n([^\n]+)/)?.[1];const result=line?JSON.parse(line):{success:false};console.log(JSON.stringify(result));console.log('Evidence: '+artifact);if(!result.success)process.exitCode=1;
 }finally{try{call(['close']);}catch{}server.kill();}
})().catch(()=>{console.error('Isolated browser run failed.');process.exitCode=1;});
