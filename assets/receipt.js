// Reads a GCash / InstaPay screenshot in the browser (Tesseract.js, loaded only when needed).
// Booking form: fills in the reference number, and refuses a picture that is not a receipt.
// Admin (track_booking.php): DDReceipt.read(file) -> what the picture says, to compare with the booking.
// It can tell what a picture says, never whether the payment is real: only the GCash history shows that.
(() => {
  const VERSION = '7.0.0';
  const CDN = 'https://cdn.jsdelivr.net/npm/tesseract.js@' + VERSION + '/dist/';
  const SRI = 'sha384-2BQ3U3OdKOb0Uczxqr41I9UvZkzr4V9Hv8uSzMMZAlmhsFClvdZX5wi5fDCzG+tM';   // change it together with VERSION
  const TIMEOUT = 40000;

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

  // Every amount with centavos: "PHP 1,500.00" -> 1500
  const findAmounts = (text) => [...text.matchAll(/(?<![\d.,])(\d{1,3}(?:,\d{3})+|\d{1,6})\.\d{2}(?!\d)/g)].map((m) => parseFloat(m[0].replace(/,/g, '')));

  // "Dec 8, 2026" -> "2026-12-08", or ''
  function findDate(text) {
    const m = text.match(/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.? (\d{1,2}),? (20\d{2})\b/i);
    if (!m) return '';
    const month = 'janfebmaraprmayjunjulaugsepoctnovdec'.indexOf(m[1].toLowerCase()) / 3 + 1;
    return m[3] + '-' + String(month).padStart(2, '0') + '-' + m[2].padStart(2, '0');
  }

  // At least two different things a payment receipt says
  const WORDS = [/g\s?cash/i, /insta\s?pay|pesonet/i, /\bmaya\b/i, /\bref(erence)?\b/i, /\bamount\b/i, /\b(sent|transfer(red)?|paid|payment)\b/i, /\btransaction\b/i, /\bphp\b|₱/i, /\btotal\b/i];
  const looksLikeReceipt = (text) => WORDS.filter((w) => w.test(text)).length >= 2;

  const understand = (text) => {
    const ref = findRef(text);
    return { ref, amounts: findAmounts(text), date: findDate(text), isReceipt: ref !== '' || looksLikeReceipt(text) };
  };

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

  // Throws when the reader can't load, the picture can't be opened, or it takes too long
  async function read(file) {
    let worker, timer, over = false;
    const work = (async () => {
      const [T, picture] = await Promise.all([loadLibrary(), prepare(file)]);
      worker = await T.createWorker('eng', 1, { workerPath: CDN + 'worker.min.js' });
      if (over) return null;
      return understand((await worker.recognize(picture)).data.text);
    })();
    try {
      return await Promise.race([work, new Promise((_, no) => { timer = setTimeout(() => no(new Error('too slow')), TIMEOUT); })]);
    } finally {
      over = true;
      clearTimeout(timer);
      if (worker) worker.terminate(); else work.catch(() => {}).finally(() => worker?.terminate());
    }
  }

  window.DDReceipt = { read, findRef, understand };

  /* ---------- the booking form ---------- */
  const proof = document.getElementById('bProof');
  if (!proof) return;
  const ref = document.getElementById('bRef'), note = document.getElementById('refNote');
  const hint = note.textContent;
  let turn = 0, filled = '';   // filled = the number we put in, so a number the guest typed is never replaced

  // block: the form can't be sent until another picture is chosen
  const say = (text, block = false) => {
    note.textContent = text;
    note.classList.toggle('is-bad', block);
    proof.setCustomValidity(block ? text : '');
  };

  proof.addEventListener('change', async () => {
    const mine = ++turn, file = proof.files[0];
    if (filled && ref.value === filled) ref.value = '';
    filled = '';
    say(hint);
    if (!file) return;
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return say('Please upload a picture of your receipt (JPG or PNG), not another kind of file.', true);
    if (file.size > 5 * 1024 * 1024) return say('This picture is over 5 MB. Please choose a smaller one.', true);
    say('Reading your receipt…');
    proof.setCustomValidity('We are still reading your receipt. Please wait a few seconds.');
    let found = null;
    try {
      found = await read(file);
    } catch (err) {
      console.warn('Receipt reader:', err);
    }
    if (mine !== turn) return;   // another file was chosen, or the form was sent
    if (!found) return say('We could not read the number. Please type it from your receipt.');   // our reader failed: not the guest's fault
    if (!found.isReceipt) return say('We see no reference number in this picture. Please upload the full screenshot of your GCash or InstaPay receipt.', true);
    if (!found.ref) return say('The reference number is hard to read. Please type it, or upload a clearer screenshot.');
    if (!ref.value.trim()) { ref.value = filled = found.ref; return say('Filled in from your receipt. Please check that it is right.'); }
    say(ref.value.replace(/[\s-]/g, '') === found.ref ? 'This matches your receipt.' : 'Your receipt seems to say ' + found.ref + '. Please check the number.');
  });
  proof.form.addEventListener('reset', () => { turn++; filled = ''; say(hint); });
})();
