<?php
require 'inc/core.php';require 'inc/layout.php';
$u=me();
$assets=q('SELECT symbol,name FROM assets ORDER BY symbol="USDT" DESC,symbol')->fetchAll();
$balMap=[];
if($u){
 foreach(q('SELECT asset,available FROM balances WHERE user_id=?',[$u['id']])->fetchAll() as $r){
  $balMap[$r['asset']]=bcadd((string)$r['available'],'0',8);
 }
}
$hist=[];
if($u){
 $hist=q('SELECT id,from_asset,to_asset,amount_in,amount_out,rate,status,created_at FROM conversions WHERE user_id=? ORDER BY id DESC LIMIT 30',[$u['id']])->fetchAll();
}
$cfg=convert_settings();
$CV=[
 'auth'=>$u?1:0,
 'csrf'=>csrf(),
 'enabled'=>$cfg['enabled'],
 'assets'=>$assets,
 'bal'=>$balMap,
];
head('Convertir',$u);?>
<h1>Convertir des cryptos</h1>
<?php if(!$cfg['enabled']):?>
<p class="panel err">Les conversions instantanées sont temporairement suspendues par l'administrateur.</p>
<?php endif?>

<div class="cv-grid">
 <section class="panel">
  <div class="cv-head">
   <div>
    <h3 id="cvpair" style="font-size:16px;margin:0">BTC / USDT</h3>
    <div id="cvpx" class="cv-px">–</div>
    <small id="cvchg" class="muted">Chargement du marché…</small>
   </div>
   <div class="seg sm" id="cviv" style="margin:0">
    <button data-v="15m">24 h</button>
    <button data-v="1h" class="on">1 S</button>
    <button data-v="4h">1 M</button>
    <button data-v="1d">1 A</button>
   </div>
  </div>
  <div id="cvchart"></div>
 </section>

 <section class="panel">
  <div class="mh" style="margin-bottom:12px">
   <h3 style="margin:0;font-size:15px">Conversion instantanée</h3>
   <span class="muted" style="font-size:12px" id="cvrate">1 BTC ≈ – USDT</span>
  </div>

  <div class="cv-box">
   <div class="cv-top">
    <span>De</span>
    <span>Disponible : <b id="cvav" style="color:var(--tx)">0</b> <button class="x" type="button" id="cvmx" style="margin-left:6px">Max</button></span>
   </div>
   <div class="cv-row">
    <select id="cvfrom" aria-label="Actif source">
     <?php foreach($assets as $a):?><option value="<?=h($a['symbol'])?>" <?=$a['symbol']=='USDT'?'selected':''?>><?=h($a['symbol'])?></option><?php endforeach?>
    </select>
    <input id="cvin" inputmode="decimal" placeholder="0.00" autocomplete="off">
   </div>
  </div>

  <div class="cv-sw">
   <button type="button" id="cvswap" title="Inverser">⇅</button>
  </div>

  <div class="cv-box">
   <div class="cv-top">
    <span>Vers (vous recevrez)</span>
    <span class="muted" id="cvbalto"></span>
   </div>
   <div class="cv-row">
    <select id="cvto" aria-label="Actif cible">
     <?php foreach($assets as $a):?><option value="<?=h($a['symbol'])?>" <?=$a['symbol']=='BTC'?'selected':''?>><?=h($a['symbol'])?></option><?php endforeach?>
    </select>
    <input id="cvout" readonly placeholder="0.00" value="">
   </div>
  </div>

  <div class="cv-sum">
   <span class="muted">Vous recevrez à la fin</span>
   <b id="cvfinal" class="up">–</b>
  </div>

  <?php if($u):?>
   <button class="btn big" id="cvgo" <?=!$cfg['enabled']?'disabled':''?>>Convertir</button>
  <?php else:?>
   <a class="btn big" href="auth.php">Connexion pour convertir</a>
  <?php endif?>
  <div id="wmsg" class="wmsg" hidden></div>
 </section>
</div>

