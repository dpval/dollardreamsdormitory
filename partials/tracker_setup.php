<?php /* Shown on the tracker pages until the tracker's tables exist. Ends the page. */ ?>
<div class="title-row"><div>
  <h1><?= e($title) ?></h1>
  <p class="finding">The tracker needs a one-time setup. It takes a few seconds.</p>
</div></div>
<div class="panel" style="max-width:640px">
  <h2>Set up the tracker</h2>
  <p style="margin:8px 0 16px">This adds tenants, payments and expenses to your database. Your bookings are kept.
    Guests marked Paid who are inside their dates will show as staying now. Those past their move-out date go to History.</p>
  <button type="button" class="btn primary" data-post='{"url":"update.php","type":"setup"}'>Set up the tracker</button>
</div>
<?php include __DIR__ . '/admin_bottom.php'; ?>
</body>
</html>
