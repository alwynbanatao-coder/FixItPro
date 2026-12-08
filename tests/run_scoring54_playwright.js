const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_scoring54_test")throw Error("Exact isolated database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.SCORING54_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("CLI and private fixture directory required");
const artifact=path.join(root,'output','playwright',"scoring54",'run-'+Date.now());
const makeCode=()=> 'async(page)=>('+require('./scoring54_playwright.js').toString()+')(page,'+JSON.stringify({artifact,review:process.argv[2]==='review'})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode);
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "scoring54",
  port: 8054,
  bootstrap: "scoring54_bootstrap.php",
  router: "scoring54_router.php",
  readinessPath: "/__scoring54/fixture"
})
 .catch(()=>{console.error("Isolated browser run failed.");process.exitCode=1;});
