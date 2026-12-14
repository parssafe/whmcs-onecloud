<?php
if (!defined('WHMCS')) { exit; }
if ($tab === 'diagnostics') { include __DIR__ . '/diagnostics.php'; return; }
$syncClass = \WHMCS\Module\Server\OneCloud\OneCloudSync::class;
$apiClass = \WHMCS\Module\Server\OneCloud\OneCloud::class;
$schedules = ['off' => 'Off', 'one_hour' => 'Every hour', 'three_hours' => 'Every 3 hours', 'six_hours' => 'Every 6 hours', 'twelve_hours' => 'Every 12 hours', 'daily' => 'Daily'];
?>
<form data-admin-form="saveSettings">
    <input type="hidden" name="settings_section" value="<?= $tab === 'api' ? 'api' : 'automation' ?>">
    <?php if ($tab === 'settings'): ?>
    <div class="oc-form">
        <?php foreach (['location_schedule' => ['Location sync', $syncClass::locationSyncSchedule()], 'inventory_schedule' => ['VM inventory', \OneCloud_vmInventorySyncSchedule()]] as $field => $value): ?>
        <label><?= $e($value[0]) ?><select name="<?= $e($field) ?>"><?php foreach ($schedules as $id => $label): ?><option value="<?= $e($id) ?>" <?= $id === $value[1] ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?></select></label>
        <?php endforeach; ?>
        <label>Products per batch<select name="batch_size"><?php foreach ([3, 5, 10, 15, 30] as $size): ?><option value="<?= $size ?>" <?= $size === $syncClass::locationSyncBatchSize() ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?></select></label>
    </div>
    <label class="oc-check"><input type="checkbox" name="stock_sync" value="1" <?= $apiClass::addonSetting('ProductStockSync', 'on') !== 'off' ? 'checked' : '' ?>> Automatic provider stock control</label>
    <?php else: ?>
    <div class="oc-form"><label>Prefer IPv4<select name="prefer_ipv4"><option value="on" <?= $apiClass::addonSetting('PreferIpv4', 'on') !== 'off' ? 'selected' : '' ?>>On</option><option value="off" <?= $apiClass::addonSetting('PreferIpv4', 'on') === 'off' ? 'selected' : '' ?>>Off</option></select></label><label class="oc-check"><input type="checkbox" name="api_debug" value="1" <?= $apiClass::addonSetting('ApiDebug') === 'on' ? 'checked' : '' ?>> API diagnostic logging</label></div>
    <?php endif; ?>
    <button type="submit">Save Settings</button>
</form>
