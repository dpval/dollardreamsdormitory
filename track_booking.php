<?php
/* Admin: every booking, with dates, rate and payment editable in the row. */
require_once "auth.php";
require_admin_page();
include "db.php";

$bookings = get_bookings($conn);
$tracker = tracker_ready($conn);

/* how many bookings and payments use each reference number (the guest's and admin's copy on one booking count once) */
$refCount = [];
if ($tracker) {
    foreach ($bookings as $b) {
        foreach (array_unique(array_filter([$b['ref_guest'], $b['ref_admin']])) as $r) $refCount["r$r"] = ($refCount["r$r"] ?? 0) + 1;
    }
    foreach ($conn->query("SELECT ref_no FROM tenant_payments WHERE ref_no IS NOT NULL") as $p) {
        $refCount['r' . $p['ref_no']] = ($refCount['r' . $p['ref_no']] ?? 0) + 1;
    }
}
$hasProof = bookings_has_payment_proof($conn);

$rateUnit = ['daily' => '/day', 'weekly' => '/wk', 'monthly' => '/mo'];
$statusPill = [
    'PENDING'  => ['warn', 'Unpaid'],
    'UPCOMING' => ['', 'Upcoming'],
    'IN'       => ['pos', 'Staying'],
    'OVERSTAY' => ['neg', 'Past move-out'],
    'OUT'      => ['', 'Ended'],
];

/* tab counts: the same tests the script below uses to filter */
$tabs = [
    'all'      => ['All', count($bookings)],
    'pending'  => ['Unpaid', count(array_filter($bookings, fn($b) => (int)$b['payment'] === 0))],
    'upcoming' => ['Upcoming', count(array_filter($bookings, fn($b) => $b['calc']['status'] === 'UPCOMING'))],
    'in'       => ['Staying now', count(array_filter($bookings, fn($b) => $b['calc']['status'] === 'IN'))],
    'overstay' => ['Past move-out', count(array_filter($bookings, fn($b) => $b['calc']['status'] === 'OVERSTAY'))],
    'long'     => ['30+ days', count(array_filter($bookings, fn($b) => $b['calc']['days'] >= 30))],
];
$tab = $_GET['tab'] ?? 'all';
if (!isset($tabs[$tab])) $tab = 'all';

