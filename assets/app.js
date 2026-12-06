const $=s=>document.querySelector(s),$$=s=>[...document.querySelectorAll(s)],T=$('#term');
const P={id:+T.dataset.id,base:T.dataset.base,quote:T.dataset.quote,pd:+T.dataset.pd,qd:+T.dataset.qd,csrf:T.dataset.csrf,auth:T.dataset.auth=='1'},SYM=P.base+P.quote,SYMS=PAIRS.map(p=>p.base+p.quote);
const nz=x=>f(x,8).replace(/\.?0+$/,''),fl=(x,d)=>(Math.floor(x*10**d+1e-9)/10**d).toFixed(d);
let type='limit',tab='open',bal={},trades=[],mine={open:[],hist:[]},best={ask:0,bid:0},dir='up',lastC=0;
async function api(a,body){const r=await fetch('api.php?a='+a+'&pair='+P.id,body?{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':P.csrf},body:JSON.stringify(body)}:{});const j=await r.json();if(j.error)throw new Error(j.error);return j}
function toast(m,ok){const t=$('#toast');t.textContent=m;t.className='show '+(ok?'ok':'bad');clearTimeout(t._t);t._t=setTimeout(()=>t.className='',3500)}
function seg(id,fn){$$(id+' button').forEach(b=>b.onclick=()=>{$$(id+' button').forEach(x=>x.classList.remove('on'));b.classList.add('on');fn(b.dataset.v)})}
/* ---------- Prix réels (Binance) ---------- */
function renderTK(){const t=TK[SYM];
 if(t){const c=+t.c,ch=(c-t.o)/t.o*100;if(c>lastC)dir='up';else if(c<lastC)dir='dn';lastC=c;
  $('#last').textContent=f(c,P.pd);$('#last').className='big '+dir;$('#usd').textContent='≈ $'+f(c,2);
  $('#chg').textContent=(ch>=0?'+':'')+ch.toFixed(2)+'%';$('#chg').className=ch>=0?'up':'dn';
  $('#hi').textContent=f(t.h,P.pd);$('#lo').textContent=f(t.l,P.pd);$('#vb').textContent=f(t.v,2);$('#vq').textContent=f(t.q,0);
  $('#mid').innerHTML=`<b class="${dir}">${f(c,P.pd)}</b><small>≈ $${f(c,2)} · réf. Binance</small>`;document.title=f(c,P.pd)+' · '+P.base+'/'+P.quote;
  if(type=='limit')$$('.price').forEach(i=>{if(!i.value&&!i.dataset.t)i.value=c.toFixed(P.pd)})}
 renderPairs()}
function renderPairs(){const s=$('#ps').value.toUpperCase();$('#pl').innerHTML=PAIRS.filter(p=>(p.base+'/'+p.quote).includes(s)).map(p=>{const t=TK[p.base+p.quote],c=t?(t.c-t.o)/t.o*100:0;
 return `<div class="pr ${p.id==P.id?'on':''}" onclick="location='trade.php?pair=${p.id}'"><span><b>${p.base}</b>/${p.quote}</span><span>${t?f(t.c,p.pd):'–'}</span><span class="${c>=0?'up':'dn'}">${c>=0?'+':''}${c.toFixed(2)}%</span></div>`}).join('')}
$('#ps').oninput=renderPairs;
/* ---------- Graphique en chandeliers + indicateurs réglables ---------- */
const TZ=-new Date().getTimezoneOffset()*60;let IV='15m',K=[],sock,pls=[];
const DEF={ma:[7,25,99],ema:[12,26],boll:[20,2],sar:[0.02,0.2],rsi:[14],macd:[12,26,9],kdj:[9,3,3],cci:[20],atr:[14],wr:[14]};
const OV={vol:'Vol',ma:'MA',ema:'EMA',boll:'BOLL',sar:'SAR',vwap:'VWAP'},SUB={rsi:'RSI',macd:'MACD',kdj:'KDJ',cci:'CCI',atr:'ATR',obv:'OBV',wr:'W%R'};
const NAME={ma:'Moyennes mobiles (MA)',ema:'Moyennes exponentielles (EMA)',boll:'Bandes de Bollinger',sar:'SAR parabolique',rsi:'RSI',macd:'MACD',kdj:'KDJ (stochastique)',cci:'CCI',atr:'ATR',wr:'Williams %R'};
const LAB={ma:['MA 1','MA 2','MA 3'],ema:['EMA 1','EMA 2'],boll:['Période','Écart-type'],sar:['Pas','Maximum'],rsi:['Période'],macd:['Rapide','Lent','Signal'],kdj:['Période','K','D'],cci:['Période'],atr:['Période'],wr:['Période']};
let IND={vol:1,ma:1,ema:0,boll:0,sar:0,vwap:0,sub:''},CFG=JSON.parse(JSON.stringify(DEF));
try{Object.assign(IND,JSON.parse(localStorage.getItem('ind2')||'{}'));const c=JSON.parse(localStorage.getItem('cfg2')||'{}');for(const k in c)if(DEF[k]&&c[k].length==DEF[k].length)CFG[k]=c[k]}catch(e){}
const save=()=>{try{localStorage.setItem('ind2',JSON.stringify(IND));localStorage.setItem('cfg2',JSON.stringify(CFG))}catch(e){}};
const opt={layout:{background:{color:'#181A20'},textColor:'#848E9C',fontFamily:'IBM Plex Sans,sans-serif'},grid:{vertLines:{color:'#20242b'},horzLines:{color:'#20242b'}},rightPriceScale:{borderColor:'#2B3139'},timeScale:{borderColor:'#2B3139',timeVisible:true,secondsVisible:false},crosshair:{mode:0},autoSize:true};
const C=LightweightCharts.createChart($('#main'),opt),S=LightweightCharts.createChart($('#sub'),opt);
const cs=C.addCandlestickSeries({upColor:'#0ECB81',downColor:'#F6465D',borderVisible:false,wickUpColor:'#0ECB81',wickDownColor:'#F6465D',priceFormat:{type:'price',precision:P.pd,minMove:1/10**P.pd}});
cs.priceScale().applyOptions({scaleMargins:{top:.08,bottom:.25}});
const vs=C.addHistogramSeries({priceFormat:{type:'volume'},priceScaleId:'v',lastValueVisible:false,priceLineVisible:false});C.priceScale('v').applyOptions({scaleMargins:{top:.8,bottom:0}});
const L=c=>C.addLineSeries({color:c,lineWidth:1,priceLineVisible:false,lastValueVisible:false,crosshairMarkerVisible:false});
const MA=['#F0B90B','#EB40B5','#8B5CF6'].map(c=>L(c)),EM=['#4C9AFF','#F59E0B'].map(c=>L(c)),BB=['#2dd4bf','#94a3b8','#2dd4bf'].map(c=>L(c)),VW=L('#60a5fa');
const SR=C.addLineSeries({color:'#fcd535',lineWidth:1,lineVisible:false,pointMarkersVisible:true,priceLineVisible:false,lastValueVisible:false,crosshairMarkerVisible:false});
const sl=['#F0B90B','#4C9AFF','#EB40B5'].map(c=>S.addLineSeries({color:c,lineWidth:1,priceLineVisible:false,lastValueVisible:true})),sh=S.addHistogramSeries({priceLineVisible:false,lastValueVisible:false});
let sy=0;const link=(a,b)=>a.timeScale().subscribeVisibleLogicalRangeChange(r=>{if(r&&!sy){sy=1;b.timeScale().setVisibleLogicalRange(r);sy=0}});link(C,S);link(S,C);
/* calculs */
const sma=(d,n)=>d.map((_,i)=>i<n-1?null:d.slice(i-n+1,i+1).reduce((a,b)=>a+b,0)/n);
const ema=(d,n)=>{const k=2/(n+1);let e;return d.map((v,i)=>e=i?v*k+e*(1-k):v)};
function rsi(c,n){const o=Array(c.length).fill(null);let g=0,l=0;for(let i=1;i<c.length;i++){const d=c[i]-c[i-1],u=Math.max(d,0),w=Math.max(-d,0);if(i<=n){g+=u/n;l+=w/n}else{g=(g*(n-1)+u)/n;l=(l*(n-1)+w)/n}if(i>=n)o[i]=l?100-100/(1+g/l):100}return o}
const HH=(i,n)=>Math.max(...K.slice(Math.max(0,i-n+1),i+1).map(k=>k.high)),LL=(i,n)=>Math.min(...K.slice(Math.max(0,i-n+1),i+1).map(k=>k.low));
function kdj(n,a,b){let k=50,d=50;const o=[[],[],[]];K.forEach((x,i)=>{const h=HH(i,n),l=LL(i,n),r=h==l?50:(x.close-l)/(h-l)*100;k=(k*(a-1)+r)/a;d=(d*(b-1)+k)/b;o[0][i]=k;o[1][i]=d;o[2][i]=3*k-2*d});return o}
function cci(n){const tp=K.map(k=>(k.high+k.low+k.close)/3),m=sma(tp,n);return tp.map((v,i)=>{if(m[i]==null)return null;const md=tp.slice(i-n+1,i+1).reduce((a,x)=>a+Math.abs(x-m[i]),0)/n;return md?(v-m[i])/(.015*md):0})}
function atr(n){const tr=K.map((k,i)=>i?Math.max(k.high-k.low,Math.abs(k.high-K[i-1].close),Math.abs(k.low-K[i-1].close)):k.high-k.low);let a;return tr.map((v,i)=>i<n-1?null:(i==n-1?(a=tr.slice(0,n).reduce((x,y)=>x+y,0)/n):(a=(a*(n-1)+v)/n)))}
function obv(){let o=0;return K.map((k,i)=>(i&&(o+=k.close>K[i-1].close?k.volume:k.close<K[i-1].close?-k.volume:0),o))}
const wr=n=>K.map((k,i)=>{if(i<n-1)return null;const h=HH(i,n),l=LL(i,n);return h==l?0:(h-k.close)/(h-l)*-100});
function sar(st,mx){const o=[];let up=true,af=st,ep=K[0].high,s=K[0].low;o[0]=s;for(let i=1;i<K.length;i++){const k=K[i];s=s+af*(ep-s);
 if(up){s=Math.min(s,K[i-1].low,i>1?K[i-2].low:K[i-1].low);if(k.low<s){up=false;s=ep;ep=k.low;af=st}else if(k.high>ep){ep=k.high;af=Math.min(af+st,mx)}}
 else{s=Math.max(s,K[i-1].high,i>1?K[i-2].high:K[i-1].high);if(k.high>s){up=true;s=ep;ep=k.high;af=st}else if(k.low<ep){ep=k.low;af=Math.min(af+st,mx)}}o[i]=s}return o}
function vwap(){let pv=0,v=0,d=-1;return K.map(k=>{const day=Math.floor(k.time/86400);if(day!=d){d=day;pv=v=0}pv+=(k.high+k.low+k.close)/3*k.volume;v+=k.volume;return v?pv/v:null})}
const ser=a=>K.map((k,i)=>a[i]==null?null:{time:k.time,value:a[i]}).filter(Boolean);
const vc=k=>({time:k.time,value:k.volume,color:k.close>=k.open?'#0ECB8180':'#F6465D80'});
function ind(){if(!K.length)return;const c=K.map(k=>k.close);
 if(IND.ma)MA.forEach((s,i)=>s.setData(ser(sma(c,CFG.ma[i]))));if(IND.ema)EM.forEach((s,i)=>s.setData(ser(ema(c,CFG.ema[i]))));
 if(IND.boll){const n=CFG.boll[0],m=sma(c,n),sd=m.map((v,i)=>v==null?null:Math.sqrt(c.slice(i-n+1,i+1).reduce((a,x)=>a+(x-v)**2,0)/n));
  BB[0].setData(ser(m.map((v,i)=>v==null?null:v+CFG.boll[1]*sd[i])));BB[1].setData(ser(m));BB[2].setData(ser(m.map((v,i)=>v==null?null:v-CFG.boll[1]*sd[i])))}
 if(IND.sar&&K.length>2)SR.setData(ser(sar(...CFG.sar)));if(IND.vwap)VW.setData(ser(vwap()))}
function sub(fresh){const m=IND.sub;if(fresh){pls.forEach(p=>sl[0].removePriceLine(p));pls=[];sl.forEach(s=>s.applyOptions({visible:false}));sh.applyOptions({visible:false});$('#sub').style.display=m?'block':'none'}
 if(!m||!K.length)return;const c=K.map(k=>k.close),p=CFG[m]||[];let l=[],h=null,lv=[],col=['#F0B90B','#4C9AFF','#EB40B5'];
 if(m=='rsi'){l=[rsi(c,p[0])];lv=[70,30]}else if(m=='macd'){const a=ema(c,p[0]),b=ema(c,p[1]),mc=a.map((v,i)=>v-b[i]),sg=ema(mc,p[2]);l=[mc,sg];h=mc.map((v,i)=>v-sg[i]);col=['#4C9AFF','#F59E0B']}
 else if(m=='kdj'){l=kdj(...p);col=['#4C9AFF','#F59E0B','#EB40B5'];lv=[80,20]}else if(m=='cci'){l=[cci(p[0])];lv=[100,-100]}else if(m=='atr')l=[atr(p[0])];else if(m=='obv')l=[obv()];else if(m=='wr'){l=[wr(p[0])];lv=[-20,-80]}
 l.forEach((a,i)=>{if(fresh)sl[i].applyOptions({visible:true,color:col[i]});sl[i].setData(ser(a))});
 if(h){if(fresh)sh.applyOptions({visible:true});sh.setData(K.map((k,i)=>({time:k.time,value:h[i],color:h[i]>=0?'#0ECB8199':'#F6465D99'})))}
 if(fresh)lv.forEach(v=>pls.push(sl[0].createPriceLine({price:v,color:'#474d57',lineWidth:1,lineStyle:2,axisLabelVisible:false})))}
function vis(){vs.applyOptions({visible:!!IND.vol});MA.forEach(s=>s.applyOptions({visible:!!IND.ma}));EM.forEach(s=>s.applyOptions({visible:!!IND.ema}));BB.forEach(s=>s.applyOptions({visible:!!IND.boll}));SR.applyOptions({visible:!!IND.sar});VW.applyOptions({visible:!!IND.vwap})}
function chips(){$('#ind').innerHTML=Object.entries(OV).map(([k,v])=>`<button data-o="${k}" class="${IND[k]?'on':''}">${v}</button>`).join('')+'<span class="sep"></span>'+Object.entries(SUB).map(([k,v])=>`<button data-s="${k}" class="${IND.sub==k?'on':''}">${v}</button>`).join('')+'<button id="cfgb" class="set">Réglages</button>';
 $$('#ind [data-o]').forEach(b=>b.onclick=()=>{IND[b.dataset.o]^=1;refresh()});$$('#ind [data-s]').forEach(b=>b.onclick=()=>{IND.sub=IND.sub==b.dataset.s?'':b.dataset.s;refresh()});$('#cfgb').onclick=openCfg}
function refresh(){save();chips();vis();ind();sub(true);leg();setTimeout(()=>{const r=C.timeScale().getVisibleLogicalRange();r&&S.timeScale().setVisibleLogicalRange(r)},80)}
function openCfg(){const m=$('#cfg');m.innerHTML=`<div class="mc panel"><div class="mh"><h3>Réglages des indicateurs</h3><button class="x" id="cx">✕</button></div>${Object.keys(DEF).map(k=>`<div class="cr"><b>${NAME[k]}</b><div class="cf">${CFG[k].map((v,i)=>`<label>${LAB[k][i]}<input type="number" step="any" min="0" data-k="${k}" data-i="${i}" value="${v}"></label>`).join('')}</div></div>`).join('')}<div class="ma"><button class="btn ghost" id="cd">Valeurs par défaut</button><button class="btn" id="ca">Appliquer</button></div></div>`;m.hidden=false;
 $('#cx').onclick=()=>m.hidden=true;m.onclick=e=>{if(e.target==m)m.hidden=true};
 $('#ca').onclick=()=>{$$('#cfg input').forEach(i=>{const k=i.dataset.k,x=+i.dataset.i,v=+i.value;if(v>0)CFG[k][x]=(k=='sar'||(k=='boll'&&x==1))?v:Math.min(400,Math.max(1,Math.round(v)))});m.hidden=true;refresh()};
 $('#cd').onclick=()=>{CFG=JSON.parse(JSON.stringify(DEF));m.hidden=true;refresh()}}
const tags=()=>[IND.ma&&`MA(${CFG.ma})`,IND.ema&&`EMA(${CFG.ema})`,IND.boll&&`BOLL(${CFG.boll})`,IND.sar&&'SAR',IND.vwap&&'VWAP',IND.sub&&`${SUB[IND.sub]}${CFG[IND.sub]?'('+CFG[IND.sub]+')':''}`].filter(Boolean).join(' · ');
function leg(d){d=d||K[K.length-1];if(!d)return;const c=d.close>=d.open?'up':'dn',ch=(d.close-d.open)/d.open*100;
 $('#ohlc').innerHTML=`<b>${P.base}/${P.quote}</b> · ${IV} · prix de référence Binance &nbsp; O <b class="${c}">${f(d.open,P.pd)}</b> H <b class="${c}">${f(d.high,P.pd)}</b> B <b class="${c}">${f(d.low,P.pd)}</b> C <b class="${c}">${f(d.close,P.pd)}</b> <b class="${c}">${ch.toFixed(2)}%</b> &nbsp; Vol <b>${f(d.volume,2)}</b><br><span class="tg">${tags()}</span>`}
C.subscribeCrosshairMove(p=>{const d=p.time&&p.seriesData.get(cs);leg(d?{open:d.open,high:d.high,low:d.low,close:d.close,volume:(K.find(k=>k.time==p.time)||{}).volume||0}:null)});
async function load(){if(sock){sock.onclose=null;sock.close()}
 try{const j=await bget(`/api/v3/klines?symbol=${SYM}&interval=${IV}&limit=500`);K=j.map(k=>({time:k[0]/1000+TZ,open:+k[1],high:+k[2],low:+k[3],close:+k[4],volume:+k[5]}));
  cs.setData(K);vs.setData(K.map(vc));C.timeScale().setVisibleLogicalRange({from:K.length-120,to:K.length+5});refresh();live()}
 catch(e){$('#ohlc').textContent='Graphique indisponible : connexion à Binance impossible.'}}
function live(){sock=new WebSocket(`${HOSTS[H][1]}/ws/${SYM.toLowerCase()}@kline_${IV}`);
 sock.onmessage=e=>{const k=JSON.parse(e.data).k,b={time:k.t/1000+TZ,open:+k.o,high:+k.h,low:+k.l,close:+k.c,volume:+k.v},l=K[K.length-1];if(l&&l.time==b.time)K[K.length-1]=b;else K.push(b);cs.update(b);vs.update(vc(b));ind();sub(false);leg()};sock.onclose=()=>setTimeout(live,3000)}
seg('#iv',v=>{IV=v;load()});chips();
/* ---------- Carnet d'ordres (profondeur cumulée + regroupement des prix) ---------- */
let G=0;$('#grp').innerHTML=[1,10,100,1000].map(k=>+(10**-P.pd*k).toFixed(P.pd)).map(s=>`<option value="${s}">${s}</option>`).join('');$('#grp').onchange=()=>{G=+$('#grp').value;tick()};
function renderBook(b){BOT=!!b.bot;$('#trt').textContent=BOT?'Transactions du marché':'Transactions de la plateforme';let ca=0,cb=0;const A=b.asks.map(x=>({p:+x.price,q:+x.q,c:ca+=+x.q})),B=b.bids.map(x=>({p:+x.price,q:+x.q,c:cb+=+x.q})),mx=Math.max(1e-12,ca,cb);
 const row=(x,c)=>`<div class="r ${c}" data-p="${x.p}" style="--w:${(x.c/mx*100).toFixed(0)}%"><span>${f(x.p,P.pd)}</span><span>${f(x.q,P.qd)}</span><span>${f(x.c,P.qd)}</span></div>`;
 $('#asks').innerHTML=A.slice().reverse().map(x=>row(x,'sell')).join('');$('#bids').innerHTML=B.map(x=>row(x,'buy')).join('');best.ask=A[0]?A[0].p:0;best.bid=B[0]?B[0].p:0;if(!A.length&&!B.length)$('#asks').innerHTML='<p class="muted empty">Carnet vide : placez le premier ordre pour ouvrir le marché.</p>';
 $$('.book .r').forEach(r=>r.onclick=()=>{if(type!='market')$$('.price').forEach(i=>{i.value=(+r.dataset.p).toFixed(P.pd);i.dataset.t=1;i.oninput()})})}
/* ---------- Transactions réelles du marché (flux Binance) ---------- */
let RT=[],IT=[],rq=0,BOT=true;
function renderTrades(){if(rq)return;rq=1;setTimeout(()=>{rq=0;$('#tr').innerHTML=(BOT?RT:IT).map(t=>`<div class="t ${t.s}"><span>${f(t.p,P.pd)}</span><span>${f(t.q,P.qd)}</span><span>${new Date(t.t).toLocaleTimeString('fr-FR')}</span></div>`).join('')||'<p class="muted">En attente des transactions…</p>'},250)}
async function loadRT(){try{const j=await bget(`/api/v3/trades?symbol=${SYM}&limit=40`);RT=j.reverse().map(t=>({p:+t.price,q:+t.qty,t:t.time,s:t.isBuyerMaker?'sell':'buy'}));renderTrades()}catch(e){}}
function liveRT(){const w=new WebSocket(`${HOSTS[H][1]}/ws/${SYM.toLowerCase()}@trade`);w.onmessage=e=>{const t=JSON.parse(e.data);RT.unshift({p:+t.p,q:+t.q,t:t.T,s:t.m?'sell':'buy'});RT=RT.slice(0,40);renderTrades()};w.onclose=()=>setTimeout(liveRT,3000)}
/* ---------- Formulaires d'ordre : limite, marché, stop-limite, validité ---------- */
const cv=v=>(v||'').replace(',','.');
const TIFS=[['GTC',"GTC · jusqu'à annulation"],['IOC','IOC · immédiat ou annulé'],['FOK','FOK · tout ou rien'],['POST','Post-only · maker seulement']];
const box=s=>`<div class="bx" data-s="${s}"><div class="row"><span class="muted">Disponible</span><span class="av">–</span></div>
<label class="stl" hidden>Prix stop<div class="in"><input class="stp" inputmode="decimal"><i>${P.quote}</i></div></label>
<label class="slp" hidden>Prix stop-limite<div class="in"><input class="slim" inputmode="decimal"><i>${P.quote}</i></div></label>
<label>Prix<div class="in"><input class="price" inputmode="decimal"><i>${P.quote}</i></div></label><label>Quantité<div class="in"><input class="qty" inputmode="decimal"><i>${P.base}</i></div></label>
<input type="range" class="rg" min="0" max="100" value="0" aria-label="Part du solde"><label>Total<div class="in"><input class="tot" inputmode="decimal"><i>${P.quote}</i></div></label>
<label class="tfl">Validité<select class="tif">${TIFS.map(t=>`<option value="${t[0]}">${t[1]}</option>`).join('')}</select></label>
${P.auth?`<button class="btn big ${s}">${s=='buy'?'Acheter':'Vendre'} ${P.base}</button>`:'<a class="btn big" href="auth.php">Connexion pour trader</a>'}</div>`;
$('#fx').innerHTML=box('buy')+box('sell');
const avail=s=>{const a=bal[s=='buy'?P.quote:P.base];return a?+a.a:0};
$$('.bx').forEach(b=>{const s=b.dataset.s,pi=b.querySelector('.price'),qi=b.querySelector('.qty'),ti=b.querySelector('.tot'),rg=b.querySelector('.rg'),px=()=>type=='market'?(s=='buy'?best.ask:best.bid):+cv(pi.value);
 pi.oninput=qi.oninput=()=>{const p=px();ti.value=p&&qi.value?(p*cv(qi.value)).toFixed(2):''};
 ti.oninput=()=>{const p=px();qi.value=p&&ti.value?fl(cv(ti.value)/p,P.qd):''};
 rg.oninput=()=>{const p=px(),k=rg.value/100,a=avail(s);if(!p)return;qi.value=s=='buy'?fl(a*k/(type=='market'?p*1.05:type=='oco'?Math.max(p,+cv(b.querySelector('.slim').value)||0):p),P.qd):fl(a*k,P.qd);qi.oninput()};
 pi.addEventListener('input',()=>pi.dataset.t=1);
 const g=b.querySelector('button');if(g)g.onclick=async()=>{try{if(type=='oco')await api('oco',{pair:P.id,side:s,qty:cv(qi.value),price:cv(pi.value),stop:cv(b.querySelector('.stp').value),slimit:cv(b.querySelector('.slim').value)});else await api('place',{pair:P.id,side:s,type,price:cv(pi.value)||'0',qty:cv(qi.value),stop:cv(b.querySelector('.stp').value),tif:b.querySelector('.tif').value});toast('Ordre envoyé',1);qi.value=ti.value='';rg.value=0;tick()}catch(e){toast(e.message)}}});
seg('#ty',v=>{type=v;$$('.stl').forEach(e=>e.hidden=!['stop_limit','oco'].includes(v));$$('.slp').forEach(e=>e.hidden=v!='oco');$$('.tfl').forEach(e=>e.hidden=v!='limit');$$('.price').forEach(i=>{i.disabled=v=='market';i.dataset.t='';i.value=v=='market'?'':(TK[SYM]?(+TK[SYM].c).toFixed(P.pd):'');i.placeholder=v=='market'?'Prix du marché':v=='oco'?'Prix limite (objectif)':''});$$('.qty').forEach(i=>i.oninput())});
function avl(){$$('.bx').forEach(b=>{const s=b.dataset.s;b.querySelector('.av').textContent=P.auth?nz(avail(s))+' '+(s=='buy'?P.quote:P.base):'–'})}
/* ---------- Ordres, transactions et actifs ---------- */
let tr_=[];const TYN={limit:'Limite',market:'Marché',stop_limit:'Stop-limite'};
seg('#ot',v=>{tab=v;if(v=='tr'&&P.auth)api('mytrades').then(r=>{tr_=r;renderOrders()}).catch(()=>{});renderOrders()});
function renderOrders(){let h;const empty=n=>`<tr><td colspan="${n}" class="muted">${P.auth?'Aucune donnée.':'Connectez-vous pour voir vos données.'}</td></tr>`;
 if(tab=='bal'){const R=Object.entries(mine.bal||{}).filter(([k,x])=>+x.a||+x.l);h='<thead><tr><th>Actif</th><th class="r">Disponible</th><th class="r">En ordres</th></tr></thead><tbody>'+(R.map(([k,x])=>`<tr><td><b>${k}</b></td><td class="r">${nz(x.a)}</td><td class="r">${nz(x.l)}</td></tr>`).join('')||empty(3))+'</tbody>'}
 else if(tab=='tr'){h='<thead><tr><th>Date</th><th>Marché</th><th>Sens</th><th class="r">Prix</th><th class="r">Quantité</th><th class="r">Frais</th><th>Rôle</th></tr></thead><tbody>'+(tr_.map(t=>`<tr><td class="muted">${t.created_at.slice(5,16)}</td><td>${t.pair}</td><td class="${t.side=='buy'?'up':'dn'}">${t.side=='buy'?'Achat':'Vente'}</td><td class="r">${nz(t.price)}</td><td class="r">${nz(t.qty)}</td><td class="r">${nz(t.fee)} ${t.fee_asset}</td><td>${t.role=='maker'?'Maker':'Taker'}</td></tr>`).join('')||empty(7))+'</tbody>'}
 else{const L=mine[tab]||[],st=o=>o.status=='stop'?'En attente du stop':o.status=='filled'?'Exécuté':o.status=='cancelled'?'Annulé':+o.filled>0?'Partiel':'Nouveau';
  h='<thead><tr><th>Date</th><th>Marché</th><th>Sens</th><th>Type</th><th class="r">Prix</th><th class="r">Stop</th><th class="r">Exécuté / Qté</th><th>'+(tab=='open'?'':'État')+'</th></tr></thead><tbody>'+
  (L.map(o=>`<tr><td class="muted">${o.created_at.slice(5,16)}</td><td>${o.pair}</td><td class="${o.side=='buy'?'up':'dn'}">${o.side=='buy'?'Achat':'Vente'}</td><td>${TYN[o.type]}${o.oco_id?' · OCO':(o.type=='limit'&&o.tif!='GTC'?' · '+o.tif:'')}</td><td class="r">${o.type=='market'?'marché':nz(o.price)}</td><td class="r">${o.stop_price?nz(o.stop_price):'–'}</td><td class="r">${nz(o.filled)} / ${nz(o.qty)}</td><td>${tab=='open'?`<button class="x" data-id="${o.id}">Annuler</button> <small style="display:inline">${st(o)}</small>`:st(o)}</td></tr>`).join('')||empty(8))+'</tbody>'}
 $('#ob').innerHTML=h;$$('#ob .x').forEach(b=>b.onclick=async()=>{try{await api('cancel',{id:b.dataset.id});toast('Ordre annulé',1);tick()}catch(e){toast(e.message)}})}
async function tick(){try{const b=await api('book&g='+G);renderBook(b);if(!BOT){IT=(await api('trades')).map(t=>({p:+t.price,q:+t.qty,t:t.t*1000,s:t.s}));renderTrades()}if(P.auth){mine=await api('mine');bal=mine.bal;if(tab=='tr')tr_=await api('mytrades')}renderOrders();avl()}catch(e){}}
loadTK(SYMS).then(renderTK).catch(()=>{});liveTK(SYMS,renderTK);load();loadRT();liveRT();api('sync').catch(()=>{}).then(tick);setInterval(tick,2000);setInterval(()=>api('sync').catch(()=>{}),10000);
