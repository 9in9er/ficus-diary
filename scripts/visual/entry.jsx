import React from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import '../../src/index.css';
import '../../src/styles/Fonts.scss';
import '../../src/styles/Base.scss';
import '../../src/styles/App.scss';
import { buildCareModel } from '../../src/utils/careDashboard';
import { calendarDate } from '../../src/utils/soilChecks';


const params = new URLSearchParams(location.search);
const section = params.get('section') || 'plants';
const wishlist = section === 'wishlist';
const columns = Number(params.get('columns') || 4);
const preferences = { plantsGridColumns: columns, plantsMobileCompact: columns === 8 };
for (const [k,v] of Object.entries(preferences)) localStorage.setItem(k, v);
const timezone = 'Europe/Moscow';
const now = new Date();
const plants = [3,0,1,4,20,2,0,1].map((count,i) => ({
  id: 'plant'+i, name: ['Фикус эластика', 'Аспидистра', 'Сансевиерия', 'Антуриум Silver Blush', 'Маранта', 'Хойя', 'Монстера', 'Эпипремнум ' + 'лиана'.repeat(20)][i],
  price: '0.00', acquiredAt: i === 1 ? null : '2026-03-20', createdAt: '2026-12-0'+(8-i),
  isWishlisted: wishlist, photo: i === 6 ? null : 'https://localhost/leaf.svg',
  photoKey: i === 6 ? null : 'synthetic', photoThumbKey: i === 6 ? null : 'thumb',
  links: [], revision: 1, photoGeneration: 1, replanted: i === 4, pinned: false, hidden: false,
  wateringSettings: i === 5 ? { mode:'off' } : i >= 2 ? { mode:'smart' } : { mode:'fixed', fixedIntervalDays: 7 },
  wateringLog: [['2026-12-09'],['2026-12-08'],['2026-12-03','2026-12-11'],['2026-11-17','2026-11-24','2026-12-01','2026-12-08'],[],['2026-12-06'],[],[]][i],
  wateringCheckOverride: i === 1 ? { until:'2026-12-17', reason:'postponed', wateringAt:'2026-12-08', createdAt:'2026-12-16T08:00:00.000Z' } : null,
  fertilizingLog: ['2026-12-01'], soilCheckLog: [], notesCount: count,
  notes: Array.from({length:count}, (_,j) => ({ id:'n'+j, revision:1, createdAt:new Date(+now-j*86400000).toISOString(),
    text: params.has('long') && i === 3 && !j ? 'Проверка\n'+'лист'.repeat(300) : 'Новый лист '+(j+1) })),
}));
// Full records exist only on the mock provider side.
if (!wishlist) plants.push(...[false,true].map((trash,i) => ({...plants[0], id:'sale'+i,
  soldAt:'2026-11-30', salePrice:'120.00', deletedAt:trash ? '2026-12-01' : null })));
const care = buildCareModel(plants,now);
function dto(p) {
  const forecast = care.forecasts.get(p.id);
  return {...p, notes:p.notes.slice(0,3), forecast, nextCheck:forecast?.nextCheck && calendarDate(forecast.nextCheck)};
}
const settings = { timezone, revision:1, preferences };
const apiClient = { registerCache: () => () => {}, async request(url, options) {
  const { pathname, searchParams } = new URL(url,location.href);
  if (pathname.endsWith('/photo-links')) return {owner:'demo',items:options.body.items.map(item=>({...item,state:'local',expiresIn:600,url:'/api/v1/photo-files?token=fixture'}))};
  if (pathname.endsWith('/settings')) return settings;
  if (pathname.endsWith('/care')) {
    const {overdue,today} = care.groups;
    const items = [...overdue,...today].map(({plant,forecast}) => ({...dto(plant),group:forecast.state,actions:{bulkPostpone:true}}));
    return { items, total:items.length, counts:care.counts, groups:care.counts, timezone, asOf:now.toISOString() };
  }
  if (pathname.endsWith('/sales-summary')) return { count:1, revenue:'120.00', purchase:'0.00', difference:'120.00', incomplete:0 };
  if (pathname.endsWith('/notes')) { const items=plants.find(p=>url.includes('/'+p.id+'/')).notes; return {items,total:items.length}; }
  if (!pathname.endsWith('/plants')) throw Error('Unexpected request');
  const state = searchParams.get('state');
  const items = plants.filter(p=>state==='trash'?p.deletedAt:state==='sold'?p.soldAt&&!p.deletedAt:!p.soldAt).map(dto);
  return { items, total:items.length, navigation:{attention:care.counts.attention,sold:1,trash:1,wishlistTrash:0} };
}};
window.fixture = { plants, now, actions:{}, care, auth:{ user:section==='login'?null:{ id:'demo', email:'demo@example.invalid',emailVerified:true }, apiClient } };
const Page = process.env.REACT_APP_BACKEND === 'sql-local' ? require('../../src/sql/SqlPlantsPage').default : require('../../src/components/PlantsPage').default;
const Care = process.env.REACT_APP_BACKEND === 'sql-local' ? require('../../src/sql/SqlCarePage').default : require('../../src/components/CarePage').default;
const Domain = process.env.REACT_APP_BACKEND === 'sql-local' ? require('../../src/sql/SqlPlantsPage').SqlPlantDomain : React.Fragment;
const Account = process.env.REACT_APP_BACKEND === 'sql-local' ? require('../../src/sql/SqlAccountPage').default : require('../../src/components/AccountPage').default;
const Login = process.env.REACT_APP_BACKEND === 'sql-local' ? require('../../src/sql/SqlApp').SqlAuthScreen : require('../../src/components/AuthScreen').default;
createRoot(document.getElementById('root')).render(<MemoryRouter initialEntries={['/'+section]}>
  {section==='login'?<Login/>:<Domain>{section==='care'?<Care/>:section==='account'?<Account/>:<Page isWishlist={wishlist}/>}</Domain>}
</MemoryRouter>);
