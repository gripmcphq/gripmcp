/* GripMCP: hosted image upload page. Reads window.GRIPMCP_UPLOAD. */
(function () {
  var cfg = window.GRIPMCP_UPLOAD || {};
  var token = (location.hash || '').replace(/^#/, '');
  var picked = [], busy = false, expired = false;
  var el = function (id) { return document.getElementById(id); };
  // Words in the site's language (window.GRIPMCP_UPLOAD.i18n), English when missing.
  var words = cfg.i18n || {};
  function t(key, fallback) {
    var args = Array.prototype.slice.call(arguments, 2), next = 0;
    return String(words[key] || fallback).replace(/%(?:(\d+)\$)?[sd]/g, function (m, pos) {
      return String(pos ? args[pos - 1] : args[next++]);
    });
  }

  if (cfg.logoUrl) {
    el('logo').src = cfg.logoUrl;
    el('logoDark').src = cfg.logoDarkUrl || cfg.logoUrl;
  }
  if (cfg.siteName) el('site').textContent = cfg.siteName;

  function human(n) {
    if (n < 1024) return n + ' B';
    if (n < 1048576) return Math.round(n / 1024) + ' KB';
    return (n / 1048576).toFixed(1) + ' MB';
  }

  var bits = [t('imagesOnly', 'Images only')];
  if (cfg.maxBytes) bits.push(t('upToEach', 'up to %s each', human(cfg.maxBytes)));
  if (cfg.maxFiles) bits.push(t('upToFiles', 'up to %d files', cfg.maxFiles));
  el('limits').textContent = bits.join(' · ');

  function note(text, kind) {
    var n = el('note');
    n.textContent = text || '';
    n.className = 'note ' + (kind || '');
    n.hidden = !text;
  }

  function add(files) {
    var max = cfg.maxFiles || 10;
    var skipped = [];
    for (var i = 0; i < files.length; i++) {
      var f = files[i];
      if (picked.length >= max) { note(t('tooMany', 'Only %d images can go in one upload.', max), 'err'); break; }
      // Some browsers give no type for a photo they do not know (an iPhone
      // HEIC on Windows): its name decides, and the site checks the content.
      if (f.type.indexOf('image/') !== 0 && !(f.type === '' && /\.(jpe?g|png|gif|webp|avif|heic|heif|bmp|tiff?)$/i.test(f.name))) {
        skipped.push(f.name);
        continue;
      }
      if (cfg.maxBytes && f.size > cfg.maxBytes) {
        picked.push({ file: f, state: 'err', note: t('overLimit', 'Over the %s limit', human(cfg.maxBytes)) });
        continue;
      }
      picked.push({ file: f, state: 'ready', note: human(f.size), pct: 0 });
    }
    if (skipped.length) note(t('skipped', 'Not added: %s (only image files can be uploaded here).', skipped.join(', ')), 'err');
    paint();
  }

  function paint() {
    var list = el('list');
    list.innerHTML = '';

    picked.forEach(function (p, idx) {
      var li = document.createElement('li');
      li.className = 'item';

      var img = document.createElement('img');
      img.className = 'thumb';
      img.alt = '';

      var meta = document.createElement('div');
      meta.className = 'meta';

      var nm = document.createElement('div');
      nm.className = 'name';
      nm.textContent = p.file.name;

      var st = document.createElement('div');
      st.className = 'state' + (p.state === 'done' ? ' ok' : p.state === 'err' ? ' err' : '');
      st.textContent =
        p.state === 'done' ? t('uploaded', 'Uploaded')
        : p.state === 'sending' ? t('uploading', 'Uploading…')
        : p.state === 'err' ? (p.note || t('failed', 'Failed'))
        : p.note;

      var bar = document.createElement('div');
      bar.className = 'bar' + (p.state === 'sending' ? ' on' : '');
      var fill = document.createElement('i');
      fill.style.width = (p.pct || 0) + '%';
      bar.appendChild(fill);

      meta.appendChild(nm);
      meta.appendChild(st);
      meta.appendChild(bar);
      li.appendChild(img);
      li.appendChild(meta);

      if (!busy && p.state !== 'done') {
        var rm = document.createElement('button');
        rm.className = 'rm';
        rm.type = 'button';
        rm.setAttribute('aria-label', t('remove', 'Remove %s', p.file.name));
        rm.textContent = '×';
        rm.addEventListener('click', function () { picked.splice(idx, 1); paint(); });
        li.appendChild(rm);
      }

      list.appendChild(li);

      var r = new FileReader();
      r.onload = function (e) { img.src = e.target.result; };
      r.readAsDataURL(p.file);
    });

    var queued = picked.filter(function (p) { return p.state === 'ready'; }).length;
    var btn = el('send');
    btn.disabled = busy || queued === 0;
    btn.textContent = busy ? t('uploading', 'Uploading…') : queued > 1 ? t('uploadMany', 'Upload %d images', queued) : t('upload', 'Upload');
  }

  el('input').addEventListener('change', function (e) { add(e.target.files); e.target.value = ''; });

  ['dragenter', 'dragover'].forEach(function (ev) {
    el('drop').addEventListener(ev, function (e) { e.preventDefault(); el('drop').classList.add('over'); });
  });
  ['dragleave', 'drop'].forEach(function (ev) {
    el('drop').addEventListener(ev, function (e) { e.preventDefault(); el('drop').classList.remove('over'); });
  });
  el('drop').addEventListener('drop', function (e) {
    if (e.dataTransfer && e.dataTransfer.files) add(e.dataTransfer.files);
  });

  function upload(p) {
    return new Promise(function (resolve) {
      p.state = 'sending';
      p.pct = 0;
      paint();

      // The token goes in the form, as the chat panel sends it: one way
      // for both, and never in the address.
      var fd = new FormData();
      fd.append('u', cfg.uploadId);
      fd.append('t', token);
      fd.append('file', p.file, p.file.name);

      var xhr = new XMLHttpRequest();
      xhr.open('POST', cfg.actionUrl + '?action=' + encodeURIComponent(cfg.action), true);

      if (xhr.upload) {
        xhr.upload.onprogress = function (e) {
          if (!e.lengthComputable) return;
          p.pct = Math.round((e.loaded / e.total) * 100);
          paint();
        };
      }

      xhr.onload = function () {
        var ok = false, msg = t('uploadFailed', 'Upload failed');
        try {
          var j = JSON.parse(xhr.responseText);
          ok = xhr.status >= 200 && xhr.status < 300 && j && j.success;
          if (!ok && j && j.data && j.data.message) msg = j.data.message;
        } catch (e) {}
        // 403: the link is not valid (any more); 410: it ran out while saving.
        if (!ok && (xhr.status === 403 || xhr.status === 410)) expired = true;
        p.state = ok ? 'done' : 'err';
        p.note = ok ? '' : msg;
        paint();
        resolve();
      };

      xhr.onerror = function () {
        p.state = 'err';
        p.note = t('network', 'Network error — check your connection and try again.');
        paint();
        resolve();
      };

      xhr.send(fd);
    });
  }

  // Tell the site this batch is all sent, so the chat panel, which watches
  // the upload, gets the images added now rather than mid-batch. Best
  // effort: without it the panel waits for the count to stop changing.
  function settle() {
    if (!cfg.statusAction) return;
    var fd = new FormData();
    fd.append('u', cfg.uploadId);
    fd.append('t', token);
    fd.append('settled', '1');
    try {
      fetch(cfg.actionUrl + '?action=' + encodeURIComponent(cfg.statusAction), { method: 'POST', body: fd, credentials: 'omit', keepalive: true }).catch(function () {});
    } catch (e) {}
  }

  el('send').addEventListener('click', function () {
    if (busy) return;
    if (!token) {
      note(t('noToken', 'This link is missing its security token. Ask your assistant for a fresh upload link.'), 'err');
      return;
    }

    busy = true;
    note('', '');
    paint();

    var queue = picked.filter(function (p) { return p.state === 'ready'; });

    (function next(i) {
      if (i >= queue.length) {
        busy = false;
        paint();
        // The note is about this upload: a file that failed now must not
        // leave an earlier batch's "uploaded" message standing.
        var failed = queue.filter(function (p) { return p.state === 'err'; });
        var done = picked.filter(function (p) { return p.state === 'done'; }).length;
        if (done && !expired) settle();
        if (expired) {
          note(t('expired', 'This upload link is no longer valid, so no more images can be added here. Ask your assistant for a new upload link if you need one.'), 'err');
        } else if (failed.length) {
          var why = (failed[0].note || t('uploadFailed', 'Upload failed')).replace(/[.\s]+$/, '');
          note(
            (failed.length === queue.length
              ? (failed.length === 1 ? t('oneFailed', 'The image was not uploaded: %s.', why) : t('allFailed', 'None of the images were uploaded: %s.', why))
              : t('someFailed', '%1$d of %2$d images were not uploaded (see the list).', failed.length, queue.length)) +
            (done ? ' ' + (done === 1 ? t('restOne', '1 image is uploaded. Your assistant adds it to your library: if its chat panel does not tell it, go back and say you are done.') : t('restMany', '%d images are uploaded. Your assistant adds them to your library: if its chat panel does not tell it, go back and say you are done.', done)) : ''),
            'err'
          );
        } else if (done) {
          note(done === 1 ? t('doneOne', '1 image uploaded. Your assistant adds it to your library: if its chat panel does not tell it, go back and say you are done.') : t('doneMany', '%d images uploaded. Your assistant adds them to your library: if its chat panel does not tell it, go back and say you are done.', done), 'ok');
        }
        return;
      }
      upload(queue[i]).then(function () { next(i + 1); });
    })(0);
  });
})();
