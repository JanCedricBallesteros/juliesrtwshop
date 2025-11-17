<?php
// Simple SMTP test harness for PHPMailer configuration.
// Upload this file, visit it in browser (e.g. https://yourdomain.com/_Capstone/smtp_test.php)
// Remove after successful configuration.

require_once __DIR__ . '/includes/mailer.php';

$to = isset($_GET['to']) ? trim($_GET['to']) : '';
$action = isset($_GET['send']) ? true : false;
$cfg = mailer_get_config();

function h($v){ return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }

?><!DOCTYPE html>
<html><head><meta charset="utf-8"><title>SMTP Test</title><style>
body{font-family:system-ui,Arial,sans-serif;margin:2rem;max-width:800px;}
input[type=text]{width:100%;padding:.6rem;margin:.3rem 0;}
button{padding:.6rem 1rem;background:#b0302f;color:#fff;border:none;border-radius:4px;cursor:pointer;}
pre{background:#111;color:#eee;padding:1rem;overflow:auto;}
.notice{padding:.75rem 1rem;border-radius:4px;margin:1rem 0;}
.success{background:#e6f7ed;color:#1c6b37;}
.error{background:#fdecea;color:#a42828;}
.code{background:#f5f5f5;padding:.5rem .75rem;border-radius:4px;font-size:.85rem;font-family:monospace;}
</style></head><body>
<h1>SMTP Configuration Test</h1>
<p>Current mail driver: <strong><?= h($cfg['driver']) ?></strong></p>
<ul>
<li>Host: <code><?= h($cfg['host']) ?></code></li>
<li>Port: <code><?= h($cfg['port']) ?></code></li>
<li>Secure: <code><?= h($cfg['secure']) ?></code></li>
<li>Username: <code><?= h($cfg['username']) ?></code></li>
<li>From: <code><?= h($cfg['from_name']) ?> &lt;<?= h($cfg['from_address']) ?>&gt;</code></li>
</ul>
<form method="get">
<label>Test Recipient Email:</label>
<input type="text" name="to" value="<?= h($to) ?>" placeholder="you@example.com" required>
<button type="submit" name="send" value="1">Send Test Email</button>
</form>
<?php
if ($action && $to !== '') {
    $subject = 'SMTP Test - '.date('c');
    $html = '<p>This is a <strong>SMTP test email</strong> from your application.</p><p>Time: '.h(date('r')).'</p>';    
    $ok = sendEmail($to, $to, $subject, $html);
    if ($ok) {
        echo '<div class="notice success">Test email dispatched. Check inbox (and spam). If it does not arrive, inspect mail.log.</div>';
    } else {
        echo '<div class="notice error">sendEmail() returned false. See mail.log for details.</div>';
    }
    $logPath = __DIR__.'/logs/mail.log';
    if (file_exists($logPath)) {
        echo '<h2>Recent mail.log tail</h2><pre>'.h(substr(file_get_contents($logPath), -4000)).'</pre>';    }
}
?>
<p class="code">Security note: Delete this file (smtp_test.php) after confirming SMTP works.</p>
</body></html>
