const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_phase4_integration_test")throw Error("Exact isolated profile database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.PHASE4_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("Installed CLI and private fixture directory required");
const artifact=path.join(path.dirname(dir),'output','playwright',"phase4",'run-'+Date.now());
const makeCode=()=> 'async(page)=>('+require('./phase4_playwright.js').toString()+')(page,'+JSON.stringify({artifact,stage:process.argv[2]||'full',png:path.join(dir,'synthetic.png'),pdf:path.join(dir,'synthetic.pdf'),invalid:path.join(dir,'invalid.txt')})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode);
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "phase4",
  port: 8046,
  bootstrap: "phase4_bootstrap.php",
  router: "phase4_router.php",
  readinessPath: "/__phase4/fixture",
  requireTag: true,
  captureCliFailure: true,
  cliFailureMessage: "CLI execution failed",
  missingResult: {"success":false,"error":"CLI execution failed"}
})
 .catch(()=>{console.error("Isolated profile browser verification could not complete.");process.exitCode=1;});
