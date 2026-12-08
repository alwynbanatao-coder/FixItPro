const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_discovery52_test")throw Error("Exact isolated database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.DISCOVERY52_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("CLI and private fixture directory required");
const artifact=path.join(root,'output','playwright',"discovery52",'run-'+Date.now());
const makeCode=()=> 'async(page)=>('+require('./discovery52_playwright.js').toString()+')(page,'+JSON.stringify({artifact,review:process.argv[2]==='review'})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode);
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "discovery52",
  port: 8052,
  bootstrap: "discovery52_bootstrap.php",
  router: "discovery52_router.php",
  readinessPath: "/__discovery52/fixture"
})
 .catch(()=>{console.error("Isolated browser run failed.");process.exitCode=1;});