<?php if($u):?>
<h2>Mes conversions récentes</h2>
<section class="panel scroll">
 <table class="mk">
  <thead><tr><th>Date</th><th>De</th><th>Vers</th><th class="r">Montant envoyé</th><th class="r">Montant reçu</th><th class="r">Taux effectif</th><th>Statut</th></tr></thead>
  <tbody id="cvhist">
  <?php foreach($hist as $r):?>
   <tr>
    <td class="muted"><?=h(substr($r['created_at'],0,16))?></td>
    <td><b><?=h($r['from_asset'])?></b></td>
    <td><b><?=h($r['to_asset'])?></b></td>
    <td class="r"><?=n($r['amount_in'])?> <?=h($r['from_asset'])?></td>
    <td class="r up"><b><?=n($r['amount_out'])?> <?=h($r['to_asset'])?></b></td>
    <td class="r muted">1 <?=h($r['from_asset'])?> ≈ <?=n($r['rate'])?> <?=h($r['to_asset'])?></td>
    <td><span class="bd g">Terminé</span></td>
   </tr>
  <?php endforeach;if(!$hist):?>
   <tr><td colspan="7" class="muted">Aucune conversion effectuée pour le moment.</td></tr>
  <?php endif?>
  </tbody>
 </table>
</section>
<?php endif?>

<script src="https://cdn.jsdelivr.net/npm/lightweight-charts@4.2.0/dist/lightweight-charts.standalone.production.js"></script>
<script src="assets/market.js"></script>
<script>
const CV=<?=json_encode($CV)?>;
const $=s=>document.querySelector(s),$$=s=>[...document.querySelectorAll(s)];
const trimDec=s=>String(s||'0').replace(/(\.\d*?[1-9])0+$/,'$1').replace(/\.0+$/,'');
function toast(m,ok){const t=$('#toast');t.textContent=m;t.className='show '+(ok?'ok':'bad');clearTimeout(t._t);t._t=setTimeout(()=>t.className='',4500)}

let iv='1h',quoteTimer=null,lastOut='';
const chart=LightweightCharts.createChart($('#cvchart'),{
 layout:{background:{color:'#181a20'},textColor:'#848e9c',fontFamily:'IBM Plex Sans,sans-serif'},
 grid:{vertLines:{color:'#20242b'},horzLines:{color:'#20242b'}},
 rightPriceScale:{borderColor:'#2b3139'},
 timeScale:{borderColor:'#2b3139',timeVisible:true,secondsVisible:false},
 autoSize:true
});
const area=chart.addAreaSeries({
 lineColor:'#fcd535',
 topColor:'#fcd53533',
 bottomColor:'#fcd53502',
 lineWidth:2
});
const TZ=-new Date().getTimezoneOffset()*60;

function showMsg(txt,ok){
 const box=$('#wmsg');
 if(box){box.textContent=txt;box.className='wmsg '+(ok?'ok':'bad');box.hidden=false;}
 toast(txt,ok);
}
function clearMsg(){const box=$('#wmsg');if(box)box.hidden=true;}

async function loadChart(){
 const from=$('#cvfrom').value,to=$('#cvto').value;
 const displayBase=from==='USDT'?to:from,displayQuote=from==='USDT'?'USDT':to;
 $('#cvpair').textContent=displayBase+' / '+displayQuote;
 try{
  const limit=iv==='15m'?96:iv==='1h'?168:iv==='4h'?180:365;
  let pts=[];
  if(displayQuote==='USDT'||displayBase==='USDT'){
   const sym=(displayBase==='USDT'?displayQuote:displayBase)+'USDT';
   const kl=await bget(`/api/v3/klines?symbol=${sym}&interval=${iv}&limit=${limit}`);
   pts=kl.map(k=>({time:k[0]/1000+TZ,value:displayBase==='USDT'?1/(+k[4]):+k[4]}));
  }else{
   const [k1,k2]=await Promise.all([
    bget(`/api/v3/klines?symbol=${displayBase}USDT&interval=${iv}&limit=${limit}`),
    bget(`/api/v3/klines?symbol=${displayQuote}USDT&interval=${iv}&limit=${limit}`)
   ]);
   const m2=new Map(k2.map(k=>[k[0],+k[4]]));
   pts=k1.filter(k=>m2.has(k[0])&&m2.get(k[0])>0).map(k=>({time:k[0]/1000+TZ,value:+k[4]/m2.get(k[0])}));
  }
  if(pts.length){
   area.setData(pts);
   chart.timeScale().fitContent();
   const first=pts[0].value,last=pts[pts.length-1].value;
   const ch=(last-first)/first*100;
   const decs=last>=100?2:last>=1?4:6;
   $('#cvpx').textContent=last.toLocaleString('en-US',{minimumFractionDigits:decs,maximumFractionDigits:decs})+' '+displayQuote;
   $('#cvchg').textContent=(ch>=0?'+':'')+ch.toFixed(2)+' % sur la période';
   $('#cvchg').className=ch>=0?'up':'dn';
  }
 }catch(e){
  $('#cvpx').textContent='–';
  $('#cvchg').textContent='Graphique indisponible';
  $('#cvchg').className='muted';
 }
}

