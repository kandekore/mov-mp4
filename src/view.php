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

  .files{margin-top:1rem;display:none;flex-direction:column;gap:.6rem}
  .files.show{display:flex}
  .item{background:var(--panel2);border:1px solid var(--border);border-radius:10px;padding:.7rem .9rem}
  .item .top{display:flex;align-items:center;gap:.6rem}
  .item .name{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .item .size{color:var(--muted);font-size:.85rem;margin-left:auto;white-space:nowrap}
  .item .remove{background:none;border:0;color:var(--muted);cursor:pointer;font-size:1.1rem;line-height:1;padding:0 .2rem}
  .item .remove:hover{color:var(--err)}
  .item .bar{height:8px;background:var(--panel);border-radius:99px;overflow:hidden;border:1px solid var(--border);margin-top:.6rem;display:none}
  .item.active .bar,.item.done .bar{display:block}
  .item .bar > i{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--accent),var(--accent2));transition:width .4s ease}
  .item .stat{display:flex;justify-content:space-between;margin-top:.4rem;font-size:.8rem;color:var(--muted)}
  .item .stat{display:none}
  .item.active .stat,.item.done .stat,.item.error .stat{display:flex}
  .item.done .name{color:var(--ok)}
  .item.error .name{color:var(--err)}
  .item .dl{margin-left:auto;color:var(--ok);text-decoration:none;font-weight:700;font-size:.85rem}
  .item .dl:hover{filter:brightness(1.1)}

  .opts{margin:1.1rem 0;display:flex;align-items:center;gap:.55rem;color:var(--text)}
  .opts input{width:1.1rem;height:1.1rem;accent-color:var(--accent)}
  button.go{width:100%;padding:.85rem;border:0;border-radius:10px;background:var(--accent);color:#fff;font-weight:700;font-size:1rem;cursor:pointer;transition:.15s}
  button.go:hover:not(:disabled){background:var(--accent2)}
  button.go:disabled{opacity:.5;cursor:not-allowed}
  .clearall{display:block;text-align:center;margin-top:.8rem;color:var(--muted);text-decoration:none;font-size:.9rem;background:none;border:0;width:100%;cursor:pointer}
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
  <p class="sub">Drop one or more videos in and get web-optimised MP4s (H.264 + AAC, faststart, capped at 1080p).</p>

  <div class="card">
    <div id="drop">
      <div class="big">⬆️</div>
      <p>Drag &amp; drop videos here</p>
      <small>or click to choose &middot; Max <?= htmlspecialchars($maxSize) ?> each</small>
      <input type="file" id="fileInput" accept="video/*,.mov,.mp4,.m4v,.webm,.avi,.mkv,.mpeg,.mpg,.qt" multiple hidden>
    </div>

    <div class="files" id="files"></div>

    <label class="opts">
      <input type="checkbox" id="removeAudio">
      <span>Remove audio track (applies to all)</span>
    </label>

    <button class="go" id="convertBtn" disabled>Convert to MP4</button>
    <button class="clearall" id="clearAll" style="display:none">Clear list</button>
  </div>

  <p class="sub" style="margin-top:1.5rem">Allowed inputs: <?= htmlspecialchars($formats) ?></p>
</div>

<script>
(function(){
  const CSRF = <?= json_encode($csrf) ?>;
  const $ = id => document.getElementById(id);
  const drop = $('drop'), input = $('fileInput'), filesBox = $('files'),
        convertBtn = $('convertBtn'), clearAll = $('clearAll'), removeAudio = $('removeAudio');

  // Each queue entry: {id, file, el, els:{...}, status, job, poll}
  let queue = [], seq = 0, running = false;

  // Upload in small pieces so no single request trips a server/proxy body-size
  // limit (e.g. ModSecurity's SecRequestBodyLimit), and so a dropped chunk only
  // costs one retry instead of the whole file.
  const CHUNK_BYTES = 4 * 1024 * 1024; // 4 MB
  const MAX_RETRIES = 5;               // per chunk, before giving up
  const sleep = ms => new Promise(r=>setTimeout(r, ms));
  const backoff = a => Math.min(8000, 500 * Math.pow(2, a)); // 0.5s,1s,2s,4s,8s

  function human(b){
    if(!b) return '0 B';
    const u=['B','KB','MB','GB','TB']; let i=0, n=b;
    while(n>=1024 && i<u.length-1){n/=1024;i++;}
    return (i? n.toFixed(1): n)+' '+u[i];
  }

  function render(){
    filesBox.classList.toggle('show', queue.length>0);
    clearAll.style.display = queue.length>0 ? 'block' : 'none';
    const anyPending = queue.some(q=>q.status==='pending');
    convertBtn.disabled = running || !anyPending;
  }

  function addFiles(fileList){
    for(const f of fileList){
      if(!f) continue;
      const id = ++seq;
      const el = document.createElement('div');
      el.className = 'item';
      el.innerHTML =
        '<div class="top">'+
          '<span>📄</span>'+
          '<span class="name"></span>'+
          '<span class="size"></span>'+
          '<a class="dl" style="display:none" href="#">⬇️ Download</a>'+
          '<button class="remove" title="Remove">✕</button>'+
        '</div>'+
        '<div class="bar"><i></i></div>'+
        '<div class="stat"><span class="msg"></span><span class="pct"></span></div>';
      const els = {
        name: el.querySelector('.name'),
        size: el.querySelector('.size'),
        dl:   el.querySelector('.dl'),
        remove: el.querySelector('.remove'),
        fill: el.querySelector('.bar > i'),
        msg:  el.querySelector('.msg'),
        pct:  el.querySelector('.pct'),
      };
      els.name.textContent = f.name;
      els.size.textContent = human(f.size);
      const entry = {id, file:f, el, els, status:'pending', job:null, poll:null};
      els.remove.addEventListener('click', ()=>removeEntry(entry));
      filesBox.appendChild(el);
      queue.push(entry);
    }
    render();
  }

  function removeEntry(entry){
    if(entry.status==='uploading' || entry.status==='converting') return; // can't remove in-flight
    if(entry.poll){clearInterval(entry.poll);entry.poll=null;}
    entry.el.remove();
    queue = queue.filter(q=>q!==entry);
    render();
  }

  function setBar(entry, pct, msg){
    entry.els.fill.style.width = pct+'%';
    entry.els.pct.textContent = pct+'%';
    if(msg) entry.els.msg.textContent = msg;
  }

  drop.addEventListener('click', ()=>input.click());
  input.addEventListener('change', e=>{ addFiles(e.target.files); input.value=''; });
  ['dragover','dragenter'].forEach(ev=>drop.addEventListener(ev,e=>{e.preventDefault();drop.classList.add('drag');}));
  ['dragleave','drop'].forEach(ev=>drop.addEventListener(ev,e=>{e.preventDefault();drop.classList.remove('drag');}));
  drop.addEventListener('drop', e=>{e.preventDefault(); addFiles(e.dataTransfer.files);});

  clearAll.addEventListener('click', ()=>{
    // Remove only entries that aren't currently in-flight.
    queue.slice().forEach(q=>removeEntry(q));
  });

  convertBtn.addEventListener('click', ()=>{ if(!running) runQueue(); });

  // Upload one file at a time; the server converts up to max_concurrent in
  // parallel and queues the rest, so sequential uploads keep bandwidth sane
  // while conversions still overlap server-side.
  async function runQueue(){
    running = true;
    render();
    for(const entry of queue){
      if(entry.status!=='pending') continue;
      try{
        await uploadAndConvert(entry);
      }catch(e){
        markError(entry, (e && e.message) || 'Failed.');
      }
    }
    running = false;
    render();
  }

  function markError(entry, msg){
    if(entry.poll){clearInterval(entry.poll);entry.poll=null;}
    entry.status='error';
    entry.el.classList.remove('active');
    entry.el.classList.add('error');
    entry.els.msg.textContent = '⚠️ '+msg;
    entry.els.pct.textContent = '';
  }

  // POST helper returning {ok,status,data}; never throws.
  async function postJSON(url, body, headers){
    try{
      const r = await fetch(url, {method:'POST', headers:Object.assign({'X-CSRF-Token':CSRF}, headers||{}), body});
      let data={}; try{ data = JSON.parse(await r.text()); }catch(_){}
      return {ok:r.ok, status:r.status, data};
    }catch(e){ return {ok:false, status:0, data:{}}; }
  }

  async function uploadAndConvert(entry){
    entry.status='uploading';
    entry.el.classList.add('active');
    setBar(entry, 0, 'Uploading…');
    render();

    // 1) Open an upload session.
    const initBody = new URLSearchParams({name:entry.file.name, size:String(entry.file.size)});
    if(removeAudio.checked) initBody.set('remove_audio','1');
    const init = await postJSON('/upload/init', initBody.toString(),
      {'Content-Type':'application/x-www-form-urlencoded'});
    if(!init.ok || !init.data.up_id){
      markError(entry, init.data.error || ('Could not start upload ('+init.status+').'));
      return;
    }
    const up = init.data.up_id;
    const total = entry.file.size;

    // 2) Send chunks in order, retrying each and resyncing the offset if the
    //    server says we're out of step (dropped/duplicated chunk).
    let offset = 0;
    while(offset < total){
      const blob = entry.file.slice(offset, Math.min(offset + CHUNK_BYTES, total));
      const next = await sendChunk(entry, up, offset, blob);
      if(next === null){
        markError(entry, 'Upload failed after several retries. Check your connection and try again.');
        return;
      }
      offset = next; // server-confirmed byte count (may jump past a dup chunk)
      const pct = Math.round(offset/total*100);
      setBar(entry, Math.min(pct,99), 'Uploading… '+pct+'%');
    }

    // 3) Assemble + launch the conversion.
    const fin = await postJSON('/upload/finish?up='+encodeURIComponent(up), null);
    if(!fin.ok || !fin.data.job_id){
      markError(entry, fin.data.error || ('Could not finalise upload ('+fin.status+').'));
      return;
    }
    entry.status='converting';
    entry.job = fin.data.job_id;
    setBar(entry, 0, 'Queued…');
    await new Promise(resolve => startPolling(entry, resolve));
  }

  // Send one chunk; returns the server-confirmed offset to continue from, or
  // null after exhausting retries. A 409 carries the server's real offset so we
  // can resume exactly where it got to.
  async function sendChunk(entry, up, offset, blob){
    const url = '/upload/chunk?up='+encodeURIComponent(up)+'&offset='+offset;
    for(let attempt=0; attempt<=MAX_RETRIES; attempt++){
      const res = await postJSON(url, blob, {'Content-Type':'application/octet-stream'});
      if(res.ok && typeof res.data.offset === 'number') return res.data.offset;
      if(res.status === 409 && typeof res.data.offset === 'number') return res.data.offset;
      // Fatal client errors (bad type/size/expired session) — don't retry.
      if(res.status >= 400 && res.status < 500 && res.status !== 408) return null;
      // Network blip or 5xx — back off and retry.
      if(attempt < MAX_RETRIES){
        setBar(entry, Math.round(offset/entry.file.size*100),
          'Connection hiccup — retrying… ('+(attempt+1)+')');
        await sleep(backoff(attempt));
      }
    }
    return null;
  }

  function startPolling(entry, done){
    entry.poll = setInterval(async ()=>{
      try{
        const r = await fetch('/status?job='+entry.job);
        const s = await r.json();
        if(s.state==='queued'){ setBar(entry, s.percent||0, s.message||'Queued…'); }
        else if(s.state==='processing'){ setBar(entry, s.percent||0, 'Converting…'); }
        else if(s.state==='done'){
          clearInterval(entry.poll); entry.poll=null;
          entry.status='done';
          entry.el.classList.remove('active');
          entry.el.classList.add('done');
          setBar(entry, 100, 'Done · '+(s.output_size_h||human(s.output_size)));
          entry.els.remove.style.display='none';
          entry.els.dl.style.display='inline';
          entry.els.dl.href = s.download_url;
          done();
        }
        else if(s.state==='error'){ markError(entry, s.message || 'Conversion failed.'); done(); }
        else if(s.state==='not_found'){ markError(entry, 'Job expired or not found.'); done(); }
      }catch(e){ /* transient; keep polling */ }
    }, 1500);
  }
})();
</script>
</body>
</html>
