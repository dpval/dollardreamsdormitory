<?php
/* Admin: one tenant. Stay, payment schedule, payments received, and notes. */
require_once "auth.php";
require_admin_page();
include "db.php";

$id = (int)($_GET['id'] ?? 0);
if (!tracker_ready($conn)) {
    header('Location: tenants.php');
    exit;
}
$b = get_booking($conn, $id);
if (!$b) {
    http_response_code(404);
}

$page = 'tenants';
$title = $b ? $b['name'] : 'Tenant not found';
$navCounts = admin_counts($conn);
include __DIR__ . '/partials/admin_top.php';

if (!$b) {
    echo '<div class="title-row"><h1>Tenant not found</h1></div><p><a class="card-link" href="tenants.php">Back to Tenants</a></p>';
    include __DIR__ . '/partials/admin_bottom.php';
    exit('</body></html>');
}

$calc     = $b['calc'];
$schedule = payment_schedule($b);
$payments = $conn->query("SELECT * FROM tenant_payments WHERE booking_id = $id ORDER BY paid_on DESC, id DESC")->fetch_all(MYSQLI_ASSOC);
$next     = array_values(array_filter($schedule, fn($r) => $r['left'] > 0))[0] ?? null;
$owes     = $calc['balance'] > 0;
$today    = date('Y-m-d');

