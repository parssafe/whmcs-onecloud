<?php
if (!defined('WHMCS')) { exit; }
$syncClass = \WHMCS\Module\Server\OneCloud\OneCloudSync::class;
$syncClass::installSchema();
$status = $syncClass::latestStatus();
$schedule = $syncClass::locationSyncSchedule();
$inventorySchedule = \OneCloud_vmInventorySyncSchedule();
$batchSize = $syncClass::locationSyncBatchSize();
$scheduleLabels = ['off' => 'Off', 'one_hour' => 'Every hour', 'three_hours' => 'Every 3 hours', 'six_hours' => 'Every 6 hours', 'twelve_hours' => 'Every 12 hours', 'daily' => 'Daily'];
?>
<h3>Location Synchronization</h3>
<p><?= $e($scheduleLabels[$schedule] ?? $schedule) ?> · <?= (int) $batchSize ?> products per batch · <a href="<?= $e($link . '&view=settings') ?>">Module Settings</a></p>
<dl class="oc-details">
    <dt>Last Location Sync</dt><dd><?= $e($status->finished_at ?: 'Never') ?></dd>
    <dt>Status</dt><dd><?= $e($status->status) ?></dd>
    <dt>Progress</dt><dd><?= (int) $status->products_processed ?> / <?= (int) $status->products_total ?></dd>
    <dt>Last Result</dt><dd><?= $e($status->message) ?></dd>
</dl>
<p><a href="<?= $e($link . '&view=locations') ?>">Manage Shared Locations</a></p>
<?php if (trim((string) $status->warnings) !== ''): ?>
<details><summary>Location Sync Notes</summary><pre class="oc-pre"><?= $e($status->warnings) ?></pre></details>
<?php endif; ?>
