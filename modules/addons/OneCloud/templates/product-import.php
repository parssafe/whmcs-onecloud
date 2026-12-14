<?php if (!defined('WHMCS')) { exit; }
?>
<section id="oc-product-import" class="oc-management-section">
    <form data-admin-form="importPreview"><div class="oc-form"><label>Catalog account<select name="account"><?php $accountOptions(); ?></select></label></div>
        <div class="oc-form"><?php foreach (\WHMCS\Module\Addon\OneCloud\ProductImport::FAMILIES as $family => $familyLabel): ?><label><?= $e($familyLabel) ?> product group<select name="groups[<?= $e($family) ?>]" <?= $family === 'STORAGE' ? '' : 'required' ?>><option value="">Select group</option><?php foreach ($groups as $group): ?><option value="<?= (int) $group->id ?>"><?= $e($group->name) ?></option><?php endforeach; ?></select></label><?php endforeach; ?></div>
        <label>Shared OS option<select name="os_option"><option value="0">Global shared OS default</option><?php foreach ($options as $option): if (explode('|', $option->optionname, 2)[0] !== 'vmOSimage') { continue; } ?><option value="<?= (int) $option->id ?>">#<?= (int) $option->id ?> <?= $e($option->group_name) ?></option><?php endforeach; ?></select></label>
        <label class="oc-check"><input type="checkbox" name="rename_existing" value="1" checked> Apply previewed ocx / ocxp / ocxd / ocxs names to existing selected products</label>
        <input type="hidden" name="update_prices" value="1">
        <?php $priceFields(); ?><button type="submit">Preview Import & Purchase Prices</button>
    </form>
    <script type="application/json" data-import-families><?= \OneCloud_jsonForScript(\WHMCS\Module\Addon\OneCloud\ProductImport::FAMILIES) ?></script>
    <form data-admin-form="importApply" data-import-preview hidden><input name="preview_token" type="hidden"><div data-import-items></div><button type="submit">Import / Update Selected Plans & Prices</button></form>
    <div data-import-progress hidden><progress value="0" max="1" aria-label="Product import progress" style="width:100%"></progress><p data-import-status role="status" aria-live="polite"></p><button type="button" data-import-pause>Pause Import</button><button type="button" data-import-retry hidden>Retry Incomplete Products</button></div>
    <div data-import-results></div>
</section>