$stayPill = ['none' => ['warn', 'Not checked in'], 'in' => ['pos', 'Staying now'], 'out' => ['', 'Moved out']][$b['stay']];
if ($calc['status'] === 'OVERSTAY') $stayPill = ['neg', 'Past move-out'];
$pill = ['paid' => ['pos', 'Paid'], 'late' => ['neg', 'Late'], 'due' => ['warn', 'Due'], 'upcoming' => ['', 'Upcoming']];
$rateUnit = ['daily' => 'a day', 'weekly' => 'a week', 'monthly' => 'a month'][$calc['tier']];
$stayBtn = fn($action) => e(json_encode(['url' => 'update.php', 'type' => 'stay', 'id' => $id, 'action' => $action]));
?>
<style>
.back { display: inline-block; margin-bottom: 12px; color: var(--muted); }
.back:hover { text-decoration: underline; }
.title-row .pill { margin-left: 8px; vertical-align: middle; }
.title-row .actions { display: flex; gap: 8px; flex-wrap: wrap; }
.kpis { margin-bottom: 24px; }
.split { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 24px; align-items: start; }
.split h2 { font-size: 16px; font-weight: 600; margin-bottom: 8px; }
.split section + section, .split aside .panel + h2 { margin-top: 24px; }
td { vertical-align: middle; }
.actions { display: flex; gap: 6px; justify-content: flex-end; }
.pay { display: grid; gap: 12px; }
.pay .input, .notes textarea { width: 100%; }
.pay .two { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.notes { display: grid; gap: 12px; }
.notes textarea { min-height: 96px; padding: 10px 12px; height: auto; resize: vertical; }
.room-photo img { display: block; width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 6px; margin-bottom: 16px; }
.facts { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 8px 16px; }
.facts dt { color: var(--muted); }
.facts a { text-decoration: underline; text-underline-offset: 3px; }
@media (max-width: 1100px) { .split { grid-template-columns: minmax(0, 1fr); } }
</style>

<a class="back" href="tenants.php">← Tenants</a>
<div class="title-row">
  <div>
    <h1><?= e($b['name']) ?><span class="pill <?= $stayPill[0] ?>"><?= $stayPill[1] ?></span></h1>
    <p class="finding"><?= e($b['unit_name']) ?> · <?= e(room_label($b)) ?> · <a href="tel:<?= e($b['mobile']) ?>"><?= e($b['mobile']) ?></a></p>
  </div>
  <div class="actions">
    <?php if ($b['stay'] === 'none'): ?>
      <button type="button" class="btn primary" data-post="<?= $stayBtn('in') ?>" data-confirm="Check in <?= e($b['name']) ?> now?">Check in</button>
    <?php elseif ($b['stay'] === 'in'): ?>
      <button type="button" class="btn ghost" data-post="<?= $stayBtn('undo_in') ?>" data-confirm="Undo the check-in? The guest goes back to Arriving. Payments are kept.">Undo check-in</button>
      <button type="button" class="btn" data-post="<?= $stayBtn('out') ?>" data-confirm="Check out <?= e($b['name']) ?>?<?= $owes ? ' They still owe ' . peso($calc['balance']) . '.' : '' ?> This frees the bed.">Check out</button>
    <?php else: ?>
      <button type="button" class="btn" data-post="<?= $stayBtn('undo_out') ?>" data-confirm="Undo the check-out? The guest takes a bed again.">Undo check-out</button>
    <?php endif; ?>
  </div>
</div>

<div class="kpis">
  <div class="kpi"><div class="kpi-label">Total for the stay</div><div class="kpi-value"><?= peso($calc['total']) ?></div><div class="delta"><?= peso($calc['rate']) ?> <?= $rateUnit ?></div></div>
  <div class="kpi"><div class="kpi-label">Received</div><div class="kpi-value"><?= peso((float)$b['paid_so_far'] + (float)$b['reservation_fee']) ?></div><div class="delta">with the <?= peso($b['reservation_fee']) ?> reservation fee</div></div>
  <div class="kpi"><div class="kpi-label">Balance</div><div class="kpi-value"><?= peso($calc['balance']) ?></div><div class="delta"><?= $next ? peso($next['left']) . ' due ' . date('j M Y', strtotime($next['due'])) : 'fully paid' ?></div></div>
</div>

<div class="split">
  <div>
    <section aria-labelledby="schedHead">
      <h2 id="schedHead">Payment schedule</h2>
      <div class="table-wrap"><table>
        <thead><tr><th>Due</th><th>For</th><th class="n">Amount</th><th class="n">Left to pay</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($schedule as $r): ?>
          <tr>
            <td class="num"><?= date('j M Y', strtotime($r['due'])) ?></td>
            <td><?= $r['label'] ?></td>
            <td class="n"><?= peso($r['amount']) ?></td>
            <td class="n"><?= $r['left'] > 0 ? peso($r['left']) : '<span class="dash">—</span>' ?></td>
            <td><span class="pill <?= $pill[$r['state']][0] ?>"><?= $pill[$r['state']][1] ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>

    <section aria-labelledby="payHead">
      <h2 id="payHead">Payments received</h2>
      <div class="table-wrap"><table>
        <thead><tr><th>Paid on</th><th>How</th><th>Reference no.</th><th class="n">Amount</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($payments as $p): ?>
          <tr>
            <td class="num"><?= date('j M Y', strtotime($p['paid_on'])) ?></td>
            <td><?= e($p['method']) ?></td>
            <td class="num"><?= $p['ref_no'] ? e($p['ref_no']) : '<span class="dash">—</span>' ?></td>
            <td class="n"><?= peso($p['amount']) ?></td>
            <td><div class="actions">
              <a class="btn small" href="receipt.php?id=<?= (int)$p['id'] ?>" target="_blank" rel="noopener">Receipt</a>
              <button type="button" class="btn small danger" data-post='{"url":"delete.php","type":"payment","id":<?= (int)$p['id'] ?>}' data-confirm="Remove this <?= peso($p['amount']) ?> payment? The balance goes back up.">Remove</button>
            </div></td>
          </tr>
        <?php endforeach; ?>
        <?php if ((float)$b['reservation_fee'] > 0): ?>
          <tr>
            <td class="num"><?= date('j M Y', strtotime($b['created_at'])) ?></td>
            <td>Reservation fee</td>
            <td class="num"><?= e($b['ref_admin'] ?: $b['ref_guest']) ?: '<span class="dash">—</span>' ?></td>
            <td class="n"><?= peso($b['reservation_fee']) ?></td>
            <td></td>
          </tr>
        <?php elseif (!$payments): ?>
          <tr><td colspan="5"><p class="empty">No payments yet.</p></td></tr>
        <?php endif; ?>
        </tbody>
      </table></div>
    </section>
  </div>

  <aside>
    <?php if ($owes): ?>
    <h2 id="pay">Add a payment</h2>
    <div class="panel">
      <form class="pay" data-ajax action="save.php">
        <input type="hidden" name="type" value="payment">
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="two">
          <div class="field"><label for="pAmount">Amount (₱)</label><input class="input" id="pAmount" name="amount" type="number" min="0.01" step="0.01" max="<?= $calc['balance'] ?>" value="<?= $next['left'] ?? $calc['balance'] ?>" required></div>
          <div class="field"><label for="pDate">Paid on</label><input class="input" id="pDate" name="paid_on" type="date" value="<?= $today ?>" max="<?= $today ?>" required></div>
        </div>
        <div class="field"><label for="pMethod">How</label>
          <select class="input" id="pMethod" name="method"><?php foreach (PAYMENT_METHODS as $m): ?><option><?= $m ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="pRef">Reference no.</label><input class="input" id="pRef" name="ref_no" autocomplete="off" maxlength="40">
          <span class="hint">Needed for GCash. Leave it empty for cash.</span></div>
        <button type="submit" class="btn primary">Save payment</button>
      </form>
    </div>
    <?php endif; ?>

    <h2>Stay</h2>
    <div class="panel">
      <?php if ($b['unit_image']): ?><a class="room-photo" href="<?= e($b['unit_image']) ?>" target="_blank" rel="noopener"><img src="<?= e($b['unit_image']) ?>" alt="The reserved room" loading="lazy"></a><?php endif; ?>
      <dl class="facts">
        <dt>Room</dt><dd><?= e($b['unit_name'] . ' · ' . $b['description']) ?></dd>
        <?php if (bed_levels($b['room_type'], $b['description'])): ?><dt>Bed</dt><dd><?= $b['bed'] ? e($b['bed']) . ' bed' : 'Not set' ?></dd><?php endif; ?>
        <dt>Move in</dt><dd><?= date('j M Y', strtotime($calc['move_in'])) ?></dd>
        <dt>Move out</dt><dd><?= date('j M Y', strtotime($calc['move_out'])) ?></dd>
        <dt>Length</dt><dd><?= e($calc['term_text']) ?></dd>
        <?php if ($b['checked_in_at']): ?><dt>Checked in</dt><dd><?= date('j M Y', strtotime($b['checked_in_at'])) ?></dd><?php endif; ?>
        <?php if ($b['checked_out_at']): ?><dt>Checked out</dt><dd><?= date('j M Y', strtotime($b['checked_out_at'])) ?></dd><?php endif; ?>
        <?php if ($b['email']): ?><dt>Email</dt><dd><?= e($b['email']) ?></dd><?php endif; ?>
        <dt>Change</dt><dd><a href="track_booking.php#booking-<?= $id ?>">Dates, rate, bed or extend</a></dd>
        <?php if ($b['id_upload']): ?><dt>ID</dt><dd><a href="view_file.php?id=<?= $id ?>&amp;type=id" target="_blank" rel="noopener">Open</a></dd><?php endif; ?>
      </dl>
    </div>

    <h2>Notes</h2>
    <div class="panel">
      <form class="notes" data-ajax action="update.php">
        <input type="hidden" name="type" value="remarks">
        <input type="hidden" name="id" value="<?= $id ?>">
        <label class="sr-only" for="remarks">Notes about this tenant</label>
        <textarea class="input" id="remarks" name="remarks" maxlength="2000" placeholder="Only admins see this"><?= e($b['remarks']) ?></textarea>
        <button type="submit" class="btn">Save notes</button>
      </form>
    </div>
  </aside>
</div>

<?php include __DIR__ . '/partials/admin_bottom.php'; ?>
</body>
</html>
