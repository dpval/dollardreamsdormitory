  </main>
</div>
<script>
// Phone: the sidebar opens as a full-screen sheet
function toggleMenu(force) {
  const side = document.getElementById('sidebar');
  const open = force ?? !side.classList.contains('open');
  side.classList.toggle('open', open);
  document.querySelector('.menu-toggle')?.setAttribute('aria-expanded', String(open));
}
document.getElementById('sidebar').addEventListener('click', (e) => { if (e.target.closest('a')) toggleMenu(false); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') toggleMenu(false); });

// POST helper for the admin actions (delete.php, update.php), with the CSRF token
const CSRF = <?= json_encode(csrf_token()) ?>;
function post(url, data) {
  data.csrf = CSRF;
  return fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams(data)
  }).then(res => res.text()).then(t => t.trim());
}

// <button data-post='{"url":"update.php","type":"..."}' data-confirm="Sure?"> sends it, then reloads the page
document.addEventListener('click', (e) => {
  const b = e.target.closest('[data-post]');
  if (!b || (b.dataset.confirm && !confirm(b.dataset.confirm))) return;
  const { url, ...data } = JSON.parse(b.dataset.post);
  b.disabled = true;
  post(url, data).then(res => {
    if (res === 'success') location.reload();
    else { alert(res); b.disabled = false; }
  }).catch(() => { alert('Network error. Please try again.'); b.disabled = false; });
});
// <form data-ajax action="save.php"> does the same for a form; an error shows above its button
document.querySelectorAll('form[data-ajax]').forEach(f => f.addEventListener('submit', (e) => {
  e.preventDefault();
  const btn = f.querySelector('[type=submit]');
  f.querySelector('.notice')?.remove();
  btn.disabled = true;
  const fail = (text) => {
    const note = document.createElement('p');
    note.className = 'notice'; note.style.margin = 0; note.setAttribute('role', 'alert'); note.textContent = text;
    btn.before(note); btn.disabled = false;
  };
  post(f.getAttribute('action'), Object.fromEntries(new FormData(f)))
    .then(res => res === 'success' ? location.reload() : fail(res))
    .catch(() => fail('Network error. Please try again.'));
}));
</script>
<?php /* the page adds its own <script> after this, then closes </body></html> */ ?>
