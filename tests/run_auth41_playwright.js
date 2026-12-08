const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_auth41_test")throw Error("Isolated authentication database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.AUTH41_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("Installed CLI and private fixture directory required");
const artifact=path.join(path.dirname(dir),'output','playwright',"task41",'run-'+Date.now());
const syntheticDocument=path.join(artifact,'synthetic-document.png');
const makeCode=()=> 'async(page)=>('+require('./auth41_playwright.js').toString()+')(page,'+JSON.stringify({artifact,syntheticDocument,stage:process.argv[2]||'full'})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode,{codeFirst:true,files:[{name:'synthetic-document.png',contents:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII=','base64')}]});
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "auth41",
  port: 8041,
  bootstrap: "auth41_bootstrap.php",
  router: "auth41_router.php",
  readinessPath: "/__task41/fixture",
  requireTag: true,
  captureCliFailure: true,
  cliFailureMessage: "Browser command failed",
  missingResult: {"success":false,"error":"CLI execution failed"},
  serverFailureMessage: "Guarded auth server unavailable"
})
 .catch(()=>{console.error("Isolated Playwright authentication test could not start or complete.");process.exitCode=1;});
