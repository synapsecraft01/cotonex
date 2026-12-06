/* Données de marché réelles : API publique Binance (REST + WebSocket), avec repli sur data-api.binance.vision */
const HOSTS=[['https://api.binance.com','wss://stream.binance.com:9443'],['https://data-api.binance.vision','wss://data-stream.binance.vision']];let H=0;
async function bget(p){for(let i=0;i<2;i++){const k=(H+i)%2;try{const r=await fetch(HOSTS[k][0]+p);if(r.ok){H=k;return await r.json()}}catch(e){}}throw new Error('Binance indisponible')}
const TK={};
async function loadTK(syms){const j=await bget('/api/v3/ticker/24hr?symbols='+encodeURIComponent(JSON.stringify(syms)));j.forEach(t=>TK[t.symbol]={s:t.symbol,c:t.lastPrice,o:t.openPrice,h:t.highPrice,l:t.lowPrice,v:t.volume,q:t.quoteVolume})}
function liveTK(syms,cb){const go=()=>{const w=new WebSocket(HOSTS[H][1]+'/ws/!miniTicker@arr');w.onmessage=e=>{JSON.parse(e.data).forEach(t=>{if(syms.includes(t.s))TK[t.s]=t});cb()};w.onerror=()=>{H=(H+1)%2};w.onclose=()=>setTimeout(go,3000)};go()}
const f=(x,d)=>(+x).toLocaleString('en-US',{minimumFractionDigits:d,maximumFractionDigits:d});
