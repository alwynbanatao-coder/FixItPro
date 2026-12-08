const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_explanation55_test")throw Error("Exact isolated database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.EXPLANATION55_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("CLI and private fixture directory required");
const artifact=path.join(root,'output','playwright',"explanation55",'run-'+Date.now());
const makeCode=()=> 'async(page)=>('+require('./explanation55_playwright.js').toString()+')(page,'+JSON.stringify({artifact,review:process.argv[2]==='review',contextOnly:process.argv[2]==='contexts'})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode);
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "explanation55",
  port: 8055,
  bootstrap: "explanation55_bootstrap.php",
  router: "explanation55_router.php",
  readinessPath: "/__explanation55/fixture"
})
 .catch(()=>{console.error("Isolated browser run failed.");process.exitCode=1;});
