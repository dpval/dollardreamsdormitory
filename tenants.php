<?php
/* Admin: tenants. Who is arriving, who is staying and what they owe, and who has left. */
require_once "auth.php";
require_admin_page();
include "db.php";

$page = 'tenants';
$title = 'Tenants';
$navCounts = admin_counts($conn);
if (!tracker_ready($conn)) {
    include __DIR__ . '/partials/admin_top.php';
    include __DIR__ . '/partials/tracker_setup.php';
    exit;
}

$today = date('Y-m-d');
$soon  = date('Y-m-d', strtotime('+14 days'));

/* ---------- sort every booking into one of three lists ---------- */
$lists = ['staying' => [], 'arriving' => [], 'history' => []];
foreach (get_bookings($conn, 'b.move_in ASC, b.id ASC') as $b) {
    $key = $b['stay'] === 'in' ? 'staying' : ($b['stay'] === 'none' && $b['move_out'] >= $today ? 'arriving' : 'history');
    $b['next'] = null;
    $b['late'] = 0.0;
    $b['soon'] = 0.0;
    foreach (payment_schedule($b) as $row) {
        if ($row['left'] <= 0) continue;
        $b['next'] = $b['next'] ?? $row;
        if ($row['state'] === 'late') $b['late'] += $row['left'];
        elseif ($row['due'] <= $soon) $b['soon'] += $row['left'];
    }
    $lists[$key][] = $b;
}
// who to chase first: the oldest unpaid due date; paid-up guests last
usort($lists['staying'], fn($a, $b) => ($a['next']['due'] ?? '9999') <=> ($b['next']['due'] ?? '9999'));
$lists['history'] = array_reverse($lists['history']);

$tabs = ['staying' => 'Staying now', 'arriving' => 'Arriving', 'history' => 'History'];
$tab = $_GET['tab'] ?? 'staying';
if (!is_string($tab) || !isset($tabs[$tab])) $tab = 'staying';

$lateGuests = count(array_filter($lists['staying'], fn($b) => $b['late'] > 0));
$lateTotal  = array_sum(array_column($lists['staying'], 'late'));
$soonTotal  = array_sum(array_column($lists['staying'], 'soon'));

/* money in and out this month: payments by the day they were paid, reservation fees by the day of the booking */
$month    = date('Y-m');
$received = (float)$conn->query("SELECT COALESCE(SUM(amount), 0) AS n FROM tenant_payments WHERE paid_on LIKE '$month-%'")->fetch_assoc()['n']
          + (float)$conn->query("SELECT COALESCE(SUM(reservation_fee), 0) AS n FROM bookings WHERE created_at LIKE '$month-%'")->fetch_assoc()['n'];
$spent    = (float)$conn->query("SELECT COALESCE(SUM(amount), 0) AS n FROM expenses WHERE paid_on LIKE '$month-%'")->fetch_assoc()['n'];

$units = get_unit_availability($conn);
$open  = array_filter($units, fn($u) => $u['available'] > 0);
uasort($open, fn($a, $b) => [$a['unit_name'], $a['id']] <=> [$b['unit_name'], $b['id']]);
$capacity = array_sum(array_column($units, 'capacity'));

$pill = ['late' => ['neg', 'Late'], 'due' => ['warn', 'Due'], 'upcoming' => ['', 'Upcoming']];
include __DIR__ . '/partials/admin_top.php';
?>
<style>
.kpis { margin-bottom: 20px; }
.who { font-weight: 550; }
#tenantsTable td { vertical-align: middle; }
#tenantsTable .nowrap { white-space: nowrap; }
.room { display: flex; align-items: center; gap: 12px; }
.walkin [hidden] { display: none; }
.actions { display: flex; gap: 6px; justify-content: flex-end; }
.walkin { margin-bottom: 20px; }
.walkin summary { width: max-content; list-style: none; }
.walkin summary::-webkit-details-marker { display: none; }
.walkin form { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-top: 12px; max-width: 900px; }
.walkin .input { width: 100%; }
.walkin .full { grid-column: 1 / -1; }
.walkin .notice { grid-column: 1 / -1; }
.walkin [type=submit] { justify-self: start; }
@media (max-width: 860px) { .walkin form { grid-template-columns: minmax(0, 1fr); } }
</style>

