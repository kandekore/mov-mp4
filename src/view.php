<?php
/** @var string $maxSize  Human-readable max upload size */
/** @var string $formats  Comma-separated allowed formats */
/** @var string $logout   Sign-out link HTML */
/** @var string $csrf     CSRF token for the upload request */
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MOV → MP4 Converter</title>
<style>
  :root{
    --bg:#0f172a; --panel:#1e293b; --panel2:#273449; --border:#334155;
    --text:#e2e8f0; --muted:#94a3b8; --accent:#6366f1; --accent2:#818cf8;
    --ok:#34d399; --err:#f87171;
  }
  *{box-sizing:border-box}
  body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--text);margin:0;min-height:100vh}
  .wrap{max-width:640px;margin:0 auto;padding:2.5rem 1.25rem 4rem}
  header{display:flex;align-items:center;justify-content:space-between;margin-bottom:.5rem}
  h1{font-size:1.5rem;margin:0}
  .sub{color:var(--muted);margin:.25rem 0 1.75rem;font-size:.95rem}
  .logout{color:var(--muted);font-size:.85rem;text-decoration:none;border:1px solid var(--border);padding:.35rem .7rem;border-radius:7px}
  .logout:hover{color:var(--text)}
  .card{background:var(--panel);border:1px solid var(--border);border-radius:16px;padding:1.5rem;box-shadow:0 10px 40px rgba(0,0,0,.3)}
  #drop{border:2px dashed var(--border);border-radius:14px;padding:2.5rem 1rem;text-align:center;cursor:pointer;transition:.15s;background:var(--panel2)}
  #drop.drag{border-color:var(--accent2);background:#2b3a55}
  #drop .big{font-size:2.5rem;line-height:1}
  #drop p{margin:.6rem 0 .2rem;font-weight:600}
  #drop small{color:var(--muted)}
  .file{margin-top:1rem;display:none;align-items:center;gap:.6rem;background:var(--panel2);border:1px solid var(--border);border-radius:10px;padding:.7rem .9rem}
  .file.show{display:flex}
  .file .name{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .file .size{color:var(--muted);font-size:.85rem;margin-left:auto;white-space:nowrap}
  .opts{margin:1.1rem 0;display:flex;align-items:center;gap:.55rem;color:var(--text)}
  .opts input{width:1.1rem;height:1.1rem;accent-color:var(--accent)}
  button.go{width:100%;padding:.85rem;border:0;border-radius:10px;background:var(--accent);color:#fff;font-weight:700;font-size:1rem;cursor:pointer;transition:.15s}
  button.go:hover:not(:disabled){background:var(--accent2)}
  button.go:disabled{opacity:.5;cursor:not-allowed}
  .progress{margin-top:1.5rem;display:none}
  .progress.show{display:block}
  .bar{height:14px;background:var(--panel2);border-radius:99px;overflow:hidden;border:1px solid var(--border)}
  .bar > i{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--accent),var(--accent2));transition:width .4s ease}
  .pstat{display:flex;justify-content:space-between;margin-top:.5rem;font-size:.85rem;color:var(--muted)}
  .result{margin-top:1.5rem;display:none;background:var(--panel2);border:1px solid var(--border);border-radius:12px;padding:1.2rem}
  .result.show{display:block}
  .result h3{margin:0 0 .8rem;color:var(--ok)}
  .grid{display:grid;grid-template-columns:1fr 1fr;gap:.5rem 1rem;font-size:.9rem;margin-bottom:1.1rem}
  .grid .k{color:var(--muted)}
  a.download{display:block;text-align:center;padding:.8rem;background:var(--ok);color:#052e1a;font-weight:700;border-radius:10px;text-decoration:none}
  a.download:hover{filter:brightness(1.05)}
  .again{display:block;text-align:center;margin-top:.8rem;color:var(--muted);text-decoration:none;font-size:.9rem}
  .error{margin-top:1.5rem;display:none;background:#3b1d1d;border:1px solid #7f1d1d;color:#fecaca;border-radius:12px;padding:1rem 1.2rem}
  .error.show{display:block}
  footer{text-align:center;color:var(--muted);font-size:.8rem;margin-top:2rem}
  code{background:var(--panel2);padding:.1rem .35rem;border-radius:5px}
</style>
</head>
<body>
<div class="wrap">
  <header>
    <h1>🎬 MOV → MP4</h1>
    <?= $logout ?>
  </header>
  <p class="sub">Drop a video in and get a web-optimised MP4 (H.264 + AAC, faststart, capped at 1080p).</p>

  <div class="card">
    <div id="drop">
      <div class="big">⬆️</div>
      <p>Drag &amp; drop a video here</p>
      <small>or click to choose &middot; Max <?= htmlspecialchars($maxSize) ?></small>
      <input type="file" id="fileInput" accept="video/*,.mov,.mp4,.m4v,.webm,.avi,.mkv,.mpeg,.mpg,.qt" hidden>
    </div>

    <div class="file" id="fileRow">
      <span>📄</span>
      <span class="name" id="fileName"></span>
      <span class="size" id="fileSize"></span>
    </div>

    <label class="opts">
      <input type="checkbox" id="removeAudio">
      <span>Remove audio track</span>
    </label>

    <button class="go" id="convertBtn" disabled>Convert to MP4</button>

    <div class="progress" id="progress">
      <div class="bar"><i id="barFill"></i></div>
      <div class="pstat"><span id="pmsg">Starting…</span><span id="ppct">0%</span></div>
    </div>

    <div class="result" id="result">
      <h3>✅ Conversion complete</h3>
      <div class="grid">
        <span class="k">Original size</span><span id="rIn"></span>
        <span class="k">Converted size</span><span id="rOut"></span>
        <span class="k">Resolution</span><span id="rRes"></span>
        <span class="k">Duration</span><span id="rDur"></span>
        <span class="k">Audio</span><span id="rAud"></span>
      </div>
      <a class="download" id="dl" href="#">⬇️ Download MP4</a>
      <a class="again" id="again" href="#">Convert another</a>
    </div>

    <div class="error" id="error"></div>
  </div>

  <p class="sub" style="margin-top:1.5rem">Allowed inputs: <?= htmlspecialchars($formats) ?></p>
</div>

<script>
(function(){
  const CSRF = <?= json_encode($csrf) ?>;
  const $ = id => document.getElementById(id);
  const drop = $('drop'), input = $('fileInput'), fileRow = $('fileRow'),
        fileName = $('fileName'), fileSize = $('fileSize'), convertBtn = $('convertBtn'),
        removeAudio = $('removeAudio'), progress = $('progress'), barFill = $('barFill'),
        pmsg = $('pmsg'), ppct = $('ppct'), result = $('result'), errorBox = $('error');
  let file = null, poll = null;

  function human(b){
    if(!b) return '0 B';
    const u=['B','KB','MB','GB','TB']; let i=0, n=b;
    while(n>=1024 && i<u.length-1){n/=1024;i++;}
    return (i? n.toFixed(1): n)+' '+u[i];
  }

  function pick(f){
    if(!f) return;
    file = f;
    fileName.textContent = f.name;
    fileSize.textContent = human(f.size);
    fileRow.classList.add('show');
    convertBtn.disabled = false;
    result.classList.remove('show');
    errorBox.classList.remove('show');
  }

  drop.addEventListener('click', ()=>input.click());
  input.addEventListener('change', e=>pick(e.target.files[0]));
  ['dragover','dragenter'].forEach(ev=>drop.addEventListener(ev,e=>{e.preventDefault();drop.classList.add('drag');}));
  ['dragleave','drop'].forEach(ev=>drop.addEventListener(ev,e=>{e.preventDefault();drop.classList.remove('drag');}));
  drop.addEventListener('drop', e=>pick(e.dataTransfer.files[0]));

  function showError(msg){
    if(poll){clearInterval(poll);poll=null;}
    progress.classList.remove('show');
    errorBox.textContent = '⚠️ ' + msg;
    errorBox.classList.add('show');
    convertBtn.disabled = false;
    convertBtn.textContent = 'Convert to MP4';
  }

  convertBtn.addEventListener('click', ()=>{
    if(!file) return;
    convertBtn.disabled = true;
    convertBtn.textContent = 'Uploading…';
    errorBox.classList.remove('show');
    result.classList.remove('show');
    progress.classList.add('show');
    setBar(0,'Uploading…');

    const fd = new FormData();
    fd.append('file', file);
    fd.append('csrf', CSRF);
    if(removeAudio.checked) fd.append('remove_audio','1');

    const xhr = new XMLHttpRequest();
    xhr.open('POST','/convert');
    xhr.setRequestHeader('X-CSRF-Token', CSRF);
    xhr.upload.onprogress = e=>{
      if(e.lengthComputable){
        const pct = Math.round(e.loaded/e.total*100);
        setBar(Math.min(pct, 99), 'Uploading… '+pct+'%', true);
      }
    };
    xhr.onload = ()=>{
      let data={};
      try{ data = JSON.parse(xhr.responseText); }catch(_){}
      if(xhr.status>=200 && xhr.status<300 && data.job_id){
        convertBtn.textContent = 'Converting…';
        setBar(0,'Queued…');
        startPolling(data.job_id);
      } else {
        showError(data.error || ('Upload failed ('+xhr.status+').'));
      }
    };
    xhr.onerror = ()=>showError('Network error during upload.');
    xhr.send(fd);
  });

  function setBar(pct,msg,upload){
    barFill.style.width = pct+'%';
    ppct.textContent = pct+'%';
    if(msg) pmsg.textContent = msg;
  }

  function startPolling(jobId){
    poll = setInterval(async ()=>{
      try{
        const r = await fetch('/status?job='+jobId);
        const s = await r.json();
        if(s.state==='queued'){ setBar(s.percent||0, s.message||'Queued…'); }
        else if(s.state==='processing'){ setBar(s.percent||0, 'Converting… '); }
        else if(s.state==='done'){
          clearInterval(poll); poll=null;
          setBar(100,'Done');
          showResult(jobId, s);
        }
        else if(s.state==='error'){ showError(s.message || 'Conversion failed.'); }
        else if(s.state==='not_found'){ showError('Job expired or not found.'); }
      }catch(e){ /* transient; keep polling */ }
    }, 1500);
  }

  function showResult(jobId, s){
    $('rIn').textContent  = s.input_size_h || human(s.input_size);
    $('rOut').textContent = s.output_size_h || human(s.output_size);
    $('rRes').textContent = (s.output_width||'?')+' × '+(s.output_height||'?');
    $('rDur').textContent = s.out_duration ? s.out_duration.toFixed(1)+' s' : '—';
    $('rAud').textContent = s.out_has_audio ? 'AAC' : 'None (removed)';
    $('dl').href = s.download_url;
    progress.classList.remove('show');
    result.classList.add('show');
    convertBtn.textContent = 'Convert to MP4';
  }

  $('again').addEventListener('click', e=>{
    e.preventDefault();
    file=null; input.value='';
    fileRow.classList.remove('show');
    result.classList.remove('show');
    convertBtn.disabled = true;
    removeAudio.checked = false;
  });
})();
</script>
</body>
</html>
