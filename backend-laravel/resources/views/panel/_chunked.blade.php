{{--
  Files are sent in 1 MB pieces before the form is submitted (see App\Support\ChunkedUploads), so a host's low
  upload_max_filesize or an unwritable PHP temp folder can no longer make an upload fail. Each piece is a raw
  request body; the form then carries "<field>__upload" tokens instead of the files. Without JavaScript the form
  still submits the files the ordinary way.
--}}
<div id="upbox" style="display:none;position:fixed;inset:0;z-index:50;background:rgba(0,0,0,.35);align-items:center;justify-content:center">
  <div class="card" style="width:min(420px,90vw);margin:0">
    <b id="upname">در حال بارگذاری…</b>
    <div style="height:10px;border-radius:99px;background:var(--soft);margin:14px 0 8px;overflow:hidden"><div id="upbar" style="height:100%;width:0;background:var(--accent);transition:width .2s"></div></div>
    <div class="muted" id="upnote" style="font-size:13px">لطفاً صفحه را نبندید.</div>
  </div>
</div>
<script>
(() => {
  const CHUNK = 1024 * 1024;
  const endpoint = @json(route('panel.uploads.chunk'));
  const box = document.getElementById('upbox'), bar = document.getElementById('upbar'), nameEl = document.getElementById('upname'), note = document.getElementById('upnote');
  const token = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
  const sleep = ms => new Promise(r => setTimeout(r, ms));

  async function send(file, csrf, onProgress) {
    const id = token(), total = Math.max(1, Math.ceil(file.size / CHUNK));
    for (let i = 0; i < total; i++) {
      const piece = file.slice(i * CHUNK, Math.min(file.size, (i + 1) * CHUNK));
      const url = `${endpoint}?token=${id}&index=${i}&total=${total}&name=${encodeURIComponent(file.name)}`;
      for (let attempt = 1; ; attempt++) { // a dropped connection is retried a few times
        try {
          const res = await fetch(url, { method: 'POST', body: piece, credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'Content-Type': 'application/octet-stream' } });
          if (res.ok) break;
          const err = await res.json().catch(() => ({}));
          if (res.status < 500 || attempt >= 4) throw new Error(err.message || ('HTTP ' + res.status));
        } catch (e) {
          if (attempt >= 4) throw e;
        }
        await sleep(800 * attempt);
      }
      onProgress((i + 1) / total);
    }
    return id;
  }

  document.querySelectorAll('form[enctype="multipart/form-data"]').forEach(form => {
    form.addEventListener('submit', async ev => {
      const inputs = [...form.querySelectorAll('input[type=file]')].filter(i => i.name && i.files && i.files.length);
      if (!inputs.length || form.dataset.sending) return;
      ev.preventDefault();
      form.dataset.sending = '1';
      const csrf = (form.querySelector('input[name=_token]') || {}).value || '';
      const files = inputs.flatMap(input => [...input.files].map(file => ({ input, file })));
      const totalBytes = files.reduce((n, f) => n + f.file.size, 0) || 1;
      let done = 0;
      box.style.display = 'flex';
      try {
        for (const { input, file } of files) {
          nameEl.textContent = 'در حال بارگذاری «' + file.name + '»';
          const id = await send(file, csrf, p => { bar.style.width = Math.round((done + p * file.size) / totalBytes * 100) + '%'; });
          done += file.size;
          const hidden = document.createElement('input');
          hidden.type = 'hidden';
          hidden.name = input.name.endsWith('[]') ? input.name.slice(0, -2) + '__upload[]' : input.name + '__upload';
          hidden.value = id;
          form.appendChild(hidden);
        }
        inputs.forEach(i => { i.removeAttribute('required'); i.name = ''; }); // the pieces replace the files
        note.textContent = 'بارگذاری تمام شد؛ در حال ذخیره…';
        HTMLFormElement.prototype.submit.call(form);
      } catch (e) {
        box.style.display = 'none';
        delete form.dataset.sending;
        alert('بارگذاری انجام نشد: ' + e.message);
      }
    });
  });
})();
</script>
