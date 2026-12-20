<?php
$pageTitle = 'Settings';
require_once __DIR__ . '/../components/staff-header.php';
if (!is_admin()) { http_response_code(403); exit('Admin only.'); }

$fields = [
    'pharmacy_name' => 'Pharmacy name',
    'pharmacy_phone' => 'Phone number',
    'pharmacy_address' => 'Address',
    'pharmacy_hours' => 'Opening hours',
    'shipping_fee' => 'Delivery fee (Rs.)',
    'free_shipping_over' => 'Free delivery over (Rs.)',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'test_email') {
        require_once dirname(__DIR__) . '/includes/mailer.php';
        $to = trim($_POST['test_to'] ?? '');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Enter a valid email address for the test.');
        } elseif (SMTP_USER === '' || SMTP_PASS === '') {
            flash('error', 'Email is not set up: SMTP_USER and SMTP_PASS are missing in config.local.php, so nothing can be sent.');
        } elseif (send_mail($to, 'Medi-O test email', mail_template('Email is working',
                '<p>This test was sent from ' . e(BASE_URL) . ' at ' . date('j M Y, g:i a') . '. Customers will receive order updates, chat replies and dose reminders the same way.</p>'))) {
            flash('success', 'Test email sent to ' . $to . ' — the mail server accepted it. Check the inbox (and spam folder).');
        } else {
            flash('error', 'The email could not be sent: ' . ($GLOBALS['medio_mail_error'] ?? 'unknown error'));
        }
        redirect('admin/settings.php');
    }
    foreach ($fields as $key => $label) {
        if (isset($_POST[$key])) {
            q('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                [$key, trim($_POST[$key])]);
        }
    }
    flash('success', 'Settings saved.');
    redirect('admin/settings.php');
}
?>
<h1 class="h3 fw-bold mb-4">Pharmacy settings</h1>

<div class="mo-card p-4" style="max-width:640px">
  <form method="post">
    <?= csrf_field() ?>
    <?php foreach ($fields as $key => $label): ?>
      <div class="mb-3">
        <label class="form-label fw-semibold"><?= e($label) ?></label>
        <input name="<?= $key ?>" class="form-control" value="<?= e(setting($key)) ?>">
      </div>
    <?php endforeach; ?>
    <button class="btn mo-btn">Save settings</button>
  </form>
  <hr>
  <h2 class="h6 fw-bold">Check that emails are going out</h2>
  <p class="small text-muted mb-2">Order updates, chat replies and dose reminders are all sent by email. Send yourself a test to confirm it works on this server.</p>
  <form method="post" class="d-flex flex-wrap gap-2 mb-3">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="test_email">
    <input type="email" name="test_to" class="form-control" style="max-width:320px" required placeholder="your@email.com" value="<?= e(SMTP_USER) ?>">
    <button class="btn mo-btn-outline"><i class="bi bi-envelope-check me-1"></i>Send test email</button>
  </form>
  <hr>
  <div class="small text-muted">
    <i class="bi bi-key me-1"></i>API keys (Google, PayHere, Gemini, SMTP) are configured in
    <code>config.local.php</code> on the server — see the README for step-by-step guides.
  </div>
</div>
<?php require_once __DIR__ . '/../components/staff-footer.php'; ?>