$page = 'bookings';
$title = 'Bookings';
$navCounts = admin_counts($conn);
include __DIR__ . '/partials/admin_top.php';
?>
<style>
.toolbar { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; flex-wrap: wrap; }
.toolbar .input { width: 300px; max-width: 100%; }
.toolbar .count { margin-left: auto; color: var(--muted); }
#mainBookingsTable td { vertical-align: middle; white-space: nowrap; padding-left: 8px; padding-right: 8px; }
#mainBookingsTable th { padding: 0 8px; }
#mainBookingsTable .who { font-weight: 550; }
.room-photo { display: block; width: 88px; margin-bottom: 6px; }
.room-photo img { display: block; width: 88px; height: 60px; }
select.input.small.input-bed { width: 106px; margin-top: 6px; padding: 0 2px 0 4px; }
.cell-dates { display: grid; gap: 6px; justify-items: start; }
.cell-dates .input { width: 132px; }
.cell-dates + .sub { margin-top: 4px; }
.input-price { width: 80px; text-align: right; }
.rate-label { display: block; margin-top: 2px; color: var(--muted); font-size: var(--fs-small); text-align: right; }
.paymentStatus { width: 92px; padding-left: 8px; }
.files a { display: block; text-decoration: underline; text-underline-offset: 3px; }
.files .ref-input { width: 138px; margin-top: 6px; }
.ref-result { margin-top: 4px; }
.ref-guest { display: block; color: var(--muted); font-size: var(--fs-small); }
.files [hidden] { display: none; }
.actions { display: grid; gap: 6px; justify-items: stretch; }
.sent { color: var(--muted); font-size: var(--fs-small); text-align: center; }
.send-dialog { width: min(480px, calc(100vw - 32px)); padding: 24px; border: 1px solid var(--border); border-radius: 10px; color: var(--text); }
.send-dialog::backdrop { background: rgb(21 38 27 / 0.45); }
.send-dialog h2 { font-size: 18px; font-weight: 600; }
.send-dialog p { margin-top: 4px; color: var(--muted); }
.send-dialog textarea { width: 100%; height: 148px; margin: 16px 0 4px; padding: 10px 12px; resize: vertical; }
.send-dialog .foot { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
.btn:disabled { opacity: 0.5; cursor: not-allowed; }
.send-dialog .foot .close { margin-left: auto; }
tr.booking-row.is-dirty td { background: var(--raised); }
tr.booking-row:target td, tr.booking-row.is-target td { background: #e6efe2; }
.saved-flash td { transition: background-color 600ms ease; }
@media (max-width: 860px) {
  .toolbar .input { width: 100%; }
  .toolbar .count { margin-left: 0; }
}
</style>

<div class="title-row">
  <div>
    <h1>Bookings</h1>
    <p class="finding">
      <?php if ($tabs['pending'][1]): ?><b><?= $tabs['pending'][1] ?> unpaid</b> · <?php endif; ?>
      Change dates, rate or payment in a row, then save it. Rates follow the length of stay unless you type your own.
    </p>
  </div>
</div>

<nav class="tabs" role="tablist" aria-label="Booking status">
  <?php foreach ($tabs as $key => [$label, $n]): ?>
    <a href="?tab=<?= $key ?>" role="tab" data-tab="<?= $key ?>" aria-selected="<?= $tab === $key ? 'true' : 'false' ?>"><?= $label ?><span class="n"><?= $n ?></span></a>
  <?php endforeach; ?>
</nav>

<div class="toolbar">
  <label class="sr-only" for="search">Search bookings</label>
  <input class="input" id="search" type="search" placeholder="Search name, mobile, unit or ref. no." autocomplete="off">
  <span class="count" id="shownCount" aria-live="polite"></span>
</div>

<div class="table-wrap">
<table id="mainBookingsTable">
<thead>
<tr>
  <th>Guest</th>
  <th>Unit</th>
  <th>Move in and out</th>
  <th class="n">Rate</th>
  <th class="n">Total</th>
  <th class="n">Balance</th>
  <th>Payment</th>
  <th>Status</th>
  <th>Files</th>
  <th><span class="sr-only">Actions</span></th>
</tr>
</thead>
<tbody>
<?php foreach ($bookings as $b):
    $calc = $b['calc'];
    $id = (int)$b['id'];
    [$pillClass, $pillText] = $statusPill[$calc['status']];
?>
  <tr class="booking-row" id="booking-<?= $id ?>" data-id="<?= $id ?>" data-term="<?= $calc['days'] ?>" data-days="<?= $calc['days'] ?>" data-status="<?= strtolower($calc['status']) ?>"
      data-search="<?= e(strtolower($b['name'] . ' ' . $b['mobile'] . ' ' . $b['unit_name'] . ' ' . room_label($b) . ' ' . ($b['ref_guest'] ?? '') . ' ' . ($b['ref_admin'] ?? ''))) ?>"
      data-reservation="<?= (float)$b['reservation_fee'] ?>" data-paid="<?= (float)$b['paid_so_far'] ?>" data-unpaid="<?= (int)$b['payment'] === 0 ? 1 : 0 ?>" data-user-edited="false">
    <td><?php if ($tracker): ?><a class="who" href="tenant.php?id=<?= $id ?>"><?= e($b['name']) ?></a><?php else: ?><span class="who"><?= e($b['name']) ?></span><?php endif; ?><a class="sub" href="tel:<?= e($b['mobile']) ?>"><?= e($b['mobile']) ?></a></td>
    <td title="<?= e($b['description']) ?>">
      <?php if ($b['unit_image']): ?><a class="room-photo" href="<?= e($b['unit_image']) ?>" target="_blank" rel="noopener"><img class="thumb" src="<?= e($b['unit_image']) ?>" alt="Open the photo of this room" loading="lazy"></a><?php endif; ?>
      <?= e($b['unit_name']) ?><span class="sub"><?= e($b['room_type']) ?></span>
      <?php if (bed_levels($b['room_type'], $b['description'])): ?>
        <select class="input small input-bed" onchange="rowOf(<?= $id ?>).classList.add('is-dirty')" aria-label="Bed">
          <option value="">Bed not set</option>
          <?php foreach (['Upper', 'Lower'] as $level): ?><option value="<?= $level ?>"<?= $b['bed'] === $level ? ' selected' : '' ?>><?= $level ?> bed</option><?php endforeach; ?>
        </select>
      <?php endif; ?>
    </td>
    <td>
      <div class="cell-dates">
        <input type="date" class="input small input-move-in" value="<?= $calc['move_in'] ?>" onchange="onDateChange(<?= $id ?>)" aria-label="Move in">
        <input type="date" class="input small input-move-out" value="<?= $calc['move_out'] ?>" onchange="onDateChange(<?= $id ?>)" aria-label="Move out">
      </div>
      <span class="sub cell-term"><?= $calc['term_text'] ?></span>
    </td>
    <td class="n">
      <input type="number" step="0.01" min="0" class="input small input-price" value="<?= $calc['rate'] ?>" oninput="onPriceManualEdit(<?= $id ?>)" aria-label="Rate">
      <span class="rate-label cell-rate-type"><?= $rateUnit[$calc['tier']] ?></span>
    </td>
    <td class="n"><span class="cell-total">₱<?= number_format($calc['total'], 2) ?></span><span class="sub"><?= (float)$b['reservation_fee'] > 0 ? '₱' . number_format((float)$b['reservation_fee']) . ' reserved' : 'no reservation fee' ?></span><?php if ((float)$b['paid_so_far'] > 0): ?><span class="sub"><?= peso($b['paid_so_far']) ?> received</span><?php endif; ?></td>
    <td class="n cell-balance">₱<?= number_format($calc['balance'], 2) ?></td>
    <td>
      <select class="input small paymentStatus" onchange="recalculateRow(<?= $id ?>)" aria-label="Payment">
        <option value="0" <?= (int)$b['payment'] === 0 ? 'selected' : '' ?>>Unpaid</option>
        <option value="1" <?= (int)$b['payment'] === 1 ? 'selected' : '' ?>>Paid</option>
      </select>
    </td>
    <td class="status-cell"><span class="pill <?= $pillClass ?>"><?= $pillText ?></span></td>
    <td class="files">
      <?php if (!empty($b['id_upload'])): ?><a href="view_file.php?id=<?= $id ?>&amp;type=id" target="_blank" rel="noopener">ID</a><?php endif; ?>
      <?php if ($hasProof && !empty($b['payment_proof'])): ?><a href="view_file.php?id=<?= $id ?>&amp;type=proof" target="_blank" rel="noopener">Receipt</a><?php endif; ?>
      <?php if (empty($b['id_upload']) && !($hasProof && !empty($b['payment_proof']))): ?><span class="dash">—</span><?php endif; ?>
      <?php if ($tracker):
          $refOthers = !empty($b['ref_admin']) ? $refCount['r' . $b['ref_admin']] - 1 : 0;
          [$refClass, $refText] = ref_result($b['ref_guest'], $b['ref_admin'], $refOthers); ?>
        <input class="input small ref-input" value="<?= e($b['ref_admin']) ?>" data-guest="<?= e($b['ref_guest']) ?>" placeholder="Ref. no. in GCash" autocomplete="off" oninput="checkRef(<?= $id ?>)" aria-label="Reference number you see in GCash">
        <div class="ref-result"><span class="pill <?= $refClass ?>"<?= $refText === '' ? ' hidden' : '' ?>><?= $refText ?></span></div>
        <span class="ref-guest"<?= $refText === 'Does not match' ? '' : ' hidden' ?>>Guest typed <?= e($b['ref_guest']) ?></span>
      <?php endif; ?>
    </td>
    <td>
      <div class="actions">
        <button type="button" class="btn small primary" onclick="updateBooking(<?= $id ?>)">Save</button>
        <?php if ($tracker && $calc['status'] !== 'OUT' && (float)$b['reservation_fee'] > 0): $why = confirm_blocked($b, $refOthers); ?>
          <button type="button" class="btn small send-btn" onclick="openSend(<?= $id ?>)" data-name="<?= e($b['name']) ?>" data-mobile="<?= e($b['mobile']) ?>" data-message="<?= e(confirm_message($b)) ?>" data-sent="<?= $b['confirm_sent_at'] ? 1 : '' ?>"
            <?= $why !== '' ? 'disabled title="' . e($why) . '"' : 'title="Text the guest that the reservation is confirmed"' ?>><?= $b['confirm_sent_at'] ? 'Send again' : 'Send' ?></button>
          <?php if ($b['confirm_sent_at']): ?><span class="sent">Sent <?= date('j M', strtotime($b['confirm_sent_at'])) ?></span><?php endif; ?>
        <?php endif; ?>
        <button type="button" class="btn small danger delete-btn" onclick="deleteBooking(<?= $id ?>)">Delete</button>
      </div>
    </td>
  </tr>
<?php endforeach; ?>
<tr class="no-match" hidden><td colspan="10"><p class="empty">No bookings match.</p></td></tr>
<?php if (!$bookings): ?>
  <tr><td colspan="10"><p class="empty">No bookings yet. They appear here when a guest books on the website.</p></td></tr>
<?php endif; ?>
</tbody>
</table>
</div>

<?php if ($tracker): $sms = sms_ready(); ?>
<dialog class="send-dialog" id="sendDialog" aria-labelledby="sendTitle">
  <h2 id="sendTitle">Send confirmation</h2>
  <p>To <b id="sendTo"></b></p>
  <label class="sr-only" for="sendText">Message</label>
  <textarea class="input" id="sendText" maxlength="450"></textarea>
  <p class="meta"><?= $sms ? 'The website texts this to the guest.' : 'Open it in your phone\'s messages app, or copy it. Then mark it as sent.' ?></p>
  <div class="foot">
    <?php if ($sms): ?>
      <button type="button" class="btn primary" onclick="this.textContent = 'Sending…'; sendConfirm('sms', this)">Send text</button>
    <?php else: ?>
      <a class="btn primary" id="sendOpen" href="#">Open messages</a>
      <button type="button" class="btn" id="sendCopy">Copy</button>
      <button type="button" class="btn" onclick="sendConfirm('manual', this)">Mark as sent</button>
    <?php endif; ?>
    <button type="button" class="btn ghost close" onclick="sendDialog.close()">Cancel</button>
  </div>
</dialog>
<?php endif; ?>

<?php include __DIR__ . '/partials/admin_bottom.php'; ?>
<script>
// Same default rates as functions.php
const RATES = { daily: <?= RATE_DAILY ?>, weekly: <?= RATE_WEEKLY ?>, monthly: <?= RATE_MONTHLY ?> };
const rowOf = (id) => document.querySelector('tr[data-id="' + id + '"]');
const peso = (n) => "₱" + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/* ---------- tabs and search ---------- */
let tab = <?= json_encode($tab) ?>;
function filterBookings() {
  const q = document.getElementById('search').value.trim().toLowerCase();
  let shown = 0;
  document.querySelectorAll('.booking-row').forEach(row => {
    const okTab = tab === 'all' || (tab === 'long' ? +row.dataset.term >= 30 : tab === 'pending' ? row.dataset.unpaid === '1' : row.dataset.status === tab);
    const ok = okTab && (!q || row.dataset.search.includes(q));
    row.hidden = !ok;
    if (ok) shown++;
  });
  const total = document.querySelectorAll('.booking-row').length;
  document.querySelector('.no-match').hidden = shown > 0 || total === 0;
  document.getElementById('shownCount').textContent = total ? shown + ' of ' + total + ' bookings' : '';
}
document.querySelectorAll('.tabs a').forEach(a => a.addEventListener('click', (e) => {
  e.preventDefault();
  tab = a.dataset.tab;
  document.querySelectorAll('.tabs a').forEach(x => x.setAttribute('aria-selected', String(x === a)));
  history.replaceState(null, '', '?tab=' + tab);
  filterBookings();
}));
document.getElementById('search').addEventListener('input', filterBookings);
filterBookings();
// Arriving from the dashboard with #booking-12: show it even if another tab hid it
(() => {
  const row = location.hash.startsWith('#booking-') && document.querySelector(location.hash);
  if (!row) return;
  if (row.hidden) { tab = 'all'; document.querySelectorAll('.tabs a').forEach(x => x.setAttribute('aria-selected', String(x.dataset.tab === 'all'))); filterBookings(); }
  row.classList.add('is-target');
  row.scrollIntoView({ block: 'center' });
})();

/* ---------- live preview; the server recalculates with the same formula on Save ---------- */
function onDateChange(id) { rowOf(id).dataset.userEdited = "false"; recalculateRow(id); }
function onPriceManualEdit(id) { rowOf(id).dataset.userEdited = "true"; recalculateRow(id); }
function recalculateRow(id) {
  const row = rowOf(id);
  const inEl = row.querySelector('.input-move-in'), outEl = row.querySelector('.input-move-out');
  const moveIn = inEl.value, moveOut = outEl.value;
  const priceInput = row.querySelector('.input-price');
  const payment = parseInt(row.querySelector('.paymentStatus').value) || 0;
  const reservation = parseFloat(row.dataset.reservation) || 0;

  // the move-out day is not charged; unchanged dates keep the days already agreed (same as update.php)
  let days = 1;
  if (moveIn === inEl.defaultValue && moveOut === outEl.defaultValue) days = parseInt(row.dataset.days);
  else if (moveIn && moveOut) days = Math.max(1, Math.round((new Date(moveOut) - new Date(moveIn)) / 86400000));
  const tier = days >= 30 ? "monthly" : (days >= 7 ? "weekly" : "daily");
  if (row.dataset.userEdited !== "true") priceInput.value = RATES[tier].toFixed(2);
  const rate = parseFloat(priceInput.value) || RATES[tier];

  let total, termText, unit;
  if (tier === "monthly") { total = Math.floor(days / 30) * rate + (days % 30) * (rate / 30); termText = Math.floor(days / 30) + " mo " + (days % 30) + " day(s)"; unit = "/mo"; }
  else if (tier === "weekly") { total = Math.floor(days / 7) * rate + (days % 7) * RATES.daily; termText = Math.floor(days / 7) + " wk " + (days % 7) + " day(s)"; unit = "/wk"; }
  else { total = days * rate; termText = days + " day(s)"; unit = "/day"; }
  const balance = payment === 1 ? 0 : Math.max(0, total - reservation - (parseFloat(row.dataset.paid) || 0));

  row.dataset.term = days;
  row.querySelector('.cell-rate-type').innerText = unit;
  row.querySelector('.cell-term').innerText = termText;
  row.querySelector('.cell-total').innerText = peso(total);
  row.querySelector('.cell-balance').innerText = peso(balance);
  row.classList.add('is-dirty');   // unsaved changes show as a tinted row until Save
}

/* ---------- reference number: the one you see in GCash against the one the guest typed ---------- */
const REFS = <?= json_encode((object)$refCount) ?>;
const cleanRef = (v) => v.replace(/[\s-]/g, '').toUpperCase();
function checkRef(id) {
  const row = rowOf(id), input = row.querySelector('.ref-input'), pill = row.querySelector('.ref-result .pill');
  const mine = cleanRef(input.value), guest = input.dataset.guest, saved = cleanRef(input.defaultValue);
  // this booking's own numbers are in the count, so leave them out
  const others = (REFS['r' + mine] || 0) - (mine && (mine === guest || mine === saved) ? 1 : 0);
  const [cls, text] = !mine ? (guest ? ['warn', 'Not checked yet'] : ['', '']) : others > 0 ? ['neg', 'Already used']
    : !guest ? ['', 'Guest gave none'] : mine === guest ? ['pos', 'Matches'] : ['neg', 'Does not match'];
  pill.className = 'pill ' + cls; pill.textContent = text; pill.hidden = !text;
  row.querySelector('.ref-guest').hidden = text !== 'Does not match';
  row.classList.add('is-dirty');
}

function updateBooking(id) {
  const row = rowOf(id);
  const refBad = row.querySelector('.ref-result .pill.neg');
  if (refBad && row.dataset.unpaid === '1' && row.querySelector('.paymentStatus').value === '1'
      && !confirm('Reference number: ' + refBad.textContent.toLowerCase() + '. Mark this booking as paid anyway?')) return;
  const btn = row.querySelector('.btn.primary');
  btn.disabled = true; btn.textContent = 'Saving…';
  const bed = row.querySelector('.input-bed');
  post("update.php", {
    ...(bed && { bed: bed.value }),
    type: "booking",
    id: id,
    move_in: row.querySelector('.input-move-in').value,
    move_out: row.querySelector('.input-move-out').value,
    price: row.querySelector('.input-price').value,
    payment: row.querySelector('.paymentStatus').value,
    ref_admin: row.querySelector('.ref-input')?.value ?? ''
  })
  .then(res => {
    if (res === "success") { location.hash = 'booking-' + id; location.reload(); }
    else { alert("Could not save: " + res); btn.disabled = false; btn.textContent = 'Save'; }
  })
  .catch(() => { alert("Network error. Please try again."); btn.disabled = false; btn.textContent = 'Save'; });
}

/* ---------- confirmation text to the guest ---------- */
const sendDialog = document.getElementById('sendDialog'), sendText = document.getElementById('sendText');
let sendId = 0, sendMobile = '';
function openSend(id) {
  const row = rowOf(id), d = row.querySelector('.send-btn').dataset;
  if (row.classList.contains('is-dirty')) { alert('Save this booking first, so the message has the right details.'); return; }
  sendId = id; sendMobile = d.mobile;
  document.getElementById('sendTo').textContent = d.name + ', ' + d.mobile;
  sendText.value = d.message;
  syncSend();
  sendDialog.showModal();
}
function syncSend() {
  const open = document.getElementById('sendOpen');
  if (open) open.href = 'sms:' + sendMobile + '?&body=' + encodeURIComponent(sendText.value);   // "?&" works on both Android and iPhone
}
sendText?.addEventListener('input', syncSend);
document.getElementById('sendCopy')?.addEventListener('click', (e) => {
  navigator.clipboard.writeText(sendText.value).then(() => { e.target.textContent = 'Copied'; setTimeout(() => (e.target.textContent = 'Copy'), 1500); })
    .catch(() => { sendText.select(); alert('Press Ctrl+C to copy the message.'); });
});
function sendConfirm(how, btn) {
  btn.disabled = true;
  post('update.php', { type: 'confirm', id: sendId, how: how, message: sendText.value }).then(res => {
    if (res === 'success') { location.hash = 'booking-' + sendId; location.reload(); }
    else { alert(res); btn.disabled = false; if (how === 'sms') btn.textContent = 'Send text'; }
  }).catch(() => { if (how === 'sms') btn.textContent = 'Send text'; alert('Network error. Check whether the text arrived before sending it again.'); btn.disabled = false; });
}

function deleteBooking(id) {
  if (!confirm("Permanently delete this booking, its recorded payments, and the guest's uploaded ID and receipt?")) return;
  post("delete.php", { type: "booking", id: id })
  .then(res => {
    if (res === "success") location.reload();
    else alert("Delete failed: " + res);
  })
  .catch(() => alert("Network error. Please try again."));
}
</script>
</body>
</html>
