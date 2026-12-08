// Booking form: reads the reference number from the GCash / InstaPay screenshot and fills it in.
// The picture is read in the guest's own browser (Tesseract.js). It loads only when a receipt is chosen,
// and if anything fails the guest simply types the number.
(() => {
  const VERSION = '7.0.0';
  const CDN = 'https://cdn.jsdelivr.net/npm/tesseract.js@' + VERSION + '/dist/';
  const SRI = 'sha384-2BQ3U3OdKOb0Uczxqr41I9UvZkzr4V9Hv8uSzMMZAlmhsFClvdZX5wi5fDCzG+tM';   // change it together with VERSION
  const TIMEOUT = 60000;

  // The number after "Ref No." / "Reference number", or a 13-digit number on its own (GCash). '' when not sure.
  function findRef(text) {
    const isMobile = (n) => /^(09\d{9}|639\d{9})$/.test(n);
    const found = [];
    const label = /\bref(?:erence)?\b[ .:]*(?:(?:no|n0|number|num|id)\b|#)?[ .:#]*\n*[ ]*([\dOolI|][\dOolI| -]{4,}[\dOolI|])/gi;
    for (const m of text.matchAll(label)) {
      const n = m[1].replace(/[Oo]/g, '0').replace(/[lI|]/g, '1').replace(/\D/g, '');   // letters that look like digits
      if (n.length >= 6 && n.length <= 30 && !isMobile(n)) found.push(n);
    }
    if (found.length) return found.find((n) => n.length === 13) || found[0];
    const alone = [...text.matchAll(/(?<!\d)\d(?:[ ]?\d){12}(?!\d)/g)].map((m) => m[0].replace(/ /g, ''));
    return new Set(alone).size === 1 ? alone[0] : '';
  }

  let library;
  function loadLibrary() {
    return library ??= new Promise((resolve, reject) => {
      const s = Object.assign(document.createElement('script'), { src: CDN + 'tesseract.min.js', integrity: SRI, crossOrigin: 'anonymous' });
      s.onload = () => resolve(window.Tesseract);
      s.onerror = () => { library = null; s.remove(); reject(new Error('reader did not load')); };
      document.head.append(s);
    });
  }

  // Grey, on white, at a size the reader is good at
  async function prepare(file) {
    const img = await createImageBitmap(file);
    const scale = Math.min(3, 1400 / img.width, 4000 / img.height);
    const c = document.createElement('canvas');
    c.width = Math.round(img.width * scale); c.height = Math.round(img.height * scale);
    const g = c.getContext('2d');
    g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
    g.drawImage(img, 0, 0, c.width, c.height);
    const d = g.getImageData(0, 0, c.width, c.height), p = d.data;
    for (let i = 0; i < p.length; i += 4) p[i] = p[i + 1] = p[i + 2] = 0.3 * p[i] + 0.59 * p[i + 1] + 0.11 * p[i + 2];
    g.putImageData(d, 0, 0);
    return c;
  }

  async function read(file) {
    let worker, timer, over = false;
    const work = (async () => {
      const [T, picture] = await Promise.all([loadLibrary(), prepare(file)]);
      worker = await T.createWorker('eng', 1, { workerPath: CDN + 'worker.min.js' });
      if (over) return '';
      return findRef((await worker.recognize(picture)).data.text);
    })();
    try {
      return await Promise.race([work, new Promise((_, no) => { timer = setTimeout(() => no(new Error('too slow')), TIMEOUT); })]);
    } finally {
      over = true;
      clearTimeout(timer);
      if (worker) worker.terminate(); else work.catch(() => {}).finally(() => worker?.terminate());
    }
  }

  const proof = document.getElementById('bProof'), ref = document.getElementById('bRef'), note = document.getElementById('refNote');
  const hint = note.textContent;
  let turn = 0, filled = '';   // filled = the number we put in, so a number the guest typed is never replaced

  proof.addEventListener('change', async () => {
    const mine = ++turn, file = proof.files[0];
    if (filled && ref.value === filled) ref.value = '';
    filled = '';
    note.textContent = hint;
    if (!file) return;
    if (!file.type.startsWith('image/')) { note.textContent = 'We can only read pictures. Please type the number from your PDF.'; return; }
    if (file.size > 5 * 1024 * 1024) { note.textContent = 'This file is over 5 MB. Please choose a smaller one.'; return; }
    note.textContent = 'Reading the number from your receipt…';
    let number = '';
    try { number = await read(file); } catch (err) { console.warn('Receipt reader:', err); }
    if (mine !== turn) return;   // another file was chosen, or the form was sent
    if (!number) note.textContent = 'We could not read the number. Please type it from your receipt.';
    else if (!ref.value.trim()) { ref.value = filled = number; note.textContent = 'Filled in from your receipt. Please check that it is right.'; }
    else note.textContent = ref.value.replace(/[\s-]/g, '') === number ? 'This matches your receipt.' : 'Your receipt seems to say ' + number + '. Please check the number.';
  });
  proof.form.addEventListener('reset', () => { turn++; filled = ''; note.textContent = hint; });

  window.DDReceipt = { findRef };
})();
