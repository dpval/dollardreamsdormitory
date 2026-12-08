<?php
/* Admin: bills for the units, one time or repeating. */
require_once "auth.php";
require_admin_page();
include "db.php";

$page = 'expenses';
$title = 'Expenses';
$navCounts = admin_counts($conn);
if (!tracker_ready($conn)) {
    include __DIR__ . '/partials/admin_top.php';
    include __DIR__ . '/partials/tracker_setup.php';
    exit;
}

$today = date('Y-m-d');
$month = date('Y-m');
// unpaid first, oldest due date on top; then paid, newest on top
$bills  = $conn->query("SELECT * FROM expenses WHERE paid_on IS NULL ORDER BY due_date ASC, id ASC")->fetch_all(MYSQLI_ASSOC);
$paid   = $conn->query("SELECT * FROM expenses WHERE paid_on IS NOT NULL ORDER BY paid_on DESC, id DESC")->fetch_all(MYSQLI_ASSOC);
$sum    = fn($rows) => array_sum(array_map(fn($x) => (float)$x['amount'], $rows));
$late   = array_filter($bills, fn($x) => $x['due_date'] < $today);
$paidMonth = array_filter($paid, fn($x) => substr($x['paid_on'], 0, 7) === $month);
$codes  = array_unique(array_column($conn->query("SELECT unit_name FROM units ORDER BY unit_name")->fetch_all(MYSQLI_ASSOC), 'unit_name'));

$state = function ($x) use ($today) {
    if ($x['paid_on']) return ['pos', 'Paid ' . date('j M', strtotime($x['paid_on']))];
    if ($x['due_date'] < $today) return ['neg', 'Overdue'];
    return $x['due_date'] <= date('Y-m-d', strtotime('+7 days')) ? ['warn', 'Due soon'] : ['', 'Upcoming'];
};
include __DIR__ . '/partials/admin_top.php';
?>
<style>
.kpis { margin-bottom: 24px; }
.split { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 24px; align-items: start; }
.split h2 { font-size: 16px; font-weight: 600; margin-bottom: 8px; }
td { vertical-align: middle; }
.actions { display: flex; gap: 6px; justify-content: flex-end; }
.bill { display: grid; gap: 12px; }
.bill .input { width: 100%; }
.bill .two { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
@media (max-width: 1100px) { .split { grid-template-columns: minmax(0, 1fr); } .split aside { order: -1; } }
</style>

<div class="title-row"><div>
  <h1>Expenses</h1>
  <p class="finding"><?= $late ? '<b>' . count($late) . ' overdue</b>, ' . peso($sum($late)) : 'Nothing overdue' ?></p>
</div></div>

<div class="kpis">
  <div class="kpi"><div class="kpi-label">To pay</div><div class="kpi-value"><?= peso($sum($bills)) ?></div><div class="delta"><?= count($bills) ?> unpaid <?= count($bills) === 1 ? 'bill' : 'bills' ?></div></div>
  <div class="kpi"><div class="kpi-label">Paid in <?= date('F') ?></div><div class="kpi-value"><?= peso($sum($paidMonth)) ?></div><div class="delta">by the day it was paid</div></div>
  <div class="kpi"><div class="kpi-label">Paid, all time</div><div class="kpi-value"><?= peso($sum($paid)) ?></div><div class="delta"><?= count($paid) ?> <?= count($paid) === 1 ? 'bill' : 'bills' ?></div></div>
</div>

<div class="split">
  <section aria-labelledby="billsHead">
    <h2 id="billsHead">Bills</h2>
    <div class="table-wrap"><table>
      <thead><tr><th>Bill</th><th>Due</th><th>Status</th><th class="n">Amount</th><th><span class="sr-only">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach (array_merge($bills, $paid) as $x): $id = (int)$x['id']; [$cls, $txt] = $state($x); ?>
        <tr>
          <td><?= e($x['category']) ?><span class="sub"><?= e(implode(' · ', array_filter([$x['unit_name'] ?: 'All units', $x['repeats'] === 'none' ? '' : EXPENSE_REPEATS[$x['repeats']], $x['notes']]))) ?></span></td>
          <td class="num"><?= date('j M Y', strtotime($x['due_date'])) ?></td>
          <td><span class="pill <?= $cls ?>"><?= $txt ?></span></td>
          <td class="n"><?= peso($x['amount']) ?></td>
          <td><div class="actions">
            <button type="button" class="btn small<?= $x['paid_on'] ? '' : ' primary' ?>" data-post='{"url":"update.php","type":"expense","id":<?= $id ?>,"paid":"<?= $x['paid_on'] ? 0 : 1 ?>"}'><?= $x['paid_on'] ? 'Undo' : 'Mark paid' ?></button>
            <button type="button" class="btn small danger" data-post='{"url":"delete.php","type":"expense","id":<?= $id ?>}' data-confirm="Delete this <?= e($x['category']) ?> bill of <?= peso($x['amount']) ?>?">Delete</button>
          </div></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$bills && !$paid): ?><tr><td colspan="5"><p class="empty">No bills yet. Add the first one with the form.</p></td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <aside>
    <h2>Add a bill</h2>
    <div class="panel">
      <form class="bill" data-ajax action="save.php">
        <input type="hidden" name="type" value="expense">
        <div class="two">
          <div class="field"><label for="xCat">Category</label><select class="input" id="xCat" name="category"><?php foreach (EXPENSE_CATEGORIES as $c): ?><option><?= $c ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="xUnit">Unit</label><select class="input" id="xUnit" name="unit_name"><option value="">All units</option><?php foreach ($codes as $c): ?><option><?= e($c) ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="two">
          <div class="field"><label for="xAmount">Amount (₱)</label><input class="input" id="xAmount" name="amount" type="number" min="0.01" step="0.01" required></div>
          <div class="field"><label for="xDue">Due date</label><input class="input" id="xDue" name="due_date" type="date" value="<?= $today ?>" required></div>
        </div>
        <div class="field"><label for="xRepeat">Repeats</label>
          <select class="input" id="xRepeat" name="repeats"><?php foreach (EXPENSE_REPEATS as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select>
          <span class="hint">When you mark a repeating bill as paid, the next one is added for you.</span></div>
        <div class="field"><label for="xNotes">Note (optional)</label><input class="input" id="xNotes" name="notes" maxlength="255"></div>
        <button type="submit" class="btn primary">Add bill</button>
      </form>
    </div>
  </aside>
</div>

<?php include __DIR__ . '/partials/admin_bottom.php'; ?>
</body>
</html>
