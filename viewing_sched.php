<?php
/* Admin: viewing time slots guests can pick, and the requests they sent. */
require_once "auth.php";
require_admin_page();
include "db.php";

/* Remove slots that have already ended */
$today = date("Y-m-d");
$now = date("H:i:s");
$cleanup = $conn->prepare("DELETE FROM viewing_schedule WHERE date < ? OR (date = ? AND time_end < ?)");
$cleanup->bind_param("sss", $today, $today, $now);
$cleanup->execute();

$schedules = $conn->query("SELECT * FROM viewing_schedule ORDER BY date ASC, time_start ASC")->fetch_all(MYSQLI_ASSOC);
$requests = $conn->query("SELECT * FROM viewing_requests ORDER BY id DESC")->fetch_all(MYSQLI_ASSOC);
$waiting = count(array_filter($requests, fn($r) => ($r['status'] ?? 'Pending') === 'Pending'));
$error = $_GET['error'] ?? '';
$ok = $_GET['ok'] ?? '';

$page = 'viewings';
$title = 'Viewings';
$navCounts = admin_counts($conn);
include __DIR__ . '/partials/admin_top.php';
?>
<style>
.split { display: grid; grid-template-columns: minmax(0, 1fr) 384px; gap: 24px; align-items: start; }
.split h2 { font-size: 16px; font-weight: 600; margin-bottom: 8px; }
#requestsTable td { vertical-align: middle; }
#requestsTable .who { font-weight: 550; }
.status-select { width: 128px; }
.notice.ok { background: var(--pill-positive-bg); color: var(--pill-positive-ink); }
.slot-form [hidden] { display: none; }
.slot-form .segmented { display: flex; width: 100%; }
.slot-form .segmented button { flex: 1; height: 34px; }
.slots .rows { max-height: 480px; overflow-y: auto; }
.slot-form { display: grid; gap: 12px; }
.slot-form .times { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.slot-form .input { width: 100%; }
.slot-form .btn { width: 100%; height: 38px; }
.rail .panel + h2 { margin-top: 24px; }
.slots .row > div { flex: 1; min-width: 0; }
.slots .when { font-weight: 550; }
.slots .time { display: block; color: var(--muted); font-size: var(--fs-small); }
.actions { display: flex; justify-content: flex-end; gap: 8px; }
@media (max-width: 1100px) { .split { grid-template-columns: minmax(0, 1fr); } }
</style>

<div class="title-row">
  <div>
    <h1>Viewings</h1>
    <p class="finding">
      <b><?= $waiting ?></b> <?= $waiting === 1 ? 'request' : 'requests' ?> waiting ·
      <?php if ($schedules): $next = $schedules[0]; ?>
        next slot <b><?= date('D j M', strtotime($next['date'])) ?>, <?= date('g:i A', strtotime($next['time_start'])) ?></b>
      <?php else: ?>
        <b>no open slots</b>, so guests ask for their own date and you confirm it
      <?php endif; ?>
    </p>
  </div>
</div>

<?php if ($error !== ''): ?>
  <p class="notice" role="alert"><?= e($error) ?></p>
<?php elseif ($ok !== ''): ?>
  <p class="notice ok" role="status"><?= e($ok) ?></p>
<?php endif; ?>

<div class="split">
  <section aria-labelledby="reqHead">
    <h2 id="reqHead">Requests from guests</h2>
    <div class="table-wrap">
    <table id="requestsTable">
    <thead>
    <tr>
      <th>Guest</th>
      <th>Requested slot</th>
      <th>Sent</th>
      <th>Status</th>
      <th><span class="sr-only">Actions</span></th>
    </tr>
    </thead>
    <tbody>
    <?php if ($requests): foreach ($requests as $r): $statusVal = $r['status'] ?? 'Pending';
      $ownDate = substr($r['schedule'], -12) === ' (requested)'; ?>
      <tr id="request-row-<?= (int)$r['id'] ?>">
        <td><span class="who"><?= e($r['name']) ?></span><a class="sub" href="tel:<?= e($r['mobile']) ?>"><?= e($r['mobile']) ?></a></td>
        <td><?= e($ownDate ? substr($r['schedule'], 0, -12) : $r['schedule']) ?><?php if ($ownDate): ?><span class="sub">Guest's own date</span><?php endif; ?></td>
        <td class="num"><?= date("j M, g:i A", strtotime($r['created_at'])) ?></td>
        <td>
          <select class="input small status-select" data-current="<?= e($statusVal) ?>" onchange="updateViewingStatus(this, <?= (int)$r['id'] ?>)" aria-label="Status for <?= e($r['name']) ?>">
            <option value="Pending" <?= $statusVal === 'Pending' ? 'selected' : '' ?>>Waiting</option>
            <option value="Confirmed" <?= $statusVal === 'Confirmed' ? 'selected' : '' ?>>Confirmed</option>
            <option value="Done" <?= $statusVal === 'Done' ? 'selected' : '' ?>>Viewed</option>
            <option value="Cancelled" <?= $statusVal === 'Cancelled' ? 'selected' : '' ?>>Cancelled</option>
          </select>
        </td>
        <td><div class="actions"><?php if ($statusVal === 'Pending'): ?><button type="button" class="btn small primary" onclick="confirmViewing(this, <?= (int)$r['id'] ?>)">Confirm</button><?php endif; ?><button type="button" class="btn small danger delete-btn" onclick="deleteViewingRequest(<?= (int)$r['id'] ?>)">Delete</button></div></td>
      </tr>
    <?php endforeach; else: ?>
      <tr><td colspan="5"><p class="empty">No viewing requests yet. Guests send them from the booking page.</p></td></tr>
    <?php endif; ?>
    </tbody>
    </table>
    </div>
  </section>

  <aside class="rail">
    <h2>Open a slot</h2>
    <div class="panel">
      <!-- The day name (Monday, Tuesday...) is filled in automatically from the date -->
      <form class="slot-form" method="POST" action="save.php">
        <?= csrf_field() ?>
        <input type="hidden" name="type" value="schedule">
        <div class="field">
          <label for="slotDate">Date</label>
          <input class="input" id="slotDate" type="date" name="date" min="<?= date('Y-m-d') ?>" required>
        </div>
        <div class="times">
          <div class="field"><label for="slotStart">From</label><input class="input" id="slotStart" type="time" name="time_start" value="<?= VIEWING_FROM ?>" required></div>
          <div class="field"><label for="slotEnd">To</label><input class="input" id="slotEnd" type="time" name="time_end" value="<?= VIEWING_TO ?>" required></div>
        </div>
        <div class="field">
          <label id="repeatLabel">Repeat</label>
          <div class="segmented" role="group" aria-labelledby="repeatLabel">
            <button type="button" data-repeat="once" aria-pressed="true">Once</button>
            <button type="button" data-repeat="daily" aria-pressed="false">Every day</button>
            <button type="button" data-repeat="weekly" aria-pressed="false">Every week</button>
          </div>
          <input type="hidden" name="repeat" id="slotRepeat" value="once">
        </div>
        <div class="field" id="untilField" hidden>
          <label for="slotUntil">Repeat until</label>
          <input class="input" id="slotUntil" type="date" name="until" disabled required>
        </div>
        <button type="submit" class="btn primary" id="slotSubmit">Add slot</button>
      </form>
    </div>

    <h2>Open slots</h2>
    <div class="panel slots">
      <?php if ($schedules): ?>
        <div class="rows">
          <?php foreach ($schedules as $s): ?>
            <div class="row" id="schedule-row-<?= (int)$s['id'] ?>">
              <div>
                <span class="when"><?= e($s['day']) ?>, <?= date("j M Y", strtotime($s['date'])) ?></span>
                <span class="time"><?= date("g:i A", strtotime($s['time_start'])) ?> to <?= date("g:i A", strtotime($s['time_end'])) ?></span>
              </div>
              <button type="button" class="btn small danger delete-btn" onclick="deleteSchedule(<?= (int)$s['id'] ?>)">Delete</button>
            </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <p class="empty" style="margin:4px 0">No open slots. Add one above.</p>
      <?php endif; ?>
    </div>
  </aside>
</div>

<?php include __DIR__ . '/partials/admin_bottom.php'; ?>
<script>
// the message has been shown; a refresh should not show it again
if (location.search) history.replaceState(null, "", location.pathname);

/* ---------- repeat: every day or every week, up to a last date ---------- */
const slotDate = document.getElementById("slotDate"), slotUntil = document.getElementById("slotUntil");
const REPEAT_MAX = <?= VIEWING_MAX_DAYS ?>;
const addDays = (ymd, n) => { const d = new Date(ymd + "T00:00:00Z"); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
function syncRepeat() {
  const repeat = document.getElementById("slotRepeat").value, on = repeat !== "once";
  document.getElementById("untilField").hidden = !on;
  slotUntil.disabled = !on;
  if (on && slotDate.value) {
    slotUntil.min = addDays(slotDate.value, repeat === "weekly" ? 7 : 1);
    slotUntil.max = addDays(slotDate.value, REPEAT_MAX);
    if (!slotUntil.value || slotUntil.value < slotUntil.min || slotUntil.value > slotUntil.max) slotUntil.value = addDays(slotDate.value, 28);
  }
  let n = 1;
  if (on && slotDate.value && slotUntil.value) n += Math.max(0, Math.floor((new Date(slotUntil.value) - new Date(slotDate.value)) / 864e5 / (repeat === "weekly" ? 7 : 1)));
  document.getElementById("slotSubmit").textContent = n > 1 ? `Add ${n} slots` : "Add slot";
}
document.querySelectorAll("[data-repeat]").forEach(b => b.addEventListener("click", () => {
  document.getElementById("slotRepeat").value = b.dataset.repeat;
  document.querySelectorAll("[data-repeat]").forEach(x => x.setAttribute("aria-pressed", String(x === b)));
  syncRepeat();
}));
slotDate.addEventListener("change", syncRepeat);
slotUntil.addEventListener("change", syncRepeat);

function confirmViewing(btn, id) {
  btn.disabled = true;
  post("update.php", { type: "viewing", id: id, status: "Confirmed" }).then(res => {
    if (res === "success") location.reload();   // the waiting counts change too
    else { alert(res); btn.disabled = false; }
  }).catch(() => { alert("Network error. Please try again."); btn.disabled = false; });
}
function deleteSchedule(id) {
  if (!confirm("Delete this viewing slot?")) return;
  post("delete.php", { type: "schedule", id: id }).then(res => {
    if (res === "success") document.getElementById("schedule-row-" + id)?.remove();
    else alert(res);
  }).catch(() => alert("Network error. Please try again."));
}
function deleteViewingRequest(id) {
  if (!confirm("Delete this viewing request?")) return;
  post("delete.php", { type: "viewing", id: id }).then(res => {
    if (res === "success") document.getElementById("request-row-" + id)?.remove();
    else alert(res);
  }).catch(() => alert("Network error. Please try again."));
}
function updateViewingStatus(select, id) {
  const previous = select.dataset.current;
  select.disabled = true;
  post("update.php", { type: "viewing", id: id, status: select.value }).then(res => {
    if (res === "success") location.reload();
    else { alert(res); select.value = previous; }
  }).catch(() => { alert("Network error. Please try again."); select.value = previous; })
    .finally(() => { select.disabled = false; });
}
</script>
</body>
</html>
