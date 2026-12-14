<?php if (!defined('WHMCS')) { exit; } ?>
<?php
require_once dirname(__DIR__) . '/lib/AdminNavigation.php';
$navigation = \WHMCS\Module\Addon\OneCloud\AdminNavigation::groups();
$groupKey = \WHMCS\Module\Addon\OneCloud\AdminNavigation::group($tab);
$group = $navigation[$groupKey];
$icon = [\WHMCS\Module\Server\OneCloud\PanelIcons::class, 'render'];
?>
<link rel="stylesheet" href="../modules/servers/OneCloud/assets/css/panel.css?v=1.0-final">
<link rel="stylesheet" href="../modules/addons/OneCloud/assets/admin.css?v=1.0-final">
<section class="oc-panel oc-admin" data-url="<?= $e($link) ?>" data-token="<?= $e($token) ?>" data-admin-view="<?= $e($tab) ?>">
    <template data-admin-icons><?php foreach (['refresh-cw', 'save', 'search', 'download', 'arrow-right-left', 'shield-check'] as $symbol): ?><span data-icon="<?= $e($symbol) ?>"><?= $icon($symbol) ?></span><?php endforeach; ?></template>
    <template data-table-icons><?php foreach (['chevrons-left', 'chevron-left', 'chevron-right', 'chevrons-right'] as $symbol): ?><span data-icon="<?= $e($symbol) ?>"><?= $icon($symbol) ?></span><?php endforeach; ?></template>
    <header class="oc-header">
        <h2><?= $icon('cloud') ?>OneCloud <span class="oc-muted">VM Manager</span></h2>
        <div class="oc-release" dir="ltr"><span>1.0 Final</span><a href="https://parssafe.com/" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" lang="fa" dir="rtl">پارس سیف</a></div>
    </header>
    <nav class="oc-tabs oc-admin-primary" aria-label="Module navigation"><?php foreach ($navigation as $key => $item): ?><a href="<?= $e($link . '&view=' . array_key_first($item['views']) . '&account=' . urlencode($account)) ?>" <?= $groupKey === $key ? 'aria-current="page"' : '' ?>><?= $icon($item['icon']) ?><?= $e($item['title']) ?></a><?php endforeach; ?></nav>
    <?php if (count($group['views']) > 1): ?><nav class="oc-tabs oc-admin-secondary" aria-label="<?= $e($group['title']) ?>"><?php foreach ($group['views'] as $key => $title): ?><a href="<?= $e($link . '&view=' . $key . '&account=' . urlencode($account)) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= $e($title) ?></a><?php endforeach; ?></nav><?php endif; ?>
    <div class="oc-admin-body">
    <div class="oc-section-heading"><h3><?= $e($tabs[$tab] ?? 'OneCloud') ?></h3></div>
    <p data-admin-notice role="status"></p>
    <?php if ($tab === 'dashboard'): ?>
        <?php $accounts = \WHMCS\Module\Server\OneCloud\Accounts::list(); ?>
        <div class="oc-resources">
            <?php $scheduleName = \WHMCS\Module\Server\OneCloud\OneCloudSync::locationSyncSchedule(); $scheduleNames = ['off' => 'Off', 'one_hour' => '1 hour', 'three_hours' => '3 hours', 'six_hours' => '6 hours', 'twelve_hours' => '12 hours', 'daily' => 'Daily']; ?>
            <?php foreach ([['Accounts', count($accounts), 'users'], ['Active accounts', count(array_filter($accounts, function ($record) { return !empty($record['active']); })), 'plug'], ['Location sync', $scheduleNames[$scheduleName] ?? 'Off', 'map-pin']] as $metric): ?>
            <article class="oc-resource"><div class="oc-resource-heading"><span class="oc-resource-icon"><?= $icon($metric[2]) ?></span><?= $e($metric[0]) ?></div><strong><?= $e($metric[1]) ?></strong></article>
            <?php endforeach; ?>
        </div>
        <div class="oc-table-scroll"><table><thead><tr><th>Account</th><th>Cached VMs</th><th>Assigned</th><th>Unassigned</th><th>Last complete scan</th><th>Last connection test (UTC)</th></tr></thead><tbody>
        <?php foreach (\WHMCS\Module\Server\OneCloud\Accounts::list() as $accountId => $record):
            $inventory = \OneCloud_adminVmCacheRead($accountId);
            $inventoryRows = \OneCloud_adminVmRows($accountId);
            $assigned = count(array_filter($inventoryRows, function ($row) { return !empty($row['assignments']); }));
            $health = \WHMCS\Module\Server\OneCloud\Runtime::read('health.' . $accountId); ?>
            <tr><td><?= $e($record['name']) ?></td><td><?= count($inventoryRows) ?></td><td><?= $assigned ?></td><td><?= count($inventoryRows) - $assigned ?></td><td><?= $e($inventory['complete'] ? $inventory['updated_at'] : 'Not available') ?></td><td><?= $e($health ? ((!empty($health['ok']) ? 'Connected' : 'Failed') . ' · ' . gmdate('Y-m-d H:i:s', $health['at'])) : 'Not tested') ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <?php include __DIR__ . '/dashboard.php'; ?>
    <?php elseif ($tab === 'accounts'): ?>
        <?php $defaultAccount = \WHMCS\Module\Server\OneCloud\Accounts::defaultAccount(); ?>
        <form data-admin-form="saveProvisioningDefault" class="oc-form">
            <label>Default account for new VMs<select name="default_account"><option value="" <?= $defaultAccount === '' ? 'selected' : '' ?>>Use each product's account</option><?php foreach (\WHMCS\Module\Server\OneCloud\Accounts::list() as $accountId => $record): ?><option value="<?= $e($accountId) ?>" <?= $defaultAccount === $accountId ? 'selected' : '' ?> <?= empty($record['active']) ? 'disabled' : '' ?>><?= $e($record['name']) ?></option><?php endforeach; ?></select></label>
            <button type="submit" class="oc-primary"><?= $icon('save') ?>Save Default</button>
        </form>
        <script type="application/json" data-accounts><?= \OneCloud_jsonForScript(\WHMCS\Module\Server\OneCloud\Runtime::publicPayload(\WHMCS\Module\Server\OneCloud\Accounts::list())) ?></script>
        <div class="oc-actions"><button type="button" data-new-account><?= $icon('plus') ?>Add Account</button></div>
        <div class="oc-table-scroll"><table data-local-table><thead><tr><th>Account</th><th>API origin</th><th>Status</th><th>Connection</th></tr></thead><tbody>
        <?php foreach (\WHMCS\Module\Server\OneCloud\Accounts::list() as $accountId => $record): ?>
            <tr data-account-row="<?= $e($accountId) ?>"><td><strong><?= $e($record['name']) ?></strong><br><code><?= $e($accountId) ?></code></td><td><?= $e($record['base_url']) ?></td><td><span class="oc-badge" <?= empty($record['active']) ? '' : 'data-tone="success"' ?>><?= empty($record['active']) ? 'Inactive for provisioning' : 'Active' ?></span></td><td><div class="oc-toolbar"><button type="button" data-edit-account="<?= $e($accountId) ?>" title="Edit account" aria-label="Edit account"><?= $icon('pencil') ?></button><button type="button" data-admin-action="testAccount" data-account="<?= $e($accountId) ?>"><?= $icon('plug') ?>Test Connection</button><?php if ($accountId !== 'legacy'): ?><button type="button" data-admin-action="deleteAccount" data-account="<?= $e($accountId) ?>" title="Delete unused inactive account" aria-label="Delete account"><?= $icon('trash-2') ?></button><?php endif; ?></div></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <section data-account-editor hidden class="oc-inline-editor">
        <div class="oc-section-heading"><h3 data-account-editor-title>New Account</h3><button type="button" data-close-account title="Close account editor" aria-label="Close account editor"><?= $icon('x') ?></button></div>
        <form data-admin-form="saveAccount"><select name="account_id" hidden aria-label="Editing account"><option value="">New account</option><?php foreach (\WHMCS\Module\Server\OneCloud\Accounts::list() as $accountId => $record): ?><option value="<?= $e($accountId) ?>"><?= $e($record['name']) ?></option><?php endforeach; ?></select><input type="hidden" name="base_url" value="https://api.oneprovider.com">
            <div class="oc-form"><label>Name<input type="text" name="name" required maxlength="120"></label><label>API Key<input type="password" name="api_key" autocomplete="new-password" placeholder="Unchanged when blank"></label><label>Client Key<input type="password" name="client_key" autocomplete="new-password" placeholder="Unchanged when blank"></label></div>
            <label class="oc-check"><input type="checkbox" name="active" value="1" checked> Active for new provisioning</label>
            <details><summary>Account Project Fallback</summary><div class="oc-form"><label>Project<select name="project"><option value="000-000">Main project (default) | 000-000</option></select></label><button type="button" data-project-catalog>Refresh Projects</button></div><p data-catalog-status role="status"></p></details>
            <button class="oc-primary" type="submit"><?= $icon('save') ?>Save Account</button>
        </form>
        </section>
    <?php elseif ($tab === 'vms'): ?>
        <?php
        require_once dirname(__DIR__) . '/lib/InventoryAdapter.php';
        require_once dirname(__DIR__) . '/shared/Inventory.php';
        require_once dirname(__DIR__) . '/shared/view.php';
        \WhmcsProviderInventoryViewV1::render(new \WHMCS\Module\Addon\OneCloud\InventoryAdapter(), $link, $token, 'oc_action');
        ?>
    <?php elseif (in_array($tab, ['settings', 'api', 'diagnostics'], true)): ?>
        <?php include __DIR__ . '/settings.php'; ?>
    <?php elseif (in_array($tab, ['products', 'import', 'pricing', 'os', 'locations', 'ipv4', 'service-settings', 'notifications'], true)): ?>
        <?php include __DIR__ . '/products.php'; ?>
    <?php elseif (in_array($tab, ['projects', 'tags', 'invoices', 'abuses'], true)): ?>
        <form data-admin-form="providerList"><input type="hidden" name="resource" value="<?= $e($tab) ?>"><div class="oc-form"><label>Account<select name="account"><?php foreach (\WHMCS\Module\Server\OneCloud\Accounts::list() as $id => $record): ?><option value="<?= $e($id) ?>" <?= $id === $account ? 'selected' : '' ?>><?= $e($record['name']) ?></option><?php endforeach; ?></select></label><?php if ($tab === 'tags'): ?><label>Project UUID<input name="project" required maxlength="120"></label><?php endif; ?><button type="submit">Load Provider Records</button></div></form>
        <?php if ($tab === 'invoices'): ?><div class="oc-form"><label>Invoice status<select name="invoice_status" data-invoice-filter><option value="">All statuses</option><option>Paid</option><option>Unpaid</option><option>Cancelled</option></select></label><label>Provider page<input type="number" min="1" max="100000" value="1" data-provider-page></label><span data-provider-pagination></span></div><?php endif; ?>
        <div data-provider-records></div>
    <?php elseif ($tab === 'logs' || $tab === 'migration'): ?>
        <?php if ($tab === 'migration'): ?>
        <h3>Mapping Preview</h3><form data-admin-form="previewMapping"><div class="oc-form"><label>Service ID<input name="service_id" type="number" min="1" required></label><label>Proposed VM ID<input name="vm_id" required maxlength="120"></label><label>Account<select name="account"><?php foreach (\WHMCS\Module\Server\OneCloud\Accounts::list() as $id => $record): ?><option value="<?= $e($id) ?>"><?= $e($record['name']) ?></option><?php endforeach; ?></select></label></div><button type="submit">Preview Mapping and Conflicts</button></form><pre data-mapping-preview></pre>
        <?php endif; ?>
        <div class="oc-table-scroll"><table data-local-table><thead><tr><th>Service</th><th>Operation</th><th>State</th><th>Time (UTC)</th></tr></thead><tbody><?php foreach (\WHMCS\Database\Capsule::table('tblconfiguration')->where('setting', 'like', 'OneCloudV4.operation.%')->limit(100)->get() as $row): $operation = json_decode($row->value, true); if (!is_array($operation)) { continue; } ?><tr><td><?= $e(substr($row->setting, strlen('OneCloudV4.operation.'))) ?></td><td><?= $e($operation['action'] ?? '') ?></td><td><?= $e($operation['stage'] ?? $operation['state'] ?? '') ?></td><td><?= $e(gmdate('Y-m-d H:i:s', $operation['at'] ?? 0)) ?></td></tr><?php endforeach; ?></tbody></table></div>
        <?php
        require_once dirname(__DIR__) . '/lib/InventoryAdapter.php'; require_once dirname(__DIR__) . '/shared/OperationReview.php';
        (new \WhmcsProviderOperationReviewV1(new \WHMCS\Module\Addon\OneCloud\InventoryAdapter()))->render($link . '&view=' . $tab,$token,'oc_action');
        require_once dirname(__DIR__) . '/lib/SuspensionReview.php';
        \WHMCS\Module\Addon\OneCloud\SuspensionReview::render($link . '&view=' . $tab, $token);
        ?>
    <?php endif; ?>
    </div>
</section>
<script src="../modules/servers/OneCloud/assets/js/table-controls.js?v=1.0-final" defer></script>
<?php if ($tab === 'import'): ?><script src="../modules/addons/OneCloud/assets/import-queue.js?v=1.0-final" defer></script><?php endif; ?>
<script src="../modules/addons/OneCloud/assets/admin.js?v=1.0-final" defer></script>
