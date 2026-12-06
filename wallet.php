<?php require 'inc/core.php';require 'inc/layout.php';$u=need();
$b=q('SELECT a.symbol,a.name,COALESCE(b.available,0) av,COALESCE(b.locked,0) lk,(SELECT id FROM pairs WHERE base=a.symbol AND quote="USDT" LIMIT 1) pid FROM assets a LEFT JOIN balances b ON b.asset=a.symbol AND b.user_id=? ORDER BY a.symbol="USDT" DESC,a.symbol',[$u['id']])->fetchAll();
$tx=q('SELECT t.*,n.family,n.explorer_testnet,n.explorer_mainnet FROM transactions t LEFT JOIN networks n ON n.code=t.network WHERE t.user_id=? ORDER BY t.id DESC LIMIT 80',[$u['id']])->fetchAll();
$nets=q('SELECT code,name,family,native_asset,confirmations,explorer_testnet,explorer_mainnet FROM networks WHERE active=1 ORDER BY code')->fetchAll();
$ans=q('SELECT asset,network,is_native,contract_testnet,contract_mainnet,decimals,min_deposit,deposit_fee,min_withdraw,withdraw_fee,auto_gas,max_withdraw_auto,deposit_enabled,withdraw_enabled FROM asset_networks ORDER BY asset,network')->fetchAll();
$netMap=[];foreach($nets as $nr){$netMap[$nr['code']]=['code'=>$nr['code'],'name'=>$nr['name'],'family'=>$nr['family'],'native'=>$nr['native_asset'],'conf'=>(int)$nr['confirmations'],'explorer'=>chain_explorer($nr)];}
$anMap=[];foreach($ans as $a){
 if(!isset($netMap[$a['network']]))continue;
 $anMap[$a['asset']][]=['network'=>$a['network'],'is_native'=>(int)$a['is_native'],'contract'=>is_mainnet()?$a['contract_mainnet']:$a['contract_testnet'],'min_dep'=>n($a['min_deposit']),'dep_fee'=>n($a['deposit_fee']??0),'min_wd'=>n($a['min_withdraw']),'fee'=>n($a['withdraw_fee']),'auto_gas'=>(int)($a['auto_gas']??1),'max_auto'=>n($a['max_withdraw_auto']),'dep'=>(int)$a['deposit_enabled'],'wd'=>(int)$a['withdraw_enabled']];
}
$W=[
 'test'=>TEST_MODE,
 'mode'=>NETWORK_MODE,
 'fee'=>FEE_WITHDRAW,
 'csrf'=>csrf(),
 'totp_on'=>(int)($u['totp_enabled']??0)===1,
 'req_2fa'=>REQUIRE_2FA_WITHDRAW,
 'auto_wd'=>auto_withdraw_enabled(),
 'nets'=>$netMap,
 'an'=>$anMap,
 'addr'=>[],
 'bal'=>[],
];
foreach($b as $r){
 $W['addr'][$r['symbol']]='TEST-'.strtoupper(substr(hash('sha256',$u['id'].$r['symbol'].SECRET),0,32));
 $W['bal'][$r['symbol']]=bcadd((string)$r['av'],'0',8);
}
$st=[
 'completed'=>['Terminé','g'],
 'pending'=>['En attente admin','y'],
 'approved'=>['Approuvé (file)','y'],
 'broadcasting'=>['Envoi en cours','y'],
 'sent'=>['Diffusé (confirmations)','y'],
 'rejected'=>['Rejeté','r'],
 'failed'=>['Échec','r'],
];
head('Portefeuille',$u);?>
<?php if(!TEST_MODE&&REQUIRE_2FA_WITHDRAW&&!$W['totp_on']):?>
<p class="panel" style="border:1px solid var(--ac);margin-bottom:10px">La double authentification (2FA) est requise pour effectuer des retraits réels. <a href="security.php"><b>Activer la 2FA maintenant →</b></a></p>
<?php endif?>
<section class="wh panel">
 <div><small>Solde total estimé <button class="x" id="eye">Masquer</button></small><div class="tot"><b id="tv" class="hv">–</b> <span>USDT</span></div><small class="hv" id="tu"></small></div>
 <div class="wa"><button class="btn" data-m="deposit">Déposer</button><button class="btn ghost" data-m="withdraw">Retirer</button><a class="btn ghost" href="trade.php">Trader</a></div>
