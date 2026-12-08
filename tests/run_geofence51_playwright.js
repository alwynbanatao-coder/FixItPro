const path=require('path');
const {prepareArtifacts,runGuardedBrowser}=require('./support/playwright_launcher');
if(process.env.DB_NAME!=="fixitpro_geofence51_test")throw Error("Exact isolated database required");
const cli=process.env.PLAYWRIGHT41_CLI,dir=process.env.GEOFENCE51_PRIVATE_DIR,root=path.resolve(__dirname,'..');
if(!cli||!dir)throw Error("CLI and private fixture directory required");
const artifact=path.join(root,'output','playwright',"geofence51",'run-'+Date.now());
const makeCode=()=> 'async(page)=>('+require('./geofence51_playwright.js').toString()+')(page,'+JSON.stringify({artifact})+')';
const artifactFiles=prepareArtifacts(artifact,makeCode);
runGuardedBrowser({
  root,scriptDir:__dirname,cli,artifact,...artifactFiles,
  session: "geofence51",
  port: 8051,
  bootstrap: "geofence51_bootstrap.php",
  router: "geofence51_router.php",
  readinessPath: "/__geofence51/fixture"
})
 .catch(()=>{console.error("Isolated browser run failed.");process.exitCode=1;});
