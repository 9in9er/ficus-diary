const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm'),ts=require('typescript');
const cache=new Map();
function load(name){
  name=name.replace('./','').replace(/\.ts$/,'');
  if(!['smartWatering','soilChecks','careDashboard','careHistory','plantSales'].includes(name))throw Error('Unexpected module');
  if(cache.has(name))return cache.get(name);
  const file=path.join(__dirname,'../../src/utils',name+(['smartWatering','soilChecks'].includes(name)?'.ts':'.js'));
  const module={exports:{}};vm.runInNewContext(ts.transpileModule(fs.readFileSync(file,'utf8'),{compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2020}}).outputText,{module,exports:module.exports,require:load,Date,Map,Set,Number,Math});cache.set(name,module.exports);return module.exports;
}
function generate(){
 const old=process.env.TZ,fixtures=[];const soil=load('soilChecks'),history=load('careHistory'),smart=load('smartWatering'),dash=load('careDashboard');
 for(const zone of ['UTC','Europe/Moscow','America/Los_Angeles'])for(const mode of ['smart','fixed','off']){
  process.env.TZ=zone;let plant={id:'fixture',name:'Фикус',wateringSettings:{mode,fixedIntervalDays:7},wateringLog:[],fertilizingLog:[],soilCheckLog:[],wateringCheckOverride:null};let archive=[];const steps=[];
  const commands=Array.from({length:10},(_,i)=>({kind:'water',at:new Date(Date.UTC(2026,1,i*3+1,23,30)).toISOString()}));
  commands.splice(1,0,{kind:'water',at:'2026-02-01T23:45:00.000Z'});
  commands.push({kind:'fertilize',at:'2026-03-05T23:30:00.000Z'});
  if(mode!=='off')for(const [i,condition]of ['wet','slightlyMoist','ready'].entries())commands.push({kind:'check',at:`2026-03-0${6+i}T23:30:00.000Z`,condition,...(condition==='ready'?{water:true}:{days:i+1})});
  if(mode!=='off')commands.push({kind:'check',at:'2026-03-09T23:30:00.000Z',condition:'ready'});
  if(mode!=='off')for(const days of [1,2,3,5])commands.push({kind:'postpone',at:`2026-03-${10+days}T23:30:00.000Z`,days});
  if(mode!=='off')for(let i=0;i<35;i++)commands.push({kind:'check',at:`2026-03-16T12:00:${String(i).padStart(2,'0')}.000Z`,condition:'wet',days:5});
  commands.push({kind:'delete',at:'2026-03-20T23:30:00.000Z',type:'watering',entry:commands[10].at});
  if(mode!=='off')commands.push({kind:'delete',at:'2026-03-21T23:30:00.000Z',type:'soilCheck',entry:'2026-03-08T23:30:00.000Z'});
  commands.push({kind:'delete',at:'2026-03-22T23:30:00.000Z',type:'fertilizing',entry:'2026-03-05T23:30:00.000Z'});
  if(mode!=='off')commands.push({kind:'delete',at:'2026-03-22T23:40:00.000Z',type:'soilCheck',entry:'2026-03-16T12:00:34.000Z'},{kind:'delete',at:'2026-03-22T23:45:00.000Z',type:'watering',entry:'2026-03-08T23:30:00.000Z'});
  for(const command of commands){const now=new Date(command.at);let patch,input={...command};
   if(command.kind==='water')patch=soil.wateringPatch(plant,now);
   else if(command.kind==='fertilize')patch={fertilizingLog:[...plant.fertilizingLog,command.at].sort().slice(-8)};
   else if(command.kind==='delete'){
    const id=history.eventId(command.type,command.entry);archive=archive.map(e=>e.id===id?{...e,deleted:true}:e);
    patch=command.type==='soilCheck'?soil.removeSoilCheckPatch(plant,command.entry):{};
    const field={watering:'wateringLog',fertilizing:'fertilizingLog',soilCheck:'soilCheckLog'}[command.type];
    const rows=archive.filter(e=>e.type===command.type&&!e.deleted).sort((a,b)=>a.at.localeCompare(b.at)).slice(command.type==='soilCheck'?-32:-8);
    patch[field]=rows.map(e=>command.type==='soilCheck'?{checkedAt:e.at,wateringAt:e.wateringAt,condition:e.condition}:e.at);
    if(command.type==='watering'&&plant.wateringCheckOverride?.wateringAt===command.entry)patch.wateringCheckOverride=null;
    input={kind:'delete',eventId:id,eventRevision:1};
   }else{input.wateringAt=soil.wateringCycle(plant.wateringLog,now);patch=soil.soilActionPatch(plant,{...command,wateringAt:input.wateringAt,kind:command.kind==='check'?'check':'postpone'},now);}
   if(command.kind!=='delete')for(const event of history.patchEvents(plant,patch,'fixture'))if(!archive.some(e=>e.id===event.id))archive.push(event);
   plant={...plant,...patch};const f=smart.getWateringForecast(plant.wateringLog,now,plant.wateringSettings,plant.soilCheckLog,plant.wateringCheckOverride);
   steps.push({now:command.at,input,expected:{wateringLog:plant.wateringLog,fertilizingLog:plant.fertilizingLog,soilCheckLog:plant.soilCheckLog,wateringCheckOverride:plant.wateringCheckOverride},cycle:soil.wateringCycle(plant.wateringLog,now),forecast:f});
  }
  const now=new Date('2026-03-23T00:30:00.000Z');const yesterday=new Date(now);yesterday.setDate(yesterday.getDate()-1);
  const plants=[plant,{...plant,id:'hidden',hidden:true},{...plant,id:'sold',soldAt:'2026-03-01'},{...plant,id:'wish',isWishlisted:true},{...plant,id:'trash',deletedAt:'2026-03-01'},{...plant,id:'empty',name:'Алоэ',wateringLog:[],soilCheckLog:[],wateringCheckOverride:null},
   {...plant,id:'today',name:'Сегодня',wateringLog:[soil.calendarDate(yesterday)],wateringSettings:{mode:'fixed',fixedIntervalDays:1},wateringCheckOverride:null},
   {...plant,id:'upcoming',name:'Tomorrow',wateringLog:[now.toISOString()],wateringSettings:{mode:'fixed',fixedIntervalDays:1},wateringCheckOverride:null}];const model=dash.buildCareModel(plants,now);
  const bulkPlans=['water','postpone'].map(kind=>{const request={kind,at:now.toISOString(),...(kind==='postpone'?{days:2}:{})};return {request,outcomes:plants.map(p=>({id:p.id,status:dash.planBulkCare(p,request).status}))};});
  fixtures.push({zone,settings:plant.wateringSettings,steps,dashboard:{now:now.toISOString(),plants,counts:model.counts,groups:Object.fromEntries(Object.entries(model.groups).map(([k,v])=>[k,v.map(r=>r.plant.id)])),archives:Object.fromEntries(plants.map(p=>[p.id,history.legacyEvents(p,p.id)])),bulkPlans}});
 }
 if(old===undefined)delete process.env.TZ;else process.env.TZ=old;return JSON.parse(JSON.stringify(fixtures));
}
module.exports={generate,load};
if(require.main===module){
 const encoded=generate().map(({zone,settings,steps,dashboard})=>`{"zone":${JSON.stringify(zone)},"settings":${JSON.stringify(settings)},"steps":[\n${steps.map(s=>JSON.stringify(s)).join(',\n')}\n],"dashboard":${JSON.stringify(dashboard)}}`);
 fs.writeFileSync(path.join(__dirname,'fixtures/care-write.json'),'[\n'+encoded.join(',\n')+'\n]\n');
}
