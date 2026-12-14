<?php

if (!defined('WHMCS')) {
    exit;
}

// Compatibility entry for older integrations; the shared renderer owns the UI.
$AdminArea = \WHMCS\Module\Server\OneCloud\ServicePanel::render($params, OneCloud_serviceVmId($params), true);
