
const fs=require('node:fs'),assert=require('node:assert/strict'),path=require('node:path');
let chromium;try { ({chromium}=require('../AppData/CloudAutomation/node_modules/playwright')); } catch { ({chromium}=require('../AppData/Automation/node_modules/playwright')); }
const root=path.resolve(__dirname,'../WebApp');
const original=JSON.parse(require('node:child_process').execFileSync('php',['-r',"ob_start(); require 'tests/qubox_dashboard_test.php'; ob_end_clean(); echo json_encode($result);"],{cwd:path.resolve(__dirname,'..'),encoding:'utf8'}));original.storeImportedAt=original.importedAt;
let dataset=structuredClone(original), requests=0, failure=false;
const user={id:1,displayName:'Enoc Perez',role:'admin',permissions:{}};
(async()=>{
 const browser=await chromium.launch({headless:true});const page=await browser.newPage({viewport:{width:1600,height:1100},acceptDownloads:true});
 const errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',async route=>{
  const url=new URL(route.request().url()),p=url.pathname;
  if(p==='/')return route.fulfill({contentType:'text/html',body:'<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"><div id="app"></div><script src="/assets/qubox-dashboard.js"></script><script src="/assets/app.js"></script>'});
  if(p==='/api/auth.php')return route.fulfill({json:{ok:true,user,needsSetup:false}});
  if(p==='/api/qubox.php'){requests++;return route.fulfill({status:failure?500:200,json:failure?{ok:false,error:'Fixture connection failure'}:{ok:true,dashboard:dataset}});}
  if(p.startsWith('/api/'))return route.fulfill({json:{ok:true,report:null,uploads:[],health:null}});
  const local=path.join(root,p);if(local.startsWith(root)&&fs.existsSync(local))return route.fulfill({body:fs.readFileSync(local),contentType:p.endsWith('.js')?'application/javascript':p.endsWith('.css')?'text/css':'image/png'});
  return route.fulfill({status:404,body:'Not found'});
 });
 await page.clock.install();
 await page.goto('http://qubox.test/');await page.locator('#quboxDashboardNavBtn').click();await page.locator('#qbResultCount').filter({hasText:'6 matching'}).waitFor();
 assert.match(await page.locator('#qbDataNote').innerText(),/EST/);
 assert.equal(await page.locator('#qbDetailsBody tr').count(),6);
 const link=page.locator('#qbDetailsBody a[href$="/2406/terminals"]');assert.equal(await link.getAttribute('target'),'_blank');assert.equal(await link.getAttribute('rel'),'noopener noreferrer');
 await page.screenshot({path:path.join(__dirname,'../.tmp/qubox-dashboard-desktop.png'),fullPage:true});
 await page.selectOption('#qbStatus','Not Operational');assert.match(await page.locator('#qbResultCount').innerText(),/^4 /);
 await page.selectOption('#qbBrand',"Auntie Anne's");assert.match(await page.locator('#qbResultCount').innerText(),/^1 /);
 await page.locator('#qbClear').click();await page.locator('[data-qb-summary-brand="Cinnabon"][data-qb-summary-status="Live"]').first().click();assert.match(await page.locator('#qbResultCount').innerText(),/^1 /);assert.equal(await page.locator('#qbBrand').inputValue(),'Cinnabon');
 await page.locator('#qbClear').click();await page.locator('#qbSearch').fill('100325');assert.match(await page.locator('#qbResultCount').innerText(),/^1 /);
 let promise=page.waitForEvent('download');await page.locator('#qbExport').click();let download=await promise;let csv=fs.readFileSync(await download.path(),'utf8');assert.match(csv,/configuration\/stores\/2406\/terminals/);assert.equal(csv.trim().split('\r\n').length,2);
 await page.locator('#qbClear').click();
 await page.locator('[data-qb-sort="storeNumber"]').click();assert.equal(await page.locator('[data-qb-sort-heading="storeNumber"]').getAttribute('aria-sort'),'ascending');
 const base=dataset.rows[0];dataset.rows.push(...Array.from({length:55},(_,i)=>({...base,key:'extra-'+i,storeNumber:'Extra-'+i,storeName:'Fixture '+i})));
 await page.locator('#qbRefresh').click();await page.locator('#qbResultCount').filter({hasText:'61 matching'}).waitFor();assert.equal(await page.locator('#qbDetailsBody tr').count(),50);await page.locator('#qbNext').click();assert.equal(await page.locator('#qbDetailsBody tr').count(),11);
 promise=page.waitForEvent('download');await page.locator('#qbExport').click();download=await promise;csv=fs.readFileSync(await download.path(),'utf8');assert.equal(csv.trim().split('\r\n').length,62);
 failure=true;await page.locator('#qbRefresh').click();await page.locator('#qbMessage').filter({hasText:'Refresh failed'}).waitFor();assert.match(await page.locator('#qbMessage').innerText(),/Displaying the previous data/);assert.match(await page.locator('#qbResultCount').innerText(),/^61 /);
 failure=false;dataset=structuredClone(original);dataset.rows[0].storeName='<img src=x onerror=alert(1)> =2+2';
 await page.locator('#qbRefresh').click();await page.locator('#qbResultCount').filter({hasText:'6 matching'}).waitFor();assert.equal(await page.locator('#qbDetailsBody img').count(),0);
 dataset.rows[0].storeName='=2+2';await page.locator('#qbRefresh').click();await page.waitForFunction(()=>!document.getElementById('qbRefresh').disabled);
 promise=page.waitForEvent('download');await page.locator('#qbExport').click();download=await promise;csv=fs.readFileSync(await download.path(),'utf8');assert.match(csv,/'=2\+2/);
 const before=requests;const refreshed=page.waitForResponse(r=>r.url().endsWith('/api/qubox.php'));await page.clock.fastForward(60001);await refreshed;await page.waitForFunction(()=>!document.getElementById('qbRefresh').disabled);assert.ok(requests>before,'Automatic refresh must fetch new saved data.');
 await page.locator('#qbAuto').uncheck();assert.equal(await page.evaluate(()=>qbState.timer),null);
 await page.setViewportSize({width:390,height:844});await page.screenshot({path:path.join(__dirname,'../.tmp/qubox-dashboard-mobile.png'),fullPage:true});
 assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'Mobile layout must contain horizontal scrolling within tables.');
 await page.locator('#dashboardNavBtn').click();assert.equal(await page.evaluate(()=>qbState.timer),null);
 assert.deepEqual(errors,[]);
 console.log('Browser checks passed: navigation, counts, filters, verified links, Eastern dates, sort, pagination, complete CSV export, XSS/formula protection, failure retention, automatic refresh, timer cleanup, mobile containment.');
 await browser.close();
})().catch(e=>{console.error(e);process.exit(1);});
