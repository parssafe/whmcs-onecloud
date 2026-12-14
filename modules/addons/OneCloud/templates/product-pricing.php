<?php if (!defined('WHMCS')) { exit; }
?>
<section id="oc-product-pricing" class="oc-management-section">
    <form data-admin-form="pricePreview"><?php $priceFields(); ?>
        <label class="oc-check"><input type="checkbox" name="include_ipv4" value="1" checked> Include managed Optional IPv4 purchase prices</label>
        <fieldset><legend>Billing cycles (monthly USD cost × months)</legend><div class="oc-feature-grid"><?php foreach (['monthly' => 1, 'quarterly' => 3, 'semiannually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36] as $cycle => $months): ?><label class="oc-check"><input type="checkbox" name="cycles[]" value="<?= $e($cycle) ?>" <?= $cycle === 'monthly' ? 'checked' : '' ?>><?= $e(ucfirst($cycle)) ?> (<?= $months ?>)</label><?php endforeach; ?></div></fieldset>
        <button type="submit">Preview Purchase Prices</button>
    </form>
    <form data-admin-form="priceApply" data-price-preview hidden><input type="hidden" name="preview_token"><div data-price-items></div><button type="submit">Apply Selected Purchase Prices</button></form>
</section>