</section>
<section class="panel wsec" id="pdep" hidden>
 <h3>Dépôts blockchain en cours de confirmation</h3>
 <div class="scroll"><table class="mk"><thead><tr><th>Réseau</th><th>Actif</th><th class="r">Montant</th><th>Confirmations</th><th>Transaction</th></tr></thead><tbody id="pdepb"></tbody></table></div>
</section>
<section class="panel wsec"><small>Répartition du portefeuille</small><div class="alloc" id="alloc"></div><div class="lg" id="lg"></div></section>
<div class="seg wsec" id="wt"><button data-v="a" class="on">Actifs</button><button data-v="h">Historique</button></div>
<section class="panel" id="pa"><div class="ft"><input type="text" id="sq" placeholder="Rechercher un actif"><label class="ck"><input type="checkbox" id="hz" checked> Masquer les soldes nuls</label></div>
<div class="scroll"><table class="mk"><thead><tr><th>Actif</th><th class="r">Total</th><th class="r hide-s">Disponible</th><th class="r hide-s">En ordres</th><th class="r">Valeur (USDT)</th><th class="r">Actions</th></tr></thead><tbody id="ab">
<?php foreach($b as $r):$t=bcadd((string)$r['av'],(string)$r['lk'],8);$hasNet=TEST_MODE||!empty($anMap[$r['symbol']]);?><tr class="ar" data-s="<?=$r['symbol']?>" data-t="<?=$t?>"><td><i class="ic"><?=$r['symbol'][0]?></i><b><?=$r['symbol']?></b> <span class="muted hide-s"><?=h($r['name'])?></span></td><td class="r hv"><?=n($t)?></td><td class="r hv hide-s"><?=n($r['av'])?></td><td class="r hv hide-s"><?=n($r['lk'])?></td><td class="r hv v">–</td>
<td class="r"><?php if($hasNet):?><a class="lk" href="#" data-m="deposit" data-a="<?=$r['symbol']?>">Déposer</a><a class="lk" href="#" data-m="withdraw" data-a="<?=$r['symbol']?>">Retirer</a><?php else:?><span class="muted" style="font-size:11px;margin-right:8px">Réseau bientôt</span><?php endif?><?php if($r['pid']):?><a class="lk" href="trade.php?pair=<?=$r['pid']?>">Trader</a><?php endif?></td></tr><?php endforeach?></tbody></table></div></section>
<section class="panel" id="ph" hidden><div class="seg sm" id="hf"><button data-v="" class="on">Tout</button><button data-v="deposit">Dépôts</button><button data-v="withdraw">Retraits</button></div><div class="scroll"><table class="mk"><thead><tr><th>Date</th><th>Type</th><th>Actif</th><th>Réseau</th><th class="r">Montant</th><th class="r hide-s">Frais</th><th>Statut</th><th class="hide-s">TxID / Adresse</th></tr></thead><tbody>
<?php foreach($tx as $t):$s=$st[$t['status']]??[$t['status'],'y'];$exp=$t['txid']&&$t['network']?chain_tx_url($t,$t['txid']):'';?><tr data-ty="<?=$t['type']?>"><td class="muted"><?=h(substr($t['created_at'],0,16))?></td><td><?=$t['type']=='deposit'?'Dépôt':'Retrait'?></td><td><b><?=$t['asset']?></b></td><td class="muted"><?=h($t['network']?:'–')?></td><td class="r"><?=n($t['amount'])?></td><td class="r hide-s"><?=n($t['fee'])?></td><td><span class="bd <?=$s[1]?>" title="<?=h($t['error_msg']??'')?>"><?=$s[0]?></span></td><td class="muted hide-s"><?php if($exp):?><a href="<?=h($exp)?>" target="_blank" rel="noopener"><?=h(substr($t['txid'],0,14))?>…</a><?php else:?><?=h(substr($t['address'],0,22))?><?=strlen($t['address'])>22?'…':''?><?php endif?></td></tr><?php endforeach;if(!$tx):?><tr><td colspan="8" class="muted">Aucune opération pour le moment.</td></tr><?php endif?></tbody></table></div></section>
<div class="modal" id="wm" hidden></div>
<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js"></script>
<script>const W=<?=json_encode($W)?>;</script><script src="assets/market.js"></script><script>
const $=s=>document.querySelector(s),$$=s=>[...document.querySelectorAll(s)],trimDec=s=>String(s||'0').replace(/(\.\d*?[1-9])0+$/,'$1').replace(/\.0+$/,'');
function toast(m,ok){const t=$('#toast');t.textContent=m;t.className='show '+(ok?'ok':'bad');clearTimeout(t._t);t._t=setTimeout(()=>t.className='',4500)}
/* valeur estimée au prix Binance + répartition */
(async()=>{try{const S=[...new Set($$('.ar').map(e=>e.dataset.s).filter(s=>s!='USDT'))].map(s=>s+'USDT');const j=await bget('/api/v3/ticker/price?symbols='+encodeURIComponent(JSON.stringify(S)));const P={USDT:1};j.forEach(x=>P[x.symbol.replace('USDT','')]=+x.price);
 let tot=0;const parts=[];$$('.ar').forEach(e=>{const v=(P[e.dataset.s]||0)*(+e.dataset.t);e.dataset.v=v;tot+=v;e.querySelector('.v').textContent=f(v,2);if(v>0)parts.push([e.dataset.s,v])});
 $('#tv').textContent=f(tot,2);$('#tu').textContent='≈ $'+f(tot,2);parts.sort((a,b)=>b[1]-a[1]);const col=['#fcd535','#0ecb81','#4c9aff','#eb40b5','#8b5cf6','#f59e0b','#2dd4bf','#f6465d'];
 $('#alloc').innerHTML=parts.map((p,i)=>`<span title="${p[0]}" style="width:${p[1]/tot*100}%;background:${col[i%8]}"></span>`).join('');
 $('#lg').innerHTML=parts.slice(0,8).map((p,i)=>`<span><i style="background:${col[i%8]}"></i>${p[0]} ${(p[1]/tot*100).toFixed(1)}%</span>`).join('')||'Aucun actif. Faites un premier dépôt.'}catch(e){$('#tv').textContent='–';$('#tu').textContent='Prix indisponibles (Binance injoignable)'}})();
