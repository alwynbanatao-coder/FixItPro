'use strict';
// No browser, server, database, fixtures or artifact writes: all launcher I/O is intercepted.
const fs=require('fs'),path=require('path'),vm=require('vm'),assert=require('assert/strict');
const suites=[
 ['auth41','fixitpro_auth41_test','AUTH41_PRIVATE_DIR',8041],
 ['profile42','fixitpro_profile42_test','AUTH42_PRIVATE_DIR',8042],
 ['phase4','fixitpro_phase4_integration_test','PHASE4_PRIVATE_DIR',8046],
 ...[['geofence51',8051],['discovery52',8052],['eligibility53',8053],['scoring54',8054],['explanation55',8055],['phase5_final',8056]].map(([id,port])=>[id,id==='phase5_final'?'fixitpro_phase5_final_run_test':'fixitpro_'+id+'_test',id.toUpperCase()+'_PRIVATE_DIR',port])
];
const cases=['success','review','contexts','custom-stage','wrong-db','missing-db','missing-cli','missing-private','port-conflict','spawn-error','readiness-later','tag-later','readiness-timeout','fetch-error','open-error','snapshot-error','cli-error-stdout','cli-error-empty','missing-result','invalid-json','failed-result','close-error','kill-error','artifact-error','fixture-module-error'];
const baseline=process.env.LAUNCHER558_BASELINE_DIR;
let checks=0,comparisons=0;
async function execute(source,filename,suite,scenario){
 const [id,db,privateKey,port]=suite,trace=[],env={DB_NAME:db,PLAYWRIGHT41_CLI:'C:/synthetic/playwright-cli.js',[privateKey]:'C:/synthetic/private'};
 if(scenario==='wrong-db')env.DB_NAME='skilledworkers';if(scenario==='missing-db')delete env.DB_NAME;
 if(scenario==='missing-cli')delete env.PLAYWRIGHT41_CLI;if(scenario==='missing-private')delete env[privateKey];
 const host={env,execPath:process.execPath,argv:[process.execPath,filename,...(['review','contexts','custom-stage'].includes(scenario)?[scenario]:[])]};
 let fetches=0,errorHandler,serverStarted=false;
 const fileSystem={
  mkdirSync:(...args)=>trace.push(['mkdir',...args]),
  writeFileSync:(file,data)=>{trace.push(['write',file,Buffer.isBuffer(data)?{hex:data.toString('hex')}:data]);if(scenario==='artifact-error'&&file.endsWith('cli.config.json'))throw Error('synthetic artifact failure');}
 };
 const sockets={createServer(){trace.push(['probe']);return{
  once(event,handler){errorHandler=handler;},
  listen(...args){trace.push(['listen',args[0],args[1]]);if(scenario==='port-conflict')queueMicrotask(()=>errorHandler(Error('synthetic conflict')));else args[2]();},
  close(callback){trace.push(['probe-close']);callback();}
 };}};
 const childProcess={
  spawn(...args){trace.push(['spawn',...args]);if(scenario==='spawn-error')throw Error('synthetic spawn failure');serverStarted=true;return{kill(){trace.push(['kill']);if(scenario==='kill-error')throw Error('synthetic kill failure');}};},
  execFileSync(executable,args,options){
   trace.push(['cli',executable,args,options]);const command=args[2];
   if((scenario==='open-error'&&command==='open')||(scenario==='snapshot-error'&&command==='snapshot')||(scenario==='close-error'&&command==='close'))throw Error('synthetic CLI lifecycle error');
   if(command!=='run-code')return '';
   if(scenario.startsWith('cli-error-')){const error=Error('synthetic CLI error');if(scenario.endsWith('stdout'))error.stdout='synthetic failure output';throw error;}
   if(scenario==='missing-result')return 'synthetic output without result';
   if(scenario==='invalid-json')return '### Result\ninvalid-json\n';
   return '### Result\n'+JSON.stringify({success:scenario!=='failed-result',checks:7})+'\n';
  }
 };
 const globals={process:host,Buffer,Date:{now:()=>1790000000000},console:{log:v=>trace.push(['stdout',v]),error:v=>trace.push(['stderr',v])},
  setTimeout:(callback,ms)=>{trace.push(['delay',ms]);queueMicrotask(callback);},
  fetch:async url=>{fetches++;trace.push(['fetch',url]);if(scenario==='fetch-error'&&fetches===1)throw Error('synthetic fetch error');return{ok:scenario!=='readiness-timeout'&&!(scenario==='readiness-later'&&fetches===1),json:async()=>{trace.push(['json']);return scenario==='tag-later'&&fetches===1?{}:{tag:'synthetic'};}};}
 };
 const context=vm.createContext(globals),cache=new Map();
 const fixture=async function syntheticFixture(){return {success:true};};
 function load(moduleSource,moduleFile){
  const module={exports:{}};
  const requireFake=name=>{
   if(name==='fs')return fileSystem;if(name==='path')return path;if(name==='net')return sockets;if(name==='child_process')return childProcess;
   throw Error('Unexpected dependency in isolated launcher: '+name);
  };
  const fn=vm.runInContext('(function(require,module,exports,__filename,__dirname){'+moduleSource+'\n})',context,{filename:moduleFile});
  module.result=fn(requireFake,module,module.exports,moduleFile,path.dirname(moduleFile));return module;
 }
 // CommonJS exports and the last statement's async result are distinct.
 // Return evaluation completion just as node's top-level promise queue would run.
 let failure;
 try{
  const fakeModule={exports:{}};
  const requireTop=name=>{
   if(name==='fs')return fileSystem;if(name==='path')return path;if(name==='net')return sockets;if(name==='child_process')return childProcess;
   if(name==='./support/playwright_launcher'){
    if(!cache.has(name)){const p=path.join(__dirname,'support/playwright_launcher.js');const m=load(fs.readFileSync(p,'utf8'),p);cache.set(name,m.exports);}return cache.get(name);
   }
   if(name==='./'+id+'_playwright.js'){if(scenario==='fixture-module-error')throw Error('synthetic fixture import failure');return fixture;}
   throw Error('Unexpected top-level dependency: '+name);
  };
  context.require=requireTop;context.module=fakeModule;context.exports=fakeModule.exports;context.__dirname=path.dirname(filename);context.__filename=filename;
  await vm.runInContext(source,context,{filename});
 }catch(error){failure=error.message;}
 await new Promise(resolve=>setImmediate(resolve));
 return {trace:JSON.parse(JSON.stringify(trace)),exitCode:host.exitCode??0,failure,serverStarted,fetches};
}
(async()=>{
 for(const suite of suites){
  const [id,db,,port]=suite,filename=path.join(__dirname,'run_'+id+'_playwright.js');
  const source=fs.readFileSync(filename,'utf8');
  for(const scenario of cases){
   const result=await execute(source,filename,suite,scenario);
   const count=label=>result.trace.filter(e=>e[0]===label).length;
   if(['wrong-db','missing-db','missing-cli','missing-private'].includes(scenario)){
    assert.ok(result.failure,`${id}: missing/wrong guard must reject`);assert.equal(result.trace.length,0,`${id}: guard rejects before side effects`);checks+=2;
   }else{
    if(result.serverStarted){assert.equal(count('kill'),1,`${id}: server stopped exactly once`);checks++;}
    for(const e of result.trace){
     if(e[0]==='listen'){assert.equal(e[1],port);assert.equal(e[2],'127.0.0.1');checks+=2;}
     if(e[0]==='spawn'){assert.ok(e[2].includes('127.0.0.1:'+port));assert.ok(e[2].some(v=>v.includes('auto_prepend_file=')&&v.endsWith(id+'_bootstrap.php')));assert.equal(e[3].windowsHide,true);checks+=3;}
     if(e[0]==='cli'){assert.equal(e[2][1],'-s='+id);assert.equal(e[3].timeout,600000);assert.equal(e[3].maxBuffer,2000000);checks+=3;}
    }
    if(scenario==='success'){assert.equal(result.exitCode,0);assert.equal(result.failure,undefined);assert.ok(result.trace.some(e=>e[0]==='stdout'&&e[1].includes('"success":true')));checks+=3;}
    if(scenario==='readiness-timeout'){assert.equal(result.fetches,80);assert.equal(count('delay'),80);assert.equal(result.exitCode,1);checks+=3;}
   }
   if(baseline){
    const before=fs.readFileSync(path.join(baseline,path.basename(filename)),'utf8');
    const old=await execute(before,filename,suite,scenario);
    assert.deepEqual(result,old,`${id}: behavior changed in ${scenario}`);comparisons++;
   }
  }
 }
 console.log(`PASS: ${checks} database-free launcher contracts; ${comparisons} old/new behavior comparisons across nine launchers.`);
 if(!baseline)console.log('Historical equivalence comparison not run: LAUNCHER558_BASELINE_DIR was not supplied.');
})().catch(error=>{console.error(error.message);process.exitCode=1;});
