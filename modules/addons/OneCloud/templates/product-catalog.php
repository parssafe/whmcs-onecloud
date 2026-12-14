<?php if (!defined('WHMCS')) { exit; }
use WHMCS\Module\Server\OneCloud\Runtime;
?>
<section id="oc-product-settings" class="oc-management-section">
    <div class="oc-catalog-toolbar"><form data-admin-form="stockSync"><button type="submit">Sync Provider Stock</button></form>
    <?php $stockRun = Runtime::read('stock.batch'); if (!empty($stockRun['at'])): ?><span class="oc-muted">Last batch: <?= $e(gmdate('Y-m-d H:i:s', $stockRun['at'])) ?> UTC</span><?php endif; ?></div>
    <details data-stock-details class="oc-advanced"><summary>Stock Sync Results</summary><div data-stock-results role="status" aria-live="polite"><?php foreach ($stockRun['results'] ?? [] as $stockResult): ?><p>#<?= (int) $stockResult['product'] ?>: <?= $e($stockResult['state']) ?><?= !empty($stockResult['warning']) ? ' - ' . $e($stockResult['warning']) : '' ?></p><?php endforeach; ?></div></details>
    <form data-admin-form="productLoad" hidden><input type="hidden" name="productid" value="<?= (int) $selectedProduct ?: '' ?>"><button type="submit">Load Settings</button></form>
    <form data-admin-form="productSave" class="oc-inline-editor" hidden>
        <div class="oc-actions"><h3 data-product-editor-title>Plan Mapping</h3><button type="button" data-close-product title="Close editor" aria-label="Close product editor"><?= $icon('x') ?></button></div>
        <input type="hidden" name="productid"><input type="hidden" name="version">
        <div class="oc-form"><label>Catalog account<select name="account"><?php $accountOptions(); ?></select></label><label>VM plan<select name="plan" required></select></label><button type="button" data-product-catalog>Refresh Catalog</button></div><p data-catalog-status role="status"></p>
        <button type="submit">Save Plan Mapping</button>
    </form>
    <div class="oc-table-scroll"><table data-local-table><thead><tr><th>Product</th><th>VM Plan</th><th>Available locations</th><th>Hidden locations</th><th>Actions</th></tr></thead><tbody><?php foreach (\OneCloud_locationProductSummaryRows() as $row): ?><tr><td><?= $e($row['product_name']) ?> <small>#<?= (int) $row['product_id'] ?></small></td><td><?= $e($row['plan_id']) ?></td><td><?= (int) $row['active'] ?></td><td><?= (int) $row['hidden'] ?></td><td><div class="oc-row-actions"><button type="button" data-edit-product="<?= (int) $row['product_id'] ?>" data-product-name="<?= $e($row['product_name']) ?>" title="Edit plan mapping" aria-label="Edit <?= $e($row['product_name']) ?>"><?= $icon('pencil') ?></button><a href="configproducts.php?action=edit&amp;id=<?= (int) $row['product_id'] ?>" title="Open WHMCS product" aria-label="Open <?= $e($row['product_name']) ?> in WHMCS"><?= $icon('external-link') ?></a></div></td></tr><?php endforeach; ?></tbody></table></div>
</section>