/* dépôts blockchain en cours de confirmation */
async function pollPending(){if(W.test)return;try{const r=await fetch('api.php?a=deposits_pending');const rows=await r.json();if(!Array.isArray(rows)||!rows.length){$('#pdep').hidden=true;return}
 $('#pdep').hidden=false;$('#pdepb').innerHTML=rows.map(d=>`<tr><td><span class="bd y">${d.network}</span></td><td><b>${d.asset}</b></td><td class="r">${trimDec(d.amount)}</td><td>${d.confirmations} / ${d.req_conf}</td><td><a href="${d.explorer}" target="_blank" rel="noopener">${d.txid.slice(0,14)}…</a></td></tr>`).join('')}catch(e){}}
pollPending();setInterval(pollPending,10000);
/* filtres */
function flt(){const s=$('#sq').value.toUpperCase(),z=$('#hz').checked;$$('.ar').forEach(e=>e.hidden=!e.dataset.s.includes(s)||(z&&!(+e.dataset.t)))}
$('#sq').oninput=$('#hz').onchange=flt;flt();
$('#eye').onclick=()=>{document.body.classList.toggle('hid');$('#eye').textContent=document.body.classList.contains('hid')?'Afficher':'Masquer'};
$$('#wt button').forEach(b=>b.onclick=()=>{$$('#wt button').forEach(x=>x.classList.toggle('on',x==b));$('#pa').hidden=b.dataset.v!='a';$('#ph').hidden=b.dataset.v!='h'});
$$('#hf button').forEach(b=>b.onclick=()=>{$$('#hf button').forEach(x=>x.classList.toggle('on',x==b));$$('#ph tbody tr[data-ty]').forEach(r=>r.hidden=b.dataset.v&&r.dataset.ty!=b.dataset.v)});
/* dépôt / retrait multi-réseaux */
let mm='deposit',as='USDT',net='';
function availSyms(){return W.test?Object.keys(W.bal):Object.keys(W.bal).filter(s=>(W.an[s]||[]).length>0)}
function netsFor(sym,mode){return (W.an[sym]||[]).filter(x=>mode=='deposit'?x.dep:x.wd)}
async function fetchAddr(sym,nCode){
 const box=$('#adrbox');if(!box)return;
 box.innerHTML='<p class="muted">Génération / récupération de votre adresse…</p>';
 try{
  const r=await fetch('api.php?a=deposit_address',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':W.csrf},body:JSON.stringify({asset:sym,network:nCode})});
  const j=await r.json();if(j.error)throw new Error(j.error);
  const an=netsFor(sym,'deposit').find(x=>x.network===nCode)||{};
  box.innerHTML=`<label>Votre adresse de dépôt (${sym} · ${j.net_name})<div class="in"><input readonly id="adr" value="${j.address}"><button class="x" id="cp" type="button">Copier</button></div></label>
  <div id="dqr" style="display:inline-block;background:#fff;padding:8px;border-radius:6px;margin:10px 0"></div>
  <div class="row"><span class="muted">Mode réseau</span><b class="${j.mode=='mainnet'?'up':'dn'}">${j.mode.toUpperCase()}</b></div>
  <div class="row"><span class="muted">Dépôt minimum</span><b>${an.min_dep||j.min_deposit} ${sym}</b></div>
  <div class="row"><span class="muted">Frais réseau dépôt ${j.auto_gas?'(gas réel)':''}</span><b>${trimDec(j.deposit_fee||an.dep_fee||'0')} ${sym}</b></div>
  <div class="row"><span class="muted">Confirmations requises</span><b>${j.confirmations} blocs</b></div>
  ${an.contract?`<p class="muted" style="font-size:11px;word-break:break-all;margin-top:8px">Contrat token : <code>${an.contract}</code></p>`:''}
  <p class="muted" style="margin-top:8px">Envoyez <b>uniquement du ${sym} sur ${j.net_name}</b>. Les frais de gas réels du réseau au moment de la confirmation sont déduits lors du crédit.</p>`;
  if(window.qrcode){const q=qrcode(0,'M');q.addData(j.address);q.make();$('#dqr').innerHTML=q.createSvgTag({cellSize:3,margin:2});}
  $('#cp').onclick=()=>{navigator.clipboard&&navigator.clipboard.writeText($('#adr').value);toast('Adresse copiée',1)};
 }catch(e){box.innerHTML=`<p class="err">${e.message}</p>`}
}
function draw(){
 const m=$('#wm'),syms=availSyms();if(!syms.includes(as))as=syms[0]||'USDT';
 const opts=syms.map(s=>`<option ${s==as?'selected':''}>${s}</option>`).join('');
 const list=netsFor(as,mm);if(!list.find(x=>x.network===net))net=list[0]?list[0].network:'';
 const curAn=list.find(x=>x.network===net)||null;
 const netSel=W.test?'':`<label>Réseau blockchain<select id="nt">${list.length?list.map(x=>`<option value="${x.network}" ${x.network==net?'selected':''}>${W.nets[x.network].name} (${x.network})</option>`).join(''):'<option value="">Aucun réseau actif</option>'}</select></label>`;
 let body='';
 if(mm=='deposit'){
  if(W.test){
   body=`<label>Adresse de dépôt (${as})<div class="in"><input readonly id="adr" value="${W.addr[as]}"><button class="x" id="cp" type="button">Copier</button></div></label><p class="muted">Mode test : crédit fictif instantané.</p><label>Montant à créditer (test)<input id="am" inputmode="decimal" placeholder="0.00"></label><button class="btn big" id="go">Créditer mon compte</button><div id="wmsg" class="wmsg" hidden></div>`;
  }else{
   body=`${netSel}<div id="adrbox" style="margin-top:10px"></div>`;
  }
 }else{
  const feeVal=W.test?null:(curAn?curAn.fee:'0');
  const minVal=W.test?'0':(curAn?curAn.min_wd:'0');
  const totpField=(!W.test&&(W.totp_on||W.req_2fa))?`<label>Code 2FA (6 chiffres)<input id="tp" inputmode="numeric" maxlength="6" placeholder="123456"></label>${!W.totp_on?'<p class="err" style="font-size:12px">2FA requise : <a href="security.php">activer la 2FA</a> avant de retirer.</p>':''}`:'';
  const addrPh={evm:'0x...',tron:'T...',utxo:W.mode=='mainnet'?'bc1...':'tb1...',sol:'Adresse Solana Base58'}[(W.nets[net]||{}).family||'evm']||'0x...';
  body=`${netSel}<label>Adresse de destination (${net||'EVM'})<input id="ad" placeholder="${addrPh}"></label>
  <label>Montant<div class="in"><input id="am" inputmode="decimal" placeholder="0.00"><i>${as}</i><button class="x" id="mx" type="button">Max</button></div></label>
  <div class="row"><span class="muted">Disponible</span><b>${trimDec(W.bal[as])} ${as}</b></div>
  ${!W.test&&curAn?`<div class="row"><span class="muted">Minimum retrait</span><b>${minVal} ${as}</b></div><div class="row"><span class="muted">Frais réseau ${curAn.auto_gas?'(gas réel)':''}</span><b id="fn">${feeVal} ${as}</b></div>`:''}
  <div class="row"><span class="muted">Commission plateforme (${(W.fee*100).toFixed(2)} %)</span><b id="fp">0 ${as}</b></div>
  <div class="row"><span class="muted">Total des frais</span><b id="fe">${W.test?'0':(feeVal+' '+as)}</b></div>
  <div class="row"><span class="muted">Vous recevrez</span><b id="rc">0 ${as}</b></div>
  ${totpField}
  <button class="btn big" id="go" ${(!W.test&&!curAn)?'disabled':''}>Demander le retrait</button>
  <div id="wmsg" class="wmsg" hidden></div>
  <p class="muted">${(!W.test&&W.auto_wd&&curAn)?`Envoi automatique 24h/24 jusqu'à <b>${curAn.max_auto} ${as}</b>. Au-delà, validation manuelle de sécurité.`:'Les fonds sont bloqués immédiatement. Après validation admin, la transaction est diffusée sur la blockchain.'}</p>`;
 }
 m.innerHTML=`<div class="mc panel"><div class="mh"><div class="seg"><button data-t="deposit" class="${mm=='deposit'?'on':''}">Dépôt</button><button data-t="withdraw" class="${mm=='withdraw'?'on':''}">Retrait</button></div><button class="x" id="mx2">✕</button></div><label>Actif<select id="as">${opts}</select></label>${body}</div>`;
 m.hidden=false;
 $('#mx2').onclick=()=>m.hidden=true;m.onclick=e=>{if(e.target==m)m.hidden=true};
 $$('#wm [data-t]').forEach(b=>b.onclick=()=>{mm=b.dataset.t;draw()});
 $('#as').onchange=e=>{as=e.target.value;net='';draw()};
 if($('#nt'))$('#nt').onchange=e=>{net=e.target.value;draw()};
 if(mm=='deposit'&&!W.test&&net)fetchAddr(as,net);
 if($('#cp'))$('#cp').onclick=()=>{navigator.clipboard&&navigator.clipboard.writeText($('#adr').value);toast('Adresse copiée',1)};
 const am=$('#am');
 if(mm=='withdraw'&&am){
  const calc=()=>{const v=parseFloat((am.value||'').replace(',','.'))||0;
   const fn=W.test?0:(curAn?parseFloat(curAn.fee):0);
   const fp=v*W.fee;
   const fe=fn+fp;
   if($('#fn'))$('#fn').textContent=trimDec(fn.toFixed(8))+' '+as;
   if($('#fp'))$('#fp').textContent=trimDec(fp.toFixed(8))+' '+as;
   $('#fe').textContent=trimDec(fe.toFixed(8))+' '+as;
   $('#rc').textContent=trimDec(Math.max(0,v-fe).toFixed(8))+' '+as;};
  am.oninput=calc;
  $('#mx').onclick=()=>{am.value=trimDec(W.bal[as]);calc()};
 }
 const showMsg=(txt,ok)=>{const box=$('#wmsg');if(box){box.textContent=txt;box.className='wmsg '+(ok?'ok':'bad');box.hidden=false;box.scrollIntoView({block:'nearest',behavior:'smooth'});}toast(txt,ok);};
 if($('#go'))$('#go').onclick=async()=>{
  const btn=$('#go');if(btn.disabled)return;
  const origTxt=btn.textContent;
  btn.disabled=true;btn.textContent='Traitement…';
  if($('#wmsg'))$('#wmsg').hidden=true;
  try{
   const payload={asset:as,network:net,amount:(am.value||'').replace(',','.').trim(),address:mm=='withdraw'?$('#ad').value.trim():'',totp:$('#tp')?$('#tp').value.trim():''};
   const r=await fetch('api.php?a='+mm,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':W.csrf},body:JSON.stringify(payload)});
   const j=await r.json();if(j.error)throw new Error(j.error);
   showMsg(mm=='deposit'?'Dépôt effectué':(j.auto?'Retrait approuvé automatiquement : envoi sur la blockchain en cours !':'Demande de retrait envoyée (validation manuelle requise)'),1);
   setTimeout(()=>location.reload(),1500);
  }catch(e){showMsg(e.message,0);btn.disabled=false;btn.textContent=origTxt;}
 };
}
document.addEventListener('click',e=>{const a=e.target.closest('[data-m]');if(!a||a.closest('#wm'))return;e.preventDefault();mm=a.dataset.m;as=a.dataset.a||as;draw()});
</script><?php foot();
