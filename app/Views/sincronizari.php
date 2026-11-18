<?php require_once('header.php'); ?>
<script src="/extern/chart.js"></script>

<div class="container-fluid px-3 pt-2">

  <!-- ================= ACOPERIRE API ================= -->
  <div class="d-flex align-items-center mb-2">
    <h6 class="mb-0 me-3"><i class="fa-solid fa-signal me-1"></i> Acoperire citiri API</h6>
    <div class="btn-group btn-group-sm" role="group">
      <a href="?days=7"  class="btn btn-outline-primary <?= $data['days']==7?'active':'' ?>">7 zile</a>
      <a href="?days=30" class="btn btn-outline-primary <?= $data['days']==30?'active':'' ?>">30 zile</a>
    </div>
    <span class="text-muted small ms-3">Universul = <?= (int)$data['universe'] ?> PODuri (consumatori reali: activi + consum recent)</span>
  </div>

  <div class="row">
    <div class="col-lg-7"><canvas id="covChart" height="120"></canvas></div>
    <div class="col-lg-5">
      <div class="d-flex align-items-center mb-1">
        <span class="small text-muted me-2">Necitite pe ziua:</span>
        <strong class="small"><?= esc($data['day'] ?? '—') ?></strong>
      </div>
      <table class="table table-sm table-hover mb-0">
        <thead class="table-light"><tr><th>Distribuitor</th><th class="text-end">Necitite</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($data['missByDist'] as $m): ?>
          <tr>
            <td class="small"><?= esc($m['dist']) ?></td>
            <td class="text-end"><span class="badge bg-danger"><?= (int)$m['necitite'] ?></span></td>
            <td class="text-end"><a href="#" class="small" onclick="showMissing('<?= esc($data['day']) ?>','<?= (int)$m['distributor_id'] ?>');return false;">listă</a></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$data['missByDist']): ?><tr><td colspan="3" class="text-center text-muted small py-3">Toate PODurile au fost citite în ziua selectată.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <hr class="my-3">

  <!-- ================= API -> customer_daily_readings ================= -->
  <h6 class="mb-2"><i class="fa-solid fa-table-list me-1 text-primary"></i> Import API → customer_daily_readings
    <span class="text-muted small fw-normal">(per-POD, independent de curbe — include PODurile blocate de curbe agregate)</span></h6>
  <div class="row"><div class="col-lg-6">
    <table class="table table-sm table-hover mb-3">
      <thead class="table-light"><tr><th>Sursă</th><th class="text-end">Preluate</th><th class="text-end">Cu probleme</th><th>Ultima zi</th><th></th></tr></thead>
      <tbody>
        <?php $srcName=['deer'=>'DEER','retele'=>'Rețele Electrice']; foreach (($data['cdr'] ?? []) as $c): ?>
        <tr>
          <td class="small"><?= esc($srcName[$c['source']] ?? $c['source']) ?></td>
          <td class="text-end"><span class="badge bg-success"><?= (int)$c['preluate'] ?></span></td>
          <td class="text-end"><?php if((int)$c['probleme']>0): ?><span class="badge bg-danger"><?= (int)$c['probleme'] ?></span><?php else: ?><span class="text-muted">0</span><?php endif; ?></td>
          <td class="small text-muted"><?= esc($c['ultima_zi'] ?? '—') ?></td>
          <td class="text-end"><?php if((int)$c['probleme']>0): ?><a href="#" class="small" onclick="showCdrProblems('<?= esc($c['source']) ?>');return false;">listă</a><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if(empty($data['cdr'])): ?><tr><td colspan="5" class="text-center text-muted small py-3">Încă nu a rulat importul API spre customer_daily.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div></div>

  <hr class="my-3">

  <!-- ================= PODURI FARA CURBA 1:1 ================= -->
  <h6 class="mb-2"><i class="fa-solid fa-triangle-exclamation me-1 text-warning"></i> PODuri nepreluate — fără curbă măsurată 1:1
    <span class="text-muted small fw-normal">(date inconsistente la noi: curbe agregate / doar sintetice / lipsă — importul din API nu le poate scrie 1:1)</span></h6>
  <div class="row"><div class="col-lg-6">
    <table class="table table-sm table-hover mb-0">
      <thead class="table-light"><tr><th>Distribuitor</th><th class="text-end">PODuri fără curbă 1:1</th><th></th></tr></thead>
      <tbody>
        <?php $ncTot=0; foreach ($data['noCurve'] as $m): $ncTot+=(int)$m['n']; ?>
        <tr>
          <td class="small"><?= esc($m['dist']) ?></td>
          <td class="text-end"><span class="badge bg-warning text-dark"><?= (int)$m['n'] ?></span></td>
          <td class="text-end"><a href="#" class="small" onclick="showNoCurve('<?= (int)$m['distributor_id'] ?>');return false;">listă</a></td>
        </tr>
        <?php endforeach; ?>
        <?php if(!$data['noCurve']): ?><tr><td colspan="3" class="text-center text-muted small py-3">Toate PODurile au curbă măsurată 1:1.</td></tr><?php endif; ?>
      </tbody>
      <?php if($data['noCurve']): ?><tfoot><tr class="fw-semibold table-light"><td>Total</td><td class="text-end"><?= $ncTot ?></td><td></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div>

  <hr class="my-3">

  <!-- ================= JURNAL RULARI ================= -->
  <form method="get" class="d-flex align-items-center gap-2 mb-2">
    <h6 class="mb-0 me-2"><i class="fa-solid fa-list-check me-1"></i> Rulări joburi</h6>
    <select name="job" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
      <option value="">— toate —</option>
      <?php foreach ($data['jobs'] as $j): ?>
        <option value="<?= esc($j['job']) ?>" <?= $data['filterJob']===$j['job']?'selected':'' ?>><?= esc($j['job']) ?></option>
      <?php endforeach; ?>
    </select>
    <div class="dropdown ms-auto">
      <button class="btn btn-sm btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown"><i class="fa-solid fa-cloud-arrow-down me-1"></i> Import API</button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><a class="dropdown-item" href="#" onclick="runImport('all');return false;">Ambele (DEER + Rețele)</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item" href="#" onclick="runImport('deer');return false;">Doar DEER <span class="text-muted small">(fereastră 11–23)</span></a></li>
        <li><a class="dropdown-item" href="#" onclick="runImport('retele');return false;">Doar Rețele Electrice</a></li>
      </ul>
    </div>
    <a href="<?= site_url('sincronizari') ?>" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-rotate"></i></a>
  </form>

  <table class="table table-sm table-hover align-middle">
    <thead class="table-light"><tr><th>Job</th><th>Pornit</th><th>Terminat</th><th class="text-end">Durată</th><th class="text-center">Status</th><th>Ce &amp; cât</th><th></th></tr></thead>
    <tbody>
      <?php if (!$data['runs']): ?><tr><td colspan="7" class="text-center text-muted py-4">Nicio rulare încă.</td></tr><?php endif; ?>
      <?php foreach ($data['runs'] as $r):
        $sec=(int)$r['durata_s']; $dur=$sec>=60?floor($sec/60).'m '.($sec%60).'s':$sec.'s';
        $b=$r['status']==='ok'?'success':($r['status']==='fail'?'danger':'secondary'); ?>
      <tr>
        <td class="fw-semibold"><?= esc($r['job']) ?></td>
        <td class="text-nowrap small"><?= esc($r['started_at']) ?></td>
        <td class="text-nowrap small text-muted"><?= esc($r['finished_at'] ?? '—') ?></td>
        <td class="text-end small"><?= $r['finished_at']?$dur:'<span class="text-warning">în curs…</span>' ?></td>
        <td class="text-center"><span class="badge bg-<?= $b ?>"><?= esc($r['status']) ?></span></td>
        <td class="small"><?= esc($r['summary'] ?? '') ?></td>
        <td class="text-end"><a href="#" class="small" onclick="showLog(<?= (int)$r['id'] ?>);return false;"><i class="fa-solid fa-file-lines"></i></a></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<hr class="my-3">
