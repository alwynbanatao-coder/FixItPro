// Render the real booking explanation without connecting to a server/database.
const fs=require('fs'),vm=require('vm'),assert=require('assert/strict');
const context=vm.createContext({window:{},console,AbortController,setTimeout,clearTimeout,document:{readyState:'loading',addEventListener(){},getElementById(){return null;}}});
vm.runInContext(fs.readFileSync(require('path').join(__dirname,'../assets/js/booking.js'),'utf8'),context);
const render=w=>{context.worker=w;return vm.runInContext('renderDssBreakdown(worker)',context);};
let checks=0;const check=(value,label)=>{assert.ok(value,label);checks++;};
const breakdown={match_pct:0,points:{rating:0,proximity:0,availability:0},weights:{rating:40,proximity:40,availability:20},rating_explanation:'No customer reviews yet.',distance_explanation:'No customer location selected.',availability_explanation:'No appointment selected.',score_explanation:'Values are rounded independently.'};
let html=render({id:7,score_breakdown:breakdown});
check(html.includes('Ranking score: 0 / 100'),'zero score preserved');check(html.includes('+0.0 points (40%)'),'zero contributions preserved');
check(html.includes('No customer reviews yet.'),'unrated explanation');check(html.includes('rounded independently'),'rounding explanation');
check(html.includes('role="region"')&&html.includes('tabindex="-1"')&&html.includes('aria-labelledby="dssTitle_7"'),'labelled focusable region');
check(html.includes('aria-label="Close ranking explanation"'),'close accessible name');
for(const key of ['rating_explanation','distance_explanation','availability_explanation','score_explanation']){const value='<img src=x onerror="window.syntheticXss=true">';const out=render({id:7,score_breakdown:{...breakdown,[key]:value}});check(!out.includes('<img')&&out.includes('&lt;img'),'escape '+key);}
html=render({id:7,score_breakdown:{points:{rating:'<script>bad</script>'}}});check(html.includes('Unavailable')&&!html.includes('<script>'),'invalid numeric data not invented');
html=render({id:7});check(html.includes('Explanation unavailable')&&html.includes('Ranking score: Unavailable'),'missing payload does not invent ranking');
console.log('All '+checks+' explanation rendering checks passed.');
