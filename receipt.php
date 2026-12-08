<?php
/* Admin: a printable receipt for one recorded payment. */
require_once "auth.php";
require_admin_page();
include "db.php";

$id = (int)($_GET['id'] ?? 0);
$r  = tracker_ready($conn) ? $conn->query("SELECT * FROM tenant_payments WHERE id = $id") : null;
$p  = $r ? $r->fetch_assoc() : null;
$b  = $p ? get_booking($conn, (int)$p['booking_id']) : null;
if (!$b) {
    http_response_code(404);
    exit('Receipt not found');
}
$rows = [
    'Received from' => $b['name'],
    'Unit'          => $b['unit_name'] . ', ' . $b['room_type'],
    'Stay'          => date('j M Y', strtotime($b['calc']['move_in'])) . ' to ' . date('j M Y', strtotime($b['calc']['move_out'])),
    'Paid by'       => $p['method'],
];
if ($p['ref_no']) $rows['Reference no.'] = $p['ref_no'];
?>
<!DOCTYPE html>
<html lang="en-PH">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Receipt <?= receipt_no($id) ?> · Dollar Dreams</title>
<style>
* { box-sizing: border-box; margin: 0; }
body { background: #e9ece3; color: #15261b; font: 15px/1.5 system-ui, "Segoe UI", sans-serif; padding: 24px 16px; }
.paper { max-width: 520px; margin: 0 auto; background: #fff; border-radius: 10px; padding: 32px; }
header { display: flex; align-items: center; gap: 12px; padding-bottom: 20px; border-bottom: 2px solid #163923; }
header img { width: 52px; height: 52px; border-radius: 50%; }
header b { display: block; font-size: 17px; }
header small { color: #536057; }
.no { margin-left: auto; text-align: right; white-space: nowrap; }
h1 { margin: 24px 0 12px; font-size: 22px; }
dl div { display: flex; justify-content: space-between; gap: 16px; padding: 9px 0; border-bottom: 1px solid #eef0ea; }
dt { color: #536057; }
dd { text-align: right; font-weight: 500; overflow-wrap: anywhere; }
.amount { display: flex; justify-content: space-between; align-items: baseline; margin-top: 20px; font-size: 24px; font-weight: 600; }
.sign { width: 220px; margin: 64px 0 0 auto; padding-top: 6px; border-top: 1px solid #15261b; text-align: center; color: #536057; }
.tools { max-width: 520px; margin: 16px auto 0; text-align: right; }
button { height: 40px; padding: 0 18px; border: 0; border-radius: 6px; background: #163923; color: #fff; font: inherit; font-weight: 500; cursor: pointer; }
@media print { body { background: none; padding: 0; } .paper { max-width: none; padding: 0; } .tools { display: none; } }
</style>
</head>
<body>
<main class="paper">
  <header>
    <img src="image/logo.jpg" alt="">
    <div><b>Dollar Dreams Dormitory</b><small>1655 Taft Avenue, Malate, City of Manila</small></div>
    <div class="no"><small>No.</small><b><?= receipt_no($id) ?></b></div>
  </header>
  <h1>Payment receipt</h1>
  <dl>
    <div><dt>Date paid</dt><dd><?= date('j F Y', strtotime($p['paid_on'])) ?></dd></div>
    <?php foreach ($rows as $k => $v): ?><div><dt><?= $k ?></dt><dd><?= e($v) ?></dd></div><?php endforeach; ?>
  </dl>
  <p class="amount"><span>Amount</span><span>₱<?= number_format((float)$p['amount'], 2) ?></span></p>
  <p class="sign">Received by</p>
</main>
<p class="tools"><button type="button" onclick="print()">Print or save as PDF</button></p>
</body>
</html>
