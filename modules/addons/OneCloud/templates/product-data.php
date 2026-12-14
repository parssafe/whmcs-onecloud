<?php
if (!defined('WHMCS')) { exit; }
use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Accounts;
use WHMCS\Module\Server\OneCloud\Runtime;
use WHMCS\Module\Server\OneCloud\SharedOptions;
use WHMCS\Module\Addon\OneCloud\ProductManager;
require_once dirname(__DIR__) . '/lib/ProductManager.php';
require_once dirname(__DIR__) . '/lib/ProductImport.php';
$products = $tab === 'locations' ? Capsule::table('tblproducts')->where('servertype', 'OneCloud')->orderBy('id')->get() : [];
$groups = $tab === 'import' ? Capsule::table('tblproductgroups')->orderBy('id')->get() : [];
$options = in_array($tab, ['import', 'os', 'locations'], true) ? SharedOptions::inventory() : [];
$accounts = in_array($tab, ['products', 'import'], true) ? Accounts::list() : [];
$priced = in_array($tab, ['import', 'pricing', 'ipv4'], true);
$currencies = $priced ? Capsule::table('tblcurrencies')->get() : [];
$profile = $priced ? (Runtime::read('pricing.profile.global') ?: Runtime::read('pricing.profile.legacy')) : [];
$preferredOs = $tab === 'os' ? (int) (Runtime::read('shared.os.global')['option'] ?? 0) : 0;
$selectedProduct = (int) ($_GET['product'] ?? 0);
$defaults = $tab === 'service-settings' ? ProductManager::defaults() : [];
$defaultAccount = $tab === 'service-settings' ? (Accounts::defaultAccount() ?: $account) : '';
$accountOptions = function () use ($accounts, $account, $e) { foreach ($accounts as $id => $record) { echo '<option value="' . $e($id) . '" ' . ($id === $account ? 'selected' : '') . '>' . $e($record['name']) . '</option>'; } };
$priceFields = function () use ($currencies, $profile, $e) { ?>
    <div class="oc-form"><label>Selling currency (Toman)<select name="target_currency" required><option value="">Select currency</option><?php foreach ($currencies as $currency): ?><option value="<?= (int) $currency->id ?>" <?= (int) ($profile['currency'] ?? 0) === (int) $currency->id ? 'selected' : '' ?>><?= $e($currency->code) ?></option><?php endforeach; ?></select></label>
    <label>Toman per 1 USD<input type="number" name="usd_toman" min="0.01" step="0.01" value="<?= $e($profile['usd_toman'] ?? '') ?>" required></label><label>Markup %<input type="number" name="markup" min="0" max="1000" step="0.01" value="<?= $e($profile['markup'] ?? 10) ?>" required></label><label>Round up to (Toman)<input type="number" name="rounding" min="1" max="10000" step="1" value="<?= $e($profile['rounding'] ?? 1) ?>" required></label></div>
    <label class="oc-check"><input type="checkbox" name="confirm_toman" value="1" required> Provider prices are USD; the selected WHMCS currency stores Toman, not Rial.</label>
<?php }; ?>
