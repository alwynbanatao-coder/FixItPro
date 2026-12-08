const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_phase5_final_run_test")throw Error("Exact isolated database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.PHASE5_FINAL_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("CLI and private fixture directory required");
const artifact=path.join(root,'output','playwright',"phase5_final",'run-'+Date.now());
const makeCode=()=> 'async(page)=>('+require('./phase5_final_playwright.js').toString()+')(page,'+JSON.stringify({artifact,review:process.argv[2]==='review',contextOnly:process.argv[2]==='contexts'})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode);
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "phase5_final",
  port: 8056,
  bootstrap: "phase5_final_bootstrap.php",
  router: "phase5_final_router.php",
  readinessPath: "/__phase5_final/fixture"
})
 .catch(()=>{console.error("Isolated browser run failed.");process.exitCode=1;});
