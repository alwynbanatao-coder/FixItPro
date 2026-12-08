const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_profile42_test")throw Error("Exact isolated profile database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.AUTH42_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("Installed CLI and private fixture directory required");
const artifact=path.join(path.dirname(dir),'output','playwright',"task42",'run-'+Date.now());
const makeCode=()=> 'async(page)=>('+require('./profile42_playwright.js').toString()+')(page,'+JSON.stringify({artifact,png:path.join(dir,'synthetic.png'),pdf:path.join(dir,'synthetic.pdf'),invalid:path.join(dir,'invalid.txt')})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode);
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "profile42",
  port: 8042,
  bootstrap: "profile42_bootstrap.php",
  router: "profile42_router.php",
  readinessPath: "/__task42/fixture",
  requireTag: true,
  captureCliFailure: true,
  cliFailureMessage: "CLI execution failed",
  missingResult: {"success":false,"error":"CLI execution failed"}
})
 .catch(()=>{console.error("Isolated profile browser verification could not complete.");process.exitCode=1;});
