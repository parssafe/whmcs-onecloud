<?php if (!defined('WHMCS')) { exit; }
use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Runtime;
?>
<section id="oc-traffic-email" class="oc-management-section">
    <?php $notifications = Runtime::notifications(); $email = Runtime::read('traffic.email'); if (!$email) { $native = Capsule::table('tblemailtemplates')->where('type', 'product')->where('name', 'OneCloud Datatraffic Notification')->first(); $email = ['subject' => $native->subject ?? '', 'body' => $native->message ?? '']; } ?>
    <form data-admin-form="saveTrafficEmail"><div class="oc-form"><label class="oc-check"><input type="checkbox" name="notify" value="1" <?= !empty($notifications['enabled']) ? 'checked' : '' ?>> Traffic warning email - all services</label><label>Traffic consumed %<input type="number" name="threshold" min="1" max="100" step="0.1" value="<?= $e($notifications['threshold']) ?>" required></label></div><label>Subject<input name="subject" dir="auto" maxlength="500" value="<?= $e($email['subject']) ?>" required></label><label>Message (HTML / WHMCS merge fields)<textarea name="body" rows="8" dir="auto" maxlength="24000" required><?= $e($email['body']) ?></textarea></label><p class="oc-muted"><code>{$client_first_name}</code> <code>{$service_domain}</code> <code>{$service_ip}</code> <code>{$bwused}</code> <code>{$signature}</code></p><button type="submit">Save Traffic Email</button></form>
</section>