<div class="mb-3">
  <h6 class="mb-2"><i class="fa-solid fa-key me-1 text-secondary"></i> Chei API
    <a href="#" class="small ms-2" onclick="credLoad();return false;"><i class="fa-solid fa-rotate"></i> reîncarcă</a></h6>
  <div id="apiCreds" class="small text-muted">se încarcă…</div>
</div>

<div class="modal fade" id="infoModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header py-2"><h6 class="modal-title" id="infoTitle"></h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="infoBody"></div></div></div></div>

<script>
const COV = <?= json_encode($data['coverage']) ?>;
const UNI = <?= (int)$data['universe'] ?>;
(function(){
  const labels = COV.map(x=>x.d);
  const citite = COV.map(x=>+x.citite);
  const necit  = COV.map(x=>Math.max(0, UNI-(+x.citite)));
  new Chart(document.getElementById('covChart'), {
    type:'bar',
    data:{labels, datasets:[
      {label:'Citite prin API', data:citite, backgroundColor:'#198754'},
      {label:'Necitite',        data:necit,  backgroundColor:'#dc3545'}
    ]},
    options:{responsive:true, scales:{x:{stacked:true},y:{stacked:true, beginAtZero:true}}, plugins:{legend:{position:'bottom'}}}
  });
})();
function modal(title, html){ document.getElementById('infoTitle').textContent=title; document.getElementById('infoBody').innerHTML=html; new bootstrap.Modal(document.getElementById('infoModal')).show(); }
function showLog(id){ fetch('<?= site_url('sincronizari/detail') ?>?id='+id).then(r=>r.text()).then(t=>modal('Log rulare','<pre class="small mb-0" style="white-space:pre-wrap">'+t.replace(/[&<>]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;'}[c]))+'</pre>')); }
function showMissing(day,dist){ fetch('<?= site_url('sincronizari/necitite') ?>?day='+day+'&dist='+dist).then(r=>r.text()).then(t=>modal('PODuri necitite',t)); }
function showNoCurve(dist){ fetch('<?= site_url('sincronizari/nocurve') ?>?dist='+dist).then(r=>r.text()).then(t=>modal('PODuri fără curbă 1:1',t)); }
function showCdrProblems(src){ fetch('<?= site_url('sincronizari/cdrproblems') ?>?src='+src).then(r=>r.text()).then(t=>modal('Probleme customer_daily',t)); }
function runImport(which){
  var et={all:'DEER + Rețele Electrice',deer:'DEER',retele:'Rețele Electrice'}[which]||which;
  if(!confirm('Lansez importul API ('+et+')?')) return;
  fetch('<?= site_url('sincronizari/runimport') ?>?which='+which)
    .then(r=>r.json()).then(j=>{ alert(j.msg); if(j.ok) setTimeout(function(){location.reload();}, 2000); })
    .catch(function(){ alert('Eroare la lansare.'); });
}
function credLoad(){ fetch('<?= site_url('sincronizari/credentials') ?>').then(r=>r.text()).then(t=>{document.getElementById('apiCreds').innerHTML=t;}); }
function credRow(src){ return document.querySelector('#apiCreds tr[data-src="'+src+'"]'); }
function credVals(src){ var r=credRow(src); return {source:src, base_url:r.querySelector('.cr-base').value, username:r.querySelector('.cr-user').value, api_key:r.querySelector('.cr-key').value}; }
function credSet(src,msg,ok){ var el=credRow(src).querySelector('.cr-result'); el.textContent=msg; el.className='cr-result small ms-1 '+(ok?'text-success':'text-danger'); }
function credTest(src,btn){ credSet(src,'se testează…',true); var b=new URLSearchParams(credVals(src));
  fetch('<?= site_url('sincronizari/testcredential') ?>',{method:'POST',body:b}).then(r=>r.json())
    .then(j=>credSet(src,(j.ok?'✓ ':'✗ ')+j.msg,j.ok)).catch(()=>credSet(src,'eroare rețea',false)); }
function credSave(src,btn){ if(!confirm('Salvez cheia pentru '+src+'?')) return; var b=new URLSearchParams(credVals(src));
  fetch('<?= site_url('sincronizari/savecredential') ?>',{method:'POST',body:b}).then(r=>r.json())
    .then(j=>{credSet(src,(j.ok?'✓ ':'✗ ')+j.msg,j.ok); if(j.ok) setTimeout(credLoad,1200);}).catch(()=>credSet(src,'eroare rețea',false)); }
credLoad();
</script>

<?php require_once('footer.php'); ?>
</body></html>
