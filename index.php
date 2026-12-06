<?php require 'inc/core.php';require 'inc/layout.php';$all=q('SELECT id,base,quote,price_dec pd FROM pairs WHERE active=1')->fetchAll();head('Marchés',me());?>
<section class="hero"><div><h1>Tradez le crypto avec les vrais prix du marché.</h1>
<p class="muted">Bougies et prix en direct, carnet d'ordres, ordres limite, stop-limite et OCO, portefeuille multi-actifs. <?=TEST_MODE?'Environnement de test : les fonds sont fictifs.':'Mode Self-Custody ('.strtoupper(NETWORK_MODE).') : dépôts et retraits on-chain sécurisés par 2FA.'?></p>
<a class="btn big" href="<?=me()?'trade.php':'auth.php?m=register'?>"><?=me()?'Ouvrir le terminal':(TEST_MODE?'Créer un compte test':'Créer un compte')?></a></div>
<div class="panel"><h3>Marchés populaires</h3><table class="mk"><thead><tr><th>Marché</th><th class="r">Dernier prix</th><th class="r">24 h</th><th class="r hide-s">Haut / Bas 24 h</th><th class="r hide-s">Volume (USDT)</th></tr></thead><tbody id="mk"><tr><td colspan="5" class="muted">Connexion aux prix en direct…</td></tr></tbody></table></div></section>
<script>const PAIRS=<?=json_encode($all)?>;</script><script src="assets/market.js"></script>
<script>
const S=PAIRS.map(p=>p.base+p.quote);let prev={};
function r(){document.getElementById('mk').innerHTML=PAIRS.map(p=>{const t=TK[p.base+p.quote];if(!t)return'';const c=(t.c-t.o)/t.o*100;
return `<tr onclick="location='trade.php?pair=${p.id}'"><td><i class="ic">${p.base[0]}</i><b>${p.base}</b><span class="muted">/${p.quote}</span></td><td class="r ${c>=0?'up':'dn'}">${f(t.c,p.pd)}</td><td class="r"><span class="chip ${c>=0?'g':'r'}">${c>=0?'+':''}${c.toFixed(2)}%</span></td><td class="r hide-s muted">${f(t.h,p.pd)} / ${f(t.l,p.pd)}</td><td class="r hide-s">${f(t.q,0)}</td></tr>`}).join('')}
loadTK(S).then(r).catch(()=>document.getElementById('mk').innerHTML='<tr><td colspan="5" class="dn">Prix indisponibles : connexion à Binance impossible.</td></tr>');liveTK(S,r);
</script><?php foot();
