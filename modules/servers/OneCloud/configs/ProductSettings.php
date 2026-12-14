<?php
if (!defined('WHMCS')) { exit; }
?>
<div class="onecloud-product-options" data-product-id="<?= $id ?>" data-version="<?= $escape($version) ?>" data-autoload="<?= $saved && !$fresh ? '1' : '0' ?>">
    <div class="form-group">
        <label for="onecloud-native-plan">OneCloud VM Plan</label>
        <select id="onecloud-native-plan" name="packageconfigoption[1]" class="form-control" style="width:480px;max-width:100%">
            <option value="">Select a plan</option>
            <?php foreach ($plans as $planId => $label): ?>
                <option value="<?= $escape($planId) ?>"<?= (string) $planId === $selected ? ' selected' : '' ?>><?= $escape($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <p><button type="button" class="btn btn-default" data-refresh-plans<?= !$saved ? ' disabled' : '' ?>><i class="fas fa-sync" aria-hidden="true"></i> Refresh Plans</button></p>
    <p>Provisioning account: <strong><?= $escape($accountName) ?></strong></p>
    <p data-plan-result role="status" aria-live="polite"<?= $fresh && $selectedMissing ? ' class="text-warning"' : '' ?>><?= !$saved ? 'Save the OneCloud module selection to load this product\'s plans.' : ($fresh && $selectedMissing ? 'The saved plan is not in the cached account catalog. Refresh plans to check availability.' : '') ?></p>
    <?php foreach ([1, 2, 3] as $index): ?>
        <input type="hidden" name="packageconfigoption[<?= $index + 1 ?>]" value="<?= $escape($values[$index]) ?>">
    <?php endforeach; ?>
    <p><a class="btn btn-primary" href="addonmodules.php?module=OneCloud&amp;view=products&amp;product=<?= $id ?>">Manage OneCloud Product</a></p>
</div>
<script src="../modules/servers/OneCloud/assets/js/product-config.js?v=1.0-final"></script>
