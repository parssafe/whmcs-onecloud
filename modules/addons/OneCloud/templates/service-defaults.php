<?php if (!defined('WHMCS')) { exit; }
use WHMCS\Module\Addon\OneCloud\ProductManager;
?>
<section id="oc-product-defaults" class="oc-management-section">
    <form data-admin-form="saveProductDefaults">
        <input type="hidden" name="version" value="<?= $e(hash('sha256', json_encode($defaults))) ?>">
        <input type="hidden" name="account" value="<?= $e($defaultAccount) ?>">
        <div class="oc-form"><label>Hostname prefix<input name="hostname_prefix" maxlength="32" pattern="[a-zA-Z0-9][a-zA-Z0-9-]{0,31}" value="<?= $e($defaults['hostname_prefix']) ?>" required></label><label>Project<select name="project"><option value="000-000">Main project (default) | 000-000</option><?php if ($defaults['project'] !== '000-000'): ?><option selected value="<?= $e($defaults['project']) ?>"><?= $e($defaults['project']) ?></option><?php endif; ?></select></label><button type="button" data-project-catalog>Refresh Projects</button></div>
        <p data-catalog-status role="status"></p>
        <label class="oc-check"><input type="checkbox" name="bandwidth_suspend" value="1" <?= $defaults['bandwidth_suspend'] ? 'checked' : '' ?>> Provider bandwidth auto-suspend after provisioning</label>
        <fieldset><legend>Client permissions - all products</legend><div class="oc-feature-grid"><?php foreach (ProductManager::FEATURES as $feature): ?><label class="oc-check"><input type="checkbox" name="features[<?= $e($feature) ?>]" value="1" <?= !empty($defaults['features'][$feature]) ? 'checked' : '' ?>> <?= $e(ucfirst($feature)) ?></label><?php endforeach; ?></div></fieldset>
        <button type="submit">Save Global Service Settings</button>
    </form>
</section>
