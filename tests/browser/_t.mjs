import { chromium } from '@playwright/test';
const b=await chromium.launch({channel:'msedge'});const c=await b.newContext({viewport:{width:320,height:640},serviceWorkers:'block',reducedMotion:'reduce'});
await c.addInitScript(()=>localStorage.setItem('cga.deviceMode','phone'));const p=await c.newPage();p.setDefaultTimeout(80000);
await p.goto('http://127.0.0.1:5199'+process.argv[2],{waitUntil:'commit'});await p.waitForSelector('#fs-next');await p.waitForTimeout(3000);if(await p.locator('.fs-tap').count()){await p.keyboard.press('Enter');await p.waitForTimeout(1500)}
console.log(await p.evaluate(()=>{const s=document.querySelector('.fs-stage');return s.outerHTML.slice(0,3500)+'\n'+s.scrollHeight+' '+s.clientHeight}));
await b.close();
