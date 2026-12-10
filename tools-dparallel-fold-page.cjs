const {chromium}=require('playwright');const path=require('path');const fs=require('fs');
(async()=>{const [file,out]=process.argv.slice(2);const b=await chromium.launch();const c=await b.newContext({viewport:{width:1300,height:900},acceptDownloads:true});const p=await c.newPage();
const errs=[];p.on('pageerror',e=>errs.push(e.message));p.on('dialog',d=>{console.log('DIALOG',d.message().slice(0,90));d.dismiss();});
await p.goto('file://'+path.resolve(file));await p.waitForTimeout(2500);
// choose double parallel
const ok=await p.evaluate(()=>{for(const s of document.querySelectorAll('select')){const o=[...s.options].find(o=>/Double Parallel/.test(o.text));if(o){const set=Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype,'value').set;set.call(s,o.value);s.dispatchEvent(new Event('change',{bubbles:true}));return true;}}return false;});
console.log('fold selected',ok);await p.waitForTimeout(800);
// make a 2-page png upload: front image
const png=await p.evaluate(()=>{const c=document.createElement('canvas');c.width=1650;c.height=1275;const g=c.getContext('2d');const cols=['#fca5a5','#fde68a','#86efac','#93c5fd'];for(let i=0;i<4;i++){g.fillStyle=cols[i];g.fillRect(i*412.5,0,412.5,1275);g.fillStyle='#000';g.font='bold 160px sans-serif';g.fillText('F'+(i+1),i*412.5+100,700);}return c.toDataURL('image/png').split(',')[1];});
fs.writeFileSync(out+'-art.png',Buffer.from(png,'base64'));
const inputs=await p.$$('input[type=file]');console.log('file inputs',inputs.length);
await inputs[0].setInputFiles(out+'-art.png');await p.waitForTimeout(4000);
const btns=await p.$$eval('button',bs=>bs.map(b=>b.textContent.trim()).filter(t=>/3D|Preview|Fold/i.test(t)).slice(0,10));console.log('buttons',btns);

console.log('art uploaded?', await p.evaluate(()=>!!document.querySelector('img[src^="data:"]')));
await p.evaluate(()=>{const b=[...document.querySelectorAll('button')].filter(b=>/Preview Folds/.test(b.textContent));b[b.length-1].click();});await p.waitForTimeout(1500);
const sh=p.getByText('Share / Download HTML');console.log('share buttons',await sh.count());
if(await sh.count()){const [dl]=await Promise.all([p.waitForEvent('download',{timeout:8000}).catch(()=>null),sh.first().click()]);
 if(dl){const f=out+'-dl.html';await dl.saveAs(f);console.log('downloaded',fs.statSync(f).size,'bytes');
  const q=await c.newPage();const e2=[];q.on('pageerror',e=>e2.push(e.message));await q.goto('file://'+f);await q.waitForTimeout(1500);
  const vb=await q.$$eval('#viewControls button',bs=>bs.map(b=>b.textContent));console.log('dl views',vb);
  for(let i=0;i<vb.length;i++){await q.click('#viewControls button:nth-child('+(i+1)+')');await q.waitForTimeout(1700);await q.screenshot({path:out+'-dlv'+i+'.png'});}
  console.log('dl errors',e2.slice(0,3));}}
await p.screenshot({path:out+'-modal.png'});
console.log('errors',errs.slice(0,3));await b.close();})();
