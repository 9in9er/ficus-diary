const fs=require('node:fs'),path=require('node:path');
const {load}=require('./generate-care-fixtures.cjs');
function generate(){
 const h=load('careHistory'),soil=load('soilChecks'),sales=load('plantSales'),old=process.env.TZ,result=[];
 const plants=[{id:'a',price:0,acquiredAt:'2024-02-29'},{id:'b',price:'1 234,50 ₽',acquiredAt:'2026-12-01'},{id:'hidden',hidden:true,price:null},{id:'sold',soldAt:'2026-12-02',salePrice:0.20,price:0.10,acquiredAt:'2026-11-01'},{id:'trash',deletedAt:'2026-12-01',soldAt:'2026-12-02',price:9,salePrice:10},{id:'wish',isWishlisted:true,price:'до 1000 ₽'},{id:'unknown',soldAt:'2026-12-03',price:null,salePrice:0},{id:'no_sale_price',soldAt:'2026-12-04',price:1,salePrice:null}];
 const match=(p,s)=>s==='all'||(s==='trash'?!!p.deletedAt:s==='wishlist'?!p.deletedAt&&!!p.isWishlisted:s==='sold'?!p.deletedAt&&!p.isWishlisted&&!!p.soldAt:!p.deletedAt&&!p.soldAt&&!p.isWishlisted&&(s==='active'||(s==='visible'?!p.hidden:!!p.hidden)));
 for(const zone of ['UTC','Europe/Moscow','America/Los_Angeles']){
  process.env.TZ=zone;const now=new Date('2026-12-13T00:30:00.000Z');let events=[];
  for(const p of plants){for(const [i,at]of ['2024-02-28','2024-02-29T23:30:00.000Z','2025-12-31T23:30:00.000Z','2026-03-08T09:30:00.000Z','2026-03-08T10:30:00.000Z','2026-11-29','2026-12-01T23:30:00.000Z','2026-12-02','2026-12-02T23:45:00.000Z','2026-12-08','2026-12-10T00:30:00.000Z','2026-12-12T23:30:00.000Z'].entries())events.push({id:'water_'+i,plantId:p.id,type:'watering',at,deleted:i===9});
   events.push({id:'fert',plantId:p.id,type:'fertilizing',at:'2026-12-02'},{id:'wet',plantId:p.id,type:'soilCheck',at:'2026-12-03T00:30:00.000Z',condition:'wet'},{id:'ready',plantId:p.id,type:'soilCheck',at:'2026-12-04T12:00:00.000Z',condition:'ready'},{id:'moist',plantId:p.id,type:'soilCheck',at:'2026-12-05T12:00:00.000Z',condition:'slightlyMoist'},{id:'delay',plantId:p.id,type:'checkPostponed',at:'2026-12-05T13:00:00.000Z'},{id:'invalid',plantId:p.id,type:'watering',at:'2026-02-30'},{id:'invalid_time',plantId:p.id,type:'watering',at:'2026-12-03T25:00:00.000Z'});
  }
  const cases=[];
  for(const state of ['visible','all','active','hidden','sold','trash','wishlist'])for(const period of [7,30,365,0]){
   const bounds=h.periodBounds(period,now),ids=new Set(plants.filter(p=>match(p,state)).map(p=>p.id));const selected=events.filter(e=>ids.has(e.plantId));
   const stats=h.careStatistics(selected,bounds);const history=selected.filter(e=>!e.deleted&&soil.validWateringDate(e.at)&&h.eventDay(e.at)>=bounds.from&&h.eventDay(e.at)<bounds.to).sort((a,b)=>h.eventDay(b.at).localeCompare(h.eventDay(a.at))||h.eventTime(b.at)-h.eventTime(a.at)||b.plantId.localeCompare(a.plantId)||b.id.localeCompare(a.id));
   cases.push({query:{state,from:bounds.from,to:bounds.to},expected:stats,history:history.map(e=>[e.plantId,e.id])});
  }
  for(const plantId of ['a','hidden','sold','trash','wish']){const bounds={from:'2026-12-01',to:'2026-12-10'};cases.push({query:{plantId,...bounds},expected:h.careStatistics(events.filter(e=>e.plantId===plantId),bounds)});}
  const finances=[];for(const bounds of [{from:'1000-01-01',to:'9999-12-31'},{from:'2026-12-01',to:'2027-01-01'}]){const data=sales.salesSummary(plants.filter(p=>p.soldAt>=bounds.from&&p.soldAt<bounds.to));finances.push({query:bounds,expected:{count:data.count,revenue:data.revenue.toFixed(2),purchase:data.purchase.toFixed(2),difference:data.difference.toFixed(2),incomplete:Number(data.incomplete)}});}
  const batchPlants=Array.from({length:250},(_,i)=>({id:`b${String(i).padStart(3,'0')}`}));const batchEvents=[];
  for(let i=0;i<250;i++){const log=i<100?Array.from({length:10},(_,d)=>`2026-01-${String(d+1).padStart(2,'0')}`):i<200?['2026-01-01','2026-01-31']:['2026-01-01','2026-01-03'];for(const [j,at]of log.entries())batchEvents.push({plantId:batchPlants[i].id,id:'w'+j,type:'watering',at});batchEvents.push({plantId:batchPlants[i].id,id:'f',type:'fertilizing',at:'2026-01-15'},{plantId:batchPlants[i].id,id:'s',type:'soilCheck',at:'2026-01-20T12:00:00.000Z',condition:['wet','ready','slightlyMoist'][i%3]});}
  const batchQuery={from:'2026-01-01',to:'2026-03-01'};
  result.push({zone,now:now.toISOString(),plants,events,cases,finances,batch:{plants:batchPlants,events:batchEvents,query:batchQuery,expected:h.careStatistics(batchEvents,batchQuery)}});
 }
 if(old===undefined)delete process.env.TZ;else process.env.TZ=old;return JSON.parse(JSON.stringify(result));
}
module.exports={generate};if(require.main===module)fs.writeFileSync(path.join(__dirname,'fixtures/care-statistics.json'),JSON.stringify(generate())+'\n');