function updateBalances(){
 const from=$('#cvfrom').value,to=$('#cvto').value;
 const av=CV.bal[from]||'0',avTo=CV.bal[to]||'0';
 $('#cvav').textContent=CV.auth?(trimDec(av)+' '+from):'–';
 $('#cvbalto').textContent=CV.auth?('Solde : '+trimDec(avTo)+' '+to):'';
}

async function fetchQuote(){
 clearTimeout(quoteTimer);
 const from=$('#cvfrom').value,to=$('#cvto').value;
 const raw=($('#cvin').value||'').replace(',','.').trim();
 if(!raw||!(+raw>0)||from===to){
  $('#cvout').value='';$('#cvfinal').textContent='–';
  if(from===to){$('#cvrate').textContent='Choisissez deux actifs différents';return;}
  // Charger le taux indicatif pour 1 unite
  try{
   const r=await fetch(`api.php?a=convert_quote&from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}&amount=1`);
   const j=await r.json();
   if(!j.error)$('#cvrate').textContent=`1 ${from} ≈ ${trimDec(j.rate)} ${to}`;
  }catch(_){}
  return;
 }
 $('#cvfinal').textContent='Calcul…';
 quoteTimer=setTimeout(async()=>{
  try{
   const r=await fetch(`api.php?a=convert_quote&from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}&amount=${encodeURIComponent(raw)}`);
   const j=await r.json();
   if(j.error)throw new Error(j.error);
   lastOut=trimDec(j.amount_out);
   $('#cvout').value=lastOut;
   $('#cvfinal').textContent=lastOut+' '+to;
   $('#cvfinal').className='up';
   $('#cvrate').textContent=`1 ${from} ≈ ${trimDec(j.rate)} ${to}`;
   clearMsg();
  }catch(e){
   $('#cvout').value='';
   $('#cvfinal').textContent=e.message;
   $('#cvfinal').className='dn';
  }
 },180);
}

$('#cvfrom').onchange=()=>{
 if($('#cvfrom').value===$('#cvto').value){
  const alt=CV.assets.find(a=>a.symbol!==$('#cvfrom').value);
  if(alt)$('#cvto').value=alt.symbol;
 }
 updateBalances();loadChart();fetchQuote();
};
$('#cvto').onchange=()=>{
 if($('#cvto').value===$('#cvfrom').value){
  const alt=CV.assets.find(a=>a.symbol!==$('#cvto').value);
  if(alt)$('#cvfrom').value=alt.symbol;
 }
 updateBalances();loadChart();fetchQuote();
};
$('#cvswap').onclick=()=>{
 const a=$('#cvfrom').value;$('#cvfrom').value=$('#cvto').value;$('#cvto').value=a;
 updateBalances();loadChart();fetchQuote();
};
$('#cvin').oninput=fetchQuote;
$('#cvmx').onclick=()=>{
 if(!CV.auth)return;
 const from=$('#cvfrom').value;
 $('#cvin').value=trimDec(CV.bal[from]||'0');
 fetchQuote();
};
$$('#cviv button').forEach(b=>b.onclick=()=>{
 $$('#cviv button').forEach(x=>x.classList.remove('on'));
 b.classList.add('on');iv=b.dataset.v;loadChart();
});

if($('#cvgo'))$('#cvgo').onclick=async()=>{
 const btn=$('#cvgo');if(btn.disabled)return;
 const from=$('#cvfrom').value,to=$('#cvto').value;
 const amt=($('#cvin').value||'').replace(',','.').trim();
 if(!amt||!(+amt>0)){showMsg('Entrez un montant valide à convertir.',0);return;}
 const orig=btn.textContent;
 btn.disabled=true;btn.textContent='Conversion en cours…';clearMsg();
 try{
  const r=await fetch('api.php?a=convert',{
   method:'POST',
   headers:{'Content-Type':'application/json','X-CSRF':CV.csrf},
   body:JSON.stringify({from,to,amount:amt})
  });
  const j=await r.json();
  if(j.error)throw new Error(j.error);
  showMsg(`Conversion réussie : vous avez reçu ${trimDec(j.amount_out)} ${to} !`,1);
  setTimeout(()=>location.reload(),1400);
 }catch(e){
  showMsg(e.message,0);
  btn.disabled=false;btn.textContent=orig;
 }
};

updateBalances();loadChart();fetchQuote();
</script>
<?php foot();
