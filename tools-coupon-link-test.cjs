const {chromium}=require('playwright');
(async()=>{const b=await chromium.launch();
for(const f of ['releases/2026-12-08-colour-mix','releases/2026-12-08-coupon-link']){
const c=await b.newContext({permissions:['clipboard-read','clipboard-write']});const p=await c.newPage();
const errs=[];p.on('pageerror',e=>errs.push(e.message));
await p.goto('file://'+process.cwd()+'/'+f+'/calc-coupon-book.html?bindstyle=wraparound&sides=single&perf=1');
await p.waitForTimeout(2500);
const btn=p.getByText('Save configuration').first();
let url='(no button)';if(await btn.count()){await btn.click();await p.waitForTimeout(500);url=await p.evaluate(()=>navigator.clipboard.readText());}
// reopen the copied link and see what it shows
let reopened='';if(url.startsWith('file')||url.startsWith('http')){const q=await c.newPage();await q.goto(url);await q.waitForTimeout(2500);const t=await q.innerText('body');await q.getByText('Save configuration').first().click();await q.waitForTimeout(400);reopened=(await q.evaluate(()=>navigator.clipboard.readText())).match(/bindstyle=\w+|sides=\w+|perf=\d|q=[\d.]+/g)+'';}
console.log(f,'\n link:',url.split('?')[1],'\n reopened shows:',reopened,'errors:',errs.length);await c.close();}
await b.close();})();
