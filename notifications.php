<?php
/* Admin: who gets an email for new bookings and viewing requests, and a test. The settings are in config.php. */
require_once "auth.php";
require_admin_page();
include "db.php";

$to     = $config['notify_emails'] ?? [];
$smtp   = !empty($config['smtp_user']) && !empty($config['smtp_pass']);
$resend = !$smtp && (!empty($config['resend_api_key']) || !empty($config['resend_keys']));
// Resend's test address: one shared key can reach only one person
$sharedKey = array_diff($to, array_keys($config['resend_keys'] ?? []));
$onlyOwner = $resend && count($sharedKey) > 1 && stripos($config['mail_from'] ?? '', '@resend.dev') !== false;

$page = 'emails';
$title = 'Notifications';
$navCounts = admin_counts($conn);
include __DIR__ . '/partials/admin_top.php';
?>
<style>
.emails { max-width: 640px; display: grid; gap: 16px; }
.emails h2 { font-size: 16px; font-weight: 600; }
.emails ul { margin: 8px 0 0; padding: 0; list-style: none; }
.emails li { padding: 8px 0; overflow-wrap: anywhere; }
.emails li + li { border-top: 1px solid var(--rule); }
.emails .meta { margin-top: 8px; overflow-wrap: anywhere; }
#testResult { margin: 12px 0 0; white-space: pre-line; overflow-wrap: anywhere; }
#testResult[hidden] { display: none; }
</style>

<div class="title-row"><div>
  <h1>Notifications</h1>
  <p class="finding">An email goes out for every new booking and viewing request.</p>
</div></div>

<div class="emails">
  <div class="panel">
    <h2>Who receives them</h2>
    <?php if ($to): ?><ul><?php foreach ($to as $address): ?><li><?= e($address) ?></li><?php endforeach; ?></ul>
    <?php else: ?><p class="meta">Nobody yet. Add addresses to notify_emails in config.php.</p><?php endif; ?>
  </div>
  <div class="panel">
    <h2>Sent from</h2>
    <p class="meta"><?= $smtp ? e($config['smtp_user']) : ($resend ? 'Resend, ' . e($config['mail_from']) : 'Not set up. Add smtp_user and smtp_pass to config.php.') ?></p>
    <?php if ($onlyOwner): ?><p class="notice" style="margin:12px 0 0">Resend's test address only reaches the owner of the Resend account. To reach everyone, give each address the key of its own Resend account (resend_keys in config.php), or verify a domain in Resend.</p><?php endif; ?>
  </div>
  <div class="panel">
    <h2>Try it</h2>
    <p class="meta" style="margin-bottom:12px">Sends a short test email to everyone on the list.</p>
    <button type="button" class="btn primary" id="testBtn"<?= $to && ($smtp || $resend) ? '' : ' disabled' ?>>Send a test email</button>
    <p id="testResult" role="status" hidden></p>
  </div>
</div>

<?php include __DIR__ . '/partials/admin_bottom.php'; ?>
<script>
document.getElementById('testBtn').addEventListener('click', (e) => {
  const btn = e.target, out = document.getElementById('testResult');
  const show = (text, bad) => { out.textContent = text; out.className = bad ? 'notice' : ''; out.hidden = false; btn.disabled = false; btn.textContent = 'Send a test email'; };
  btn.disabled = true; btn.textContent = 'Sending…'; out.hidden = true;
  post('update.php', { type: 'test_email' })
    .then(res => res === 'success' ? show('Sent. Check each inbox, and the spam folder the first time.') : show('Not sent to everyone.\n' + res, true))
    .catch(() => show('Network error. Please try again.', true));
});
</script>
</body>
</html>
