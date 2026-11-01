// CLI launcher: reuse the installed skill CLI and the guarded PHP fixture bridge.
const fs=require('fs'),path=require('path'),{execFileSync}=require('child_process');
if(process.env.DB_NAME!=='fixitpro_lifecycle37_test')throw Error('Task 3.7 isolated database required');
const fixtureFile=process.env.LIFECYCLE37_FIXTURE_FILE,cli=process.env.PLAYWRIGHT37_CLI;
if(!fixtureFile||!cli)throw Error('Set private fixture file and installed Playwright CLI path');
const fixture=JSON.parse(fs.readFileSync(fixtureFile,'utf8'));
const stage=process.argv[2]||'booking';const artifact=path.join(path.dirname(fixtureFile),'output','playwright','task37',stage+'-'+Date.now());
fs.mkdirSync(artifact,{recursive:true});
const proofFile=path.join(artifact,'synthetic.png');fs.writeFileSync(proofFile,Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII=','base64'));
const state=JSON.parse(execFileSync('C:/xampp/php/php.exe',[path.join(__dirname,'lifecycle37_fixture.php'),'state'],{encoding:'utf8'}));
const cfg={...fixture,stage,artifact,proofFile,booking:state.bookings[0]?.id,proposalDate:new Date(new Date(fixture.date+'T00:00:00Z').getTime()+9*86400000).toISOString().slice(0,10),requireTerms:process.env.LIFECYCLE37_REQUIRE_TERMS==='1'};
const code='async (page) => { return await ('+require('./lifecycle37_playwright.js').toString()+')(page,'+JSON.stringify(cfg)+'); }';
const codeFile=path.join(artifact,'run-code.js');fs.writeFileSync(codeFile,code);
let output;
try { output=execFileSync(process.execPath,[cli,'-s=lifecycle37','run-code','--filename',codeFile],{encoding:'utf8',timeout:600000,maxBuffer:2000000,cwd:artifact}); }
catch(error) { output=String(error.stdout||error.message);process.exitCode=1; }
fs.writeFileSync(path.join(artifact,'cli-result.txt'),output);
const result=output.match(/### Result\s*\n([^\n]+)/)?.[1];
const data=result?JSON.parse(result):null;
console.log(data?JSON.stringify({...data,failedRequests:data.failed?.length,observations:data.observed?.length,failed:undefined,observed:undefined}):output.slice(0,1800));console.log('Evidence: '+artifact);
if(/### Error|Error:|TimeoutError/.test(output)||data?.error||data?.errors?.length)process.exitCode=1;
