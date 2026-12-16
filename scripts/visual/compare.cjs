const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const root = path.resolve('.tools/visual7z');
const widths = [...new Set([360,390,430,768,1024,1280,1440,1600,1920,
  ...[480,481,616,799,1216,1280,1440,1680,1750,1900].flatMap(n=>[n-1,n,n+1])])];
const variants = ['reference','before','firebase','sql'];
const results = [];
async function main() {
  const browser = await chromium.launch({executablePath:process.env.CHROME_PATH, headless:true});
  try {
    const pages = await Promise.all(variants.map(async variant=>{
      const page = await browser.newPage({locale:'ru-RU',timezoneId:'Europe/Moscow',deviceScaleFactor:1});
      page.setDefaultTimeout(5000);
      page.on('pageerror', e=>console.error(variant, e.message));
      await page.clock.setFixedTime(new Date('2026-12-16T09:00:00Z'));
      await page.route('**/*',route=>{
        const url = new URL(route.request().url());
        if (url.origin!=='https://localhost') return route.abort();
        if (url.pathname==='/') return route.fulfill({contentType:'text/html',body:'<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><div id="root"></div><script src="/static/js/bundle.js"></script></html>'});
        if (['/leaf.svg','/api/v1/photo-files'].includes(url.pathname)) return route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 180"><rect width="120" height="180" fill="#e1ecdc"/><path d="M60 140V52" stroke="#396441" stroke-width="3"/><path d="M60 82Q6 82 14 46Q60 45 60 82M60 65Q56 24 96 24Q110 58 60 65M60 114Q60 72 105 82Q103 115 60 114" fill="#518257"/><path d="M31 130H89L81 161H39Z" fill="#b96349"/></svg>'});
        if (!/^\/static\/[\w./-]+$/.test(url.pathname)) return route.abort();
        return route.fulfill({path:path.join(root,variant,url.pathname)});
      });
      return page;
    }));
    async function compare(section,width,columns=4,action='') {
      const key=[section,width,columns,action].filter(Boolean).join('-');
      const shots = await Promise.all(pages.map(async (page,index)=>{
        const variant=variants[index];
        await page.setViewportSize({width,height:960});
        await page.goto('https://localhost/?section='+section+'&columns='+columns+(action==='long'?'&long':''));
        await page.locator(({plants:'.plantWrap',wishlist:'.wishlistCard',care:'.careRow',login:'.authForm',account:'.accountPanel'})[section]).first().waitFor();
        if (['sold','trash'].includes(action)) {
          await page.locator('.trashFilter button').click();
          await page.locator('.plantWrap--sold').first().waitFor();
          if (action==='trash') {
            await page.locator('.archiveTabs button').last().click();
            await page.locator('.plantWrap--trash').waitFor();
          }
        }
        if (action==='menu') await page.locator('.btnDotsMenu').first().click();
        if (action==='add') await page.getByRole('button',{name:/Добавить/}).first().click();
        if (action==='soil') await page.getByRole('button',{name:'Проверить грунт',exact:true}).first().click();
        if (['soil','add'].includes(action)) await page.locator('dialog[open]').waitFor();
        if (action==='notes') {
          if (variant === 'before') await page.getByText('Все заметки (4)',{exact:true}).click();
          else await page.locator('.notesMore summary').first().click();
          await page.getByText('Новый лист 4',{exact:true}).first().waitFor();
        }
        if (action==='long') await page.locator('.plantWrap').nth(3).evaluate(e=>e.scrollIntoView({block:'start'}));
        if (action==='off') await page.locator('.plantWrap').nth(5).evaluate(e=>e.scrollIntoView({block:'center'}));
        await page.mouse.move(0,0);
        await page.waitForFunction(()=>[...document.querySelectorAll('img.plantPhoto, img.careThumbnail, img.wishlistPhoto')].every(i=>{
          const rect=i.getBoundingClientRect();
          return !rect.width || rect.top>=innerHeight || rect.bottom<=0 || (i.complete && (i.naturalWidth || !i.closest('.plantWrap,.careRow')?.querySelector('.plantPhotoButton:enabled')));
        }));
        await page.evaluate(async()=>{
          await document.fonts.ready;
          await Promise.all([...document.images].filter(i=>i.src && i.getBoundingClientRect().bottom>0 && i.getBoundingClientRect().top<innerHeight).map(i=>i.decode()));
          await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
        });
        const metrics=await page.evaluate(()=>({
          overflow:document.documentElement.scrollWidth-innerWidth,
          font:[...document.fonts].some(f=>f.family.includes('Roboto Condensed')&&f.status==='loaded'),
          rects:[...document.querySelectorAll('.plantsToolbar,.plantWrap,.notesAdd,.plantCareRow,.plantPhoto,.careRow,.wateringForecast,.plantName')].map(e=>{
            const {x,y,width,height}=e.getBoundingClientRect();return [e.classList[0],x,y,width,height];
          })
        }));
        if (!action && section==='plants' && variant==='sql') assert.equal(await page.locator('.plantWrap').first().locator('.noteToggle').count(),0);
        if (action==='long' && variant==='sql') {
          const note=page.locator('.notesText').filter({hasText:'Проверка'}).first();
          assert(await note.evaluate(e=>e.scrollHeight>e.clientHeight));
          const toggle=page.locator('.noteToggle').first();
          await toggle.evaluate(b=>b.click());
          await page.getByText('Свернуть',{exact:true}).waitFor();
          assert(await note.evaluate(e=>e.clientHeight>100));
          await toggle.evaluate(b=>b.click());
          await page.getByText('Показать полностью',{exact:true}).first().waitFor();
        }
        const buffer=await page.screenshot({path:path.join(root,variant,key+'.png'),animations:'disabled'});
        return {buffer,metrics};
      }));
      const row={key,reference:shots[0].buffer.equals(shots[3].buffer),firebase:shots[2].buffer.equals(shots[3].buffer),
        geometry:JSON.stringify(shots[2].metrics.rects)===JSON.stringify(shots[3].metrics.rects),
        overflow:shots.map(s=>s.metrics.overflow),fonts:shots.map(s=>s.metrics.font)};
      results.push(row);
      fs.writeFileSync(path.join(root,'results.json'),JSON.stringify(results,null,2));
      if (!row.firebase || !row.reference || row.overflow.some(Boolean)) {
        fs.writeFileSync(path.join(root,key+'.json'),JSON.stringify(shots.map(s=>s.metrics)));
        console.log(key,row.reference,row.firebase,row.geometry,row.overflow);
      }
    }
    const quick=process.argv.includes('--quick');
    for (const width of quick?[1600]:widths) for(const columns of [4,8]) await compare('plants',width,columns);
    for(const width of quick?[1600]:[390,1600]) {
      for(const section of ['wishlist','care','login','account']) await compare(section,width);
      for(const action of ['long','menu','add','soil','sold','trash','off','notes']) await compare('plants',width,4,action);
    }
    if (!quick) for(const columns of [2,3,5]) await compare('plants',columns===5?1920:columns===3?1700:1280,columns);
    console.log('Compared',results.length);
    assert(results.every(r=>r.fonts.every(Boolean) && !r.overflow[3]));
    const shared = results.filter(r=>/^(plants|wishlist)-/.test(r.key) && !/-(add|sold|trash)$/.test(r.key));
    assert(shared.every(r=>r.firebase && r.geometry), 'Shared view differs between backends');
    assert(shared.filter(r=>!r.key.endsWith('-long')).every(r=>r.reference), 'Published reference differs');
  } finally { await browser.close(); }
}
main().catch(e=>{ console.error(e.message); process.exitCode=1; });
