<?php require_once('header.php'); ?>

<div class="container-fluid px-3 pt-3" style="max-width:1100px">
  <div class="d-flex align-items-center mb-3">
    <h5 class="mb-0"><i class="fa-solid fa-key me-2 text-secondary"></i>Chei API / Integrări</h5>
    <a href="#" class="small ms-3" onclick="credLoad();return false;"><i class="fa-solid fa-rotate"></i> reîncarcă</a>
  </div>
  <div class="alert alert-light border small py-2">
    Cheile introduse aici se folosesc automat de joburile de import. Lasă câmpul <b>cheie/parolă</b> gol pentru a-l păstra nemodificat.
    Apasă <b>TEST</b> înainte de <b>Salvează</b>. Integrările de import sunt <b>DEER</b> (cheie API) și <b>Rețele Electrice</b> (Kafka).
  </div>
  <div id="apiCreds" class="text-muted small">se încarcă…</div>
</div>

<script>
function credLoad(){ fetch('<?= site_url('CheiApi/list') ?>').then(r=>r.text()).then(t=>{document.getElementById('apiCreds').innerHTML=t;}); }
function credCard(src){ return document.querySelector('#apiCreds .card[data-src="'+src+'"]'); }
function credVal(card,cls){ var el=card.querySelector('.'+cls); return el?el.value:''; }
function credVals(src){
  var c=credCard(src);
  return {source:src,
    base_url: credVal(c,'cr-base'), username: credVal(c,'cr-user'), api_key: credVal(c,'cr-key'),
    x_group: credVal(c,'cr-x-group'), x_topics: credVal(c,'cr-x-topics'), x_env: credVal(c,'cr-x-env')};
}
function credSet(src,msg,ok){ var el=credCard(src).querySelector('.cr-result'); el.textContent=msg; el.className='cr-result small ms-auto '+(ok?'text-success':'text-danger'); }
function credTest(src){ credSet(src,'se testează…',true);
  fetch('<?= site_url('CheiApi/test') ?>',{method:'POST',body:new URLSearchParams(credVals(src))})
    .then(r=>r.json()).then(j=>credSet(src,(j.ok?'✓ ':'✗ ')+j.msg,j.ok)).catch(()=>credSet(src,'eroare rețea',false)); }
function credSave(src){ if(!confirm('Salvez valorile pentru '+src+'?')) return;
  fetch('<?= site_url('CheiApi/save') ?>',{method:'POST',body:new URLSearchParams(credVals(src))})
    .then(r=>r.json()).then(j=>{credSet(src,(j.ok?'✓ ':'✗ ')+j.msg,j.ok); if(j.ok) setTimeout(credLoad,1200);}).catch(()=>credSet(src,'eroare rețea',false)); }
credLoad();
</script>

<?php require_once('footer.php'); ?>
