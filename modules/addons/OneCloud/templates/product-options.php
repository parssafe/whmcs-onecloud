<?php if (!defined('WHMCS')) { exit; }
?>
<section id="oc-product-options" class="oc-management-section">
    <?php if ($tab === 'os'): ?>
    <form data-admin-form="bulkOptions">
        <input type="hidden" name="scope" value="all">
        <input type="hidden" name="kind" value="vmOSimage">
        <div class="oc-form"><label>Shared operating system option<select name="option_id" required><option value="">Select existing option</option><?php foreach ($options as $option): if (explode('|', $option->optionname, 2)[0] !== 'vmOSimage') { continue; } ?><option value="<?= (int) $option->id ?>" <?= (int) $option->id === $preferredOs ? 'selected' : '' ?>>#<?= (int) $option->id ?> <?= $e($option->group_name . ' / ' . $option->optionname) ?></option><?php endforeach; ?></select></label></div>
        <label class="oc-check"><input type="checkbox" name="confirm_binding" value="1" required> Confirm changes to this shared OS option across all OneCloud products and accounts.</label>
        <div class="oc-actions"><button type="submit">Apply OS Option to All Products</button><button type="submit" data-form-action="syncSharedOs">Sync Shared OS Catalog</button></div>
    </form>
    <details class="oc-advanced"><summary>Create an OS Option</summary><form data-admin-form="createSharedOs"><button type="submit">Create Global OS Option</button></form></details>
    <form data-admin-form="saveOsPolicy"><?= \WHMCS\Module\Server\OneCloud\OsPolicy::render() ?><button type="submit">Save OS availability</button></form>
    <?php elseif ($tab === 'locations'): ?>
    <form data-admin-form="bulkOptions">
        <input type="hidden" name="scope" value="all">
        <input type="hidden" name="kind" value="location">
        <label class="oc-check"><input type="checkbox" name="confirm_binding" value="1" required> Sync all OneCloud products across all accounts and share compatible location sets.</label>
        <button type="submit">Auto-Configure Shared Locations</button>
    </form>
    <?php else: ?>
    <form data-admin-form="bulkOptions">
        <input type="hidden" name="scope" value="all">
        <input type="hidden" name="kind" value="ipv4">
        <div class="oc-form"><label>Approved provider cost (USD / month)<input type="number" value="5.00" readonly></label></div>
        <?php $priceFields(); ?>
        <label class="oc-check"><input type="checkbox" name="confirm_binding" value="1" required> Apply across all accounts to plans without included IPv4. Default: Add IPv4, removable. Existing option prices are preserved.</label>
        <button type="submit">Configure Optional IPv4</button>
    </form>
    <?php endif; ?>
    <div data-option-results role="status" aria-live="polite"></div>
    <?php if ($tab === 'locations'): ?><details class="oc-advanced"><summary>Advanced: Product Location Mapping</summary>
    <form data-admin-form="productOptions"><input type="hidden" name="kind" value="location"><div class="oc-form"><label>Product<select name="productid" required><option value="">Select product</option><?php foreach ($products as $product): ?><option value="<?= (int) $product->id ?>"><?= $e($product->name) ?></option><?php endforeach; ?></select></label><label>Configurable option<select name="option_id"><option value="">Select existing option</option><?php foreach ($options as $option): if (explode('|', $option->optionname, 2)[0] !== 'location') { continue; } ?><option value="<?= (int) $option->id ?>" data-kind="location">#<?= (int) $option->id ?> <?= $e($option->group_name . ' / ' . $option->optionname) ?></option><?php endforeach; ?></select></label></div>
        <label class="oc-check"><input type="checkbox" name="confirm_binding" value="1"> Rebind this product and migrate matching customer option selections, without changing service amounts.</label>
        <div class="oc-actions"><button type="submit" name="option_action" value="bind">Link Selected Option</button><button type="submit" name="option_action" value="locations">Sync Product Locations</button></div>
    </form>
    </details><?php endif; ?>
    <?php if ($tab !== 'ipv4'): ?><h4>Existing <?= $tab === 'os' ? 'Operating System' : 'Location' ?> Options</h4><div class="oc-table-scroll"><table data-local-table><thead><tr><th>Option ID</th><th>Group</th><th>Option</th></tr></thead><tbody><?php foreach ($options as $option): if (explode('|', $option->optionname, 2)[0] !== ($tab === 'os' ? 'vmOSimage' : 'location')) { continue; } ?><tr><td>#<?= (int) $option->id ?></td><td><a href="configproductoptions.php?action=managegroup&amp;id=<?= (int) $option->gid ?>"><?= $e($option->group_name) ?></a></td><td><?= $e($option->optionname) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
