const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_eligibility53_test")throw Error("Exact isolated database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.ELIGIBILITY53_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("CLI and private fixture directory required");
const artifact=path.join(root,'output','playwright',"eligibility53",'run-'+Date.now());
const makeCode=()=> 'async(page)=>('+require('./eligibility53_playwright.js').toString()+')(page,'+JSON.stringify({artifact,review:process.argv[2]==='review'})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode);
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "eligibility53",
  port: 8053,
  bootstrap: "eligibility53_bootstrap.php",
  router: "eligibility53_router.php",
  readinessPath: "/__eligibility53/fixture"
})
 .catch(()=>{console.error("Isolated browser run failed.");process.exitCode=1;});
