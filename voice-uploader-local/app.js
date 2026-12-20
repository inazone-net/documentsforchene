(() => {
  const csrf = document.querySelector('meta[name=csrf]').content;
  const uploaderInput = document.getElementById('uploader');
  const fileInput = document.getElementById('files');
  const list = document.getElementById('list');

  uploaderInput.value = localStorage.getItem('uploader') || '';
  uploaderInput.addEventListener('change', () => localStorage.setItem('uploader', uploaderInput.value.trim()));

  async function api(action, { query = '', json, body } = {}) {
    const res = await fetch(`upload.php?action=${action}${query}`, {
      method: 'POST',
      headers: { 'X-CSRF-Token': csrf, ...(json ? { 'Content-Type': 'application/json' } : {}) },
      body: json ? JSON.stringify(json) : body,
    });
    const text = await res.text();
    let data;
    try {
      data = JSON.parse(text);
    } catch {
      // PHP より手前（WAF やサーバー設定）で止められると、JSON ではなく HTML が返ってくる
      const step = { init: '送信準備', chunk: '送信中', finish: '登録', notify: '通知' }[action] || action;
      const title = (text.match(/<title>([^<]*)<\/title>/i) || [])[1]
        || text.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 60);
      let msg = `サーバーに止められました（${step}・HTTP ${res.status}${title ? '・' + title : ''}）`;
      if (res.status === 403) msg += '。さくらの WAF が原因のことが多いです（README の「うまくいかないとき」参照）';
      data = { error: msg };
    }
    if (!res.ok && !data.error) data.error = `HTTP ${res.status}`;
    data.status = res.status;
    return data;
  }

  function row(file) {
    const div = document.createElement('div');
    div.className = 'item';
    div.innerHTML = `<div class="fname"></div><div class="newname">待機中…</div>
      <div class="info"></div><div class="bar"><div></div></div>`;
    div.querySelector('.fname').textContent = `${file.name}（${(file.size / 1048576).toFixed(1)}MB）`;
    list.prepend(div);
    return {
      el: div,
      set(name, cls = '') { const n = div.querySelector('.newname'); n.textContent = name; n.className = `newname ${cls}`; },
      info(t) { div.querySelector('.info').textContent = t; },
      progress(p) { div.querySelector('.bar > div').style.width = `${Math.round(p * 100)}%`; },
      done() { div.querySelector('.bar').remove(); },
    };
  }

  async function uploadOne(file, ui) {
    const init = await api('init', { json: {
      filename: file.name, size: file.size, lastModified: file.lastModified,
      uploader: uploaderInput.value.trim(),
    } });
    if (init.error) throw new Error(init.error);

    let offset = 0;
    ui.set('送信中…');
    while (offset < file.size) {
      const chunk = file.slice(offset, offset + init.chunkSize);
      let r;
      for (let attempt = 1; ; attempt++) { // 電波が不安定でも数回やり直す
        try {
          r = await api('chunk', { query: `&token=${init.token}&offset=${offset}`, body: chunk });
          if (r.status < 500) break;
        } catch (e) { r = { error: '通信が切れました' }; }
        if (attempt >= 5) break;
        await new Promise(s => setTimeout(s, 2000 * attempt));
      }
      if (r.status === 409 && typeof r.received === 'number') { offset = r.received; continue; }
      if (r.error) throw new Error(r.error);
      offset = r.received;
      ui.progress(offset / file.size);
    }

    ui.set('登録中…');
    const fin = await api('finish', { json: { token: init.token } });
    if (fin.error) throw new Error(fin.error);
    return fin;
  }

  fileInput.addEventListener('change', async () => {
    const files = [...fileInput.files];
    fileInput.value = '';
    if (!files.length) return;
    localStorage.setItem('uploader', uploaderInput.value.trim());

    const done = [];
    const rows = files.map(f => [f, row(f)]);
    for (const [file, ui] of rows) {
      try {
        const r = await uploadOne(file, ui);
        ui.done();
        if (r.duplicate) {
          ui.set(`${r.name}（既にアップ済み）`, 'warn');
        } else {
          ui.set(r.name, 'ok');
          done.push([r.id, ui]);
        }
        ui.info(`録音 ${r.recordedAt}（${r.source}）・長さ ${r.duration}`);
      } catch (e) {
        ui.done();
        ui.set(`失敗: ${e.message}`, 'err');
      }
    }

    // 同じ日の録音が増えると番号が振り直されるので、最後に最新の名前を取り直す
    if (done.length) {
      const res = await fetch(`upload.php?action=status&ids=${done.map(d => d[0]).join(',')}`,
        { method: 'POST', headers: { 'X-CSRF-Token': csrf } });
      const data = await res.json().catch(() => ({}));
      for (const item of data.items || []) {
        const d = done.find(x => x[0] === item.id);
        if (d) d[1].set(item.name, 'ok');
      }
    }
    // まとめて1回だけ通知（Discord / Slack の設定がある場合）
    if (done.length) {
      fetch('upload.php?action=notify', {
        method: 'POST', headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
        body: JSON.stringify({ ids: done.map(d => d[0]) }),
      }).catch(() => {});
    }
  });
})();