<div class="title-row">
  <div>
    <h1>Tenants</h1>
    <p class="finding">
      <?php if ($lateGuests): ?><b><?= $lateGuests ?> late</b>, <?= peso($lateTotal) ?> to collect<?php else: ?>No late payments<?php endif; ?>
      · <b><?= count($lists['arriving']) ?></b> arriving
    </p>
  </div>
</div>

<div class="kpis">
  <div class="kpi"><div class="kpi-label">Checked in</div><div class="kpi-value"><?= count($lists['staying']) ?><small>of <?= $capacity ?></small></div><div class="delta">beds and rooms, all units</div></div>
  <div class="kpi"><div class="kpi-label">Late</div><div class="kpi-value"><?= peso($lateTotal) ?></div><div class="delta"><?= PAYMENT_GRACE_DAYS ?> days or more after the due date</div></div>
  <div class="kpi"><div class="kpi-label">Due in 14 days</div><div class="kpi-value"><?= peso($soonTotal) ?></div><div class="delta">from guests staying now</div></div>
  <div class="kpi"><div class="kpi-label">Received in <?= date('F') ?></div><div class="kpi-value"><?= peso($received) ?></div><div class="delta">with reservation fees · <?= peso($spent) ?> spent on bills</div></div>
</div>

<details class="walkin">
  <summary class="btn">Add a walk-in tenant</summary>
  <form class="panel" data-ajax action="save.php">
    <input type="hidden" name="type" value="tenant">
    <div class="field"><label for="tName">Full name</label><input class="input" id="tName" name="name" maxlength="100" required></div>
    <div class="field"><label for="tMobile">Mobile number</label><input class="input" id="tMobile" name="mobile" type="tel" placeholder="09171234567" required></div>
    <div class="field"><label for="tUnit">Unit</label>
      <select class="input" id="tUnit" name="unit_id" required>
        <option value=""><?= $open ? 'Choose a unit' : 'Every unit is full' ?></option>
        <?php foreach ($open as $u): ?><option value="<?= (int)$u['id'] ?>" data-beds="<?= e(json_encode($u['beds'] ?: null)) ?>"><?= e($u['unit_name'] . ' · ' . $u['room_type'] . ' · ' . $u['description']) ?> (<?= $u['available'] ?> available)</option><?php endforeach; ?>
      </select></div>
    <div class="field" id="tBedField" hidden><label for="tBed">Bed</label>
      <select class="input" id="tBed" name="bed" required disabled><option value="">Choose a bed</option><option value="Upper">Upper bed</option><option value="Lower">Lower bed</option></select></div>
    <div class="field"><label for="tIn">Move in</label><input class="input" id="tIn" name="move_in" type="date" value="<?= $today ?>" max="<?= $today ?>" required></div>
    <div class="field"><label for="tOut">Move out</label><input class="input" id="tOut" name="move_out" type="date" required></div>
    <div class="field"><label for="tRate">Rate (₱, optional)</label><input class="input" id="tRate" name="price" type="number" min="0" step="0.01" placeholder="Default rate"></div>
    <p class="full meta">Default rates: <?= peso(RATE_DAILY) ?> a day, <?= peso(RATE_WEEKLY) ?> a week, <?= peso(RATE_MONTHLY) ?> a month (30 days).</p>
    <button type="submit" class="btn primary">Add and check in</button>
  </form>
</details>

<nav class="tabs" aria-label="Tenants">
  <?php foreach ($tabs as $key => $label): ?>
    <a href="?tab=<?= $key ?>" aria-selected="<?= $tab === $key ? 'true' : 'false' ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= $label ?><span class="n"><?= count($lists[$key]) ?></span></a>
  <?php endforeach; ?>
</nav>

<div class="table-wrap">
<table id="tenantsTable">
<thead><tr>
  <th>Guest</th><th>Unit</th><th>Stay</th>
  <?php if ($tab === 'staying'): ?><th>Next payment</th><?php else: ?><th><?= $tab === 'arriving' ? 'Reference no.' : 'Left' ?></th><?php endif; ?>
  <th class="n">Balance</th><th><span class="sr-only">Actions</span></th>
