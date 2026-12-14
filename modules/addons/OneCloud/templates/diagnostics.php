<?php
if (!defined('WHMCS')) { exit; }
$syncClass = \WHMCS\Module\Server\OneCloud\OneCloudSync::class;
$apiClass = \WHMCS\Module\Server\OneCloud\OneCloud::class;
$schedules = ['off' => 'Off', 'one_hour' => 'Every hour', 'three_hours' => 'Every 3 hours', 'six_hours' => 'Every 6 hours', 'twelve_hours' => 'Every 12 hours', 'daily' => 'Daily'];
$diagnosticResult = $diagnosticResult ?? null;
$consoleStatus = \WHMCS\Module\Server\OneCloud\ConsoleSession::transportStatus();
$diagnosticScope = is_string($_POST['scope'] ?? null) && $_POST['scope'] === 'console' ? 'console' : 'network';
$diagnosticService = filter_var($_POST['service_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: '';
?>

<form data-admin-form="diagnoseService" method="post" action="<?= $e($link . '&view=diagnostics') ?>"
    data-build="<?= $e(\WHMCS\Module\Addon\OneCloud\ServiceDiagnostics::BUILD) ?>"
    data-console-transport="<?= $e($consoleStatus['selected_transport']) ?>" data-php-console-available="<?= (int) $consoleStatus['php_network_crypto_available'] ?>"
    data-bridge-origin-valid="<?= (int) $consoleStatus['bridge_origin_valid'] ?>"
    data-bridge-secret-valid="<?= (int) $consoleStatus['bridge_secret_valid'] ?>" data-whmcs-https="<?= (int) $consoleStatus['whmcs_https'] ?>">
    <input type="hidden" name="oc_action" value="diagnoseService">
    <input type="hidden" name="token" value="<?= $e($token) ?>">
    <input type="hidden" name="diagnostic_display" value="page">
    <div class="oc-form">
        <label>Service ID<input name="service_id" type="number" min="1" required value="<?= $e($diagnosticService) ?>"></label>
        <label>Check<select name="scope"><option value="network" <?= $diagnosticScope === 'network' ? 'selected' : '' ?>>Network / Reverse DNS</option><option value="console" <?= $diagnosticScope === 'console' ? 'selected' : '' ?>>Console / VNC</option></select></label>
        <button type="submit">Run Read-Only Check</button>
        <button type="submit" data-diagnostic-native <?= ($diagnosticResult['status'] ?? '') === 'error' ? '' : 'hidden' ?>><?= $icon('search') ?>Open Report Page</button>
    </div>
</form>
<p data-diagnostic-status role="status" aria-live="polite"><?= $e($diagnosticResult['message'] ?? '') ?></p>
<div data-diagnostic-result <?= $diagnosticResult ? '' : 'hidden' ?>>
    <div class="oc-actions"><h4>Diagnostic Report</h4><button type="button" data-copy-diagnostic title="Copy diagnostic report" aria-label="Copy diagnostic report"><?= $icon('copy') ?></button><span data-diagnostic-copy-status role="status"></span></div>
    <textarea data-diagnostic-report readonly rows="14" aria-label="Diagnostic report" spellcheck="false"><?= $e($diagnosticResult ? json_encode($diagnosticResult['diagnostic'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : '') ?></textarea>
</div>
<script src="../modules/addons/OneCloud/assets/diagnostics.js?v=1.0-final" defer></script>