</tr></thead>
<tbody>
<?php foreach ($lists[$tab] as $b): $id = (int)$b['id']; $calc = $b['calc']; $owes = $calc['balance'] > 0; ?>
  <tr>
    <td><a class="who" href="tenant.php?id=<?= $id ?>"><?= e($b['name']) ?></a><a class="sub" href="tel:<?= e($b['mobile']) ?>"><?= e($b['mobile']) ?></a></td>
    <td><div class="room"><?php if ($b['unit_image']): ?><a href="<?= e($b['unit_image']) ?>" target="_blank" rel="noopener"><img class="thumb" src="<?= e($b['unit_image']) ?>" alt="Open the photo of this room" width="64" height="48" loading="lazy"></a><?php endif; ?>
      <div><?= e($b['unit_name']) ?><span class="sub"><?= e(room_label($b)) ?></span></div></div></td>
    <td class="nowrap"><?= date('j M', strtotime($calc['move_in'])) ?> to <?= date('j M Y', strtotime($calc['move_out'])) ?>
      <span class="sub"><?= $calc['status'] === 'OVERSTAY' ? '<span class="pill neg">Past move-out</span>' : e($calc['term_text']) ?></span></td>
    <?php if ($tab === 'staying'): ?>
      <td class="nowrap"><?php if ($n = $b['next']): ?>
        <?= peso($n['left']) ?> on <?= date('j M', strtotime($n['due'])) ?> <span class="pill <?= $pill[$n['state']][0] ?>"><?= $pill[$n['state']][1] ?></span>
        <?php else: ?><span class="pill pos">Fully paid</span><?php endif; ?></td>
    <?php elseif ($tab === 'arriving'): [$cls, $txt] = ref_result($b['ref_guest'], $b['ref_admin'], $b['ref_admin'] && ref_used_by($conn, $b['ref_admin'], $id) !== '' ? 1 : 0); ?>
      <td><?php if ($txt): ?><span class="pill <?= $cls ?>"><?= $txt ?></span><?php else: ?><span class="dash">—</span><?php endif; ?></td>
    <?php else: ?>
      <td class="nowrap"><?= $b['stay'] === 'out' ? date('j M Y', strtotime($b['checked_out_at'])) : 'Never checked in' ?></td>
    <?php endif; ?>
    <td class="n"><?= $owes ? peso($calc['balance']) : '₱0' ?></td>
    <td><div class="actions">
      <?php if ($tab === 'arriving'): ?>
        <button type="button" class="btn small primary" data-post='{"url":"update.php","type":"stay","id":<?= $id ?>,"action":"in"}'
          data-confirm="Check in <?= e($b['name']) ?> now?<?= $calc['move_in'] > $today ? ' Their move-in date is ' . date('j M', strtotime($calc['move_in'])) . '.' : '' ?>">Check in</button>
      <?php elseif ($tab === 'staying'): ?>
        <?php if ($owes): ?><a class="btn small primary" href="tenant.php?id=<?= $id ?>#pay">Add payment</a><?php endif; ?>
        <button type="button" class="btn small" data-post='{"url":"update.php","type":"stay","id":<?= $id ?>,"action":"out"}'
          data-confirm="Check out <?= e($b['name']) ?>?<?= $owes ? ' They still owe ' . peso($calc['balance']) . '.' : '' ?> This frees the bed.">Check out</button>
      <?php else: ?>
        <a class="btn small" href="tenant.php?id=<?= $id ?>">Open</a>
      <?php endif; ?>
    </div></td>
  </tr>
<?php endforeach; ?>
<?php if (!$lists[$tab]): ?>
  <tr><td colspan="6"><p class="empty"><?= ['staying' => 'Nobody is checked in. Check guests in from the Arriving tab.', 'arriving' => 'No bookings waiting to check in.', 'history' => 'Nobody has moved out yet.'][$tab] ?></p></td></tr>
<?php endif; ?>
</tbody>
</table>
</div>

<?php include __DIR__ . '/partials/admin_bottom.php'; ?>
<script>
// Walk-in: bunk rooms ask for the upper or lower bed; a taken one can't be chosen
document.getElementById('tUnit').addEventListener('change', (e) => {
  const beds = JSON.parse(e.target.selectedOptions[0].dataset.beds || 'null'), sel = document.getElementById('tBed');
  document.getElementById('tBedField').hidden = sel.disabled = !beds;
  sel.value = '';
  for (const o of sel.options) if (o.value) { o.disabled = !!beds && beds[o.value] < 1; o.textContent = o.value + ' bed' + (o.disabled ? ' (taken)' : ''); }
});
</script>
</body>
</html>
