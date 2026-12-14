<?php
if(!defined("WHMCS")) {
    exit("This file cannot be accessed directly");
}
// The panel authenticates and validates CSRF before including this legacy dispatcher.
WHMCS\Module\Server\OneCloud\ServicePanel::requireSecureAction($Action);
if(ob_get_length()) {
    ob_clean();
}
if(!headers_sent()) {
    header("Content-Type: application/json; charset=utf-8");
    header("Cache-Control: no-store, private, max-age=0");
    header("Pragma: no-cache");
    header("X-Content-Type-Options: nosniff");
}
if(empty($VMID)) {
    OneCloud_unavailableActionResponse($Action, "VM ID is not set for this service.");
}
if(OneCloud_actionNeedsVmInfo($Action) && (!isset($GetVMInformation) || !OneCloud_hasUsableVmInfo($GetVMInformation))) {
    $message = isset($GetVMInformation) && OneCloud_isVmMissingResponse($GetVMInformation)
        ? "This VM no longer exists in OneCloud. The service link is available for administrator review."
        : "OneCloud VM information is temporarily unavailable.";
    OneCloud_unavailableActionResponse($Action, $message);
}
if(!function_exists("OneCloud_jsonActionResult")) {
    function OneCloud_jsonActionResult($apiResponse, $successMessage, array $params = [], $vmId = "")
    {
        if(OneCloud_isApiSuccess($apiResponse)) {
            OneCloud_invalidateVmInformationCache($params, $vmId);
            return ["status" => "success", "message" => $successMessage];
        }

        return ['status' => 'error', 'message' => OneCloud_apiMessage($apiResponse)];
    }
}
if (!function_exists('OneCloud_panelMutation')) {
    function OneCloud_panelMutation($api, array $params, $action, $method, array $arguments)
    {
        return WHMCS\Module\Server\OneCloud\Runtime::mutation((int) $params['serviceid'], $action, $arguments, function () use ($api, $method, $arguments) {
            return $api->{$method}(...$arguments);
        });
    }
}
if($Action == "AjaxRestart") {
    $RebootVM = OneCloud_panelMutation($OneCloud, $params, $Action, 'RebootVM', [$VMID]);
    $OneCloud->OneCloud_Log("OneCloud VM Reboot", $params, "{\"VM ID\": \"" . $VMID . "\" }", $RebootVM);
    $result = OneCloud_jsonActionResult($RebootVM, $_LANG["vmRestartMsg"], $params, $VMID);
    OneCloud_jsonExit($result);
}
if($Action == "AjaxStart") {
    $BootVM = OneCloud_panelMutation($OneCloud, $params, $Action, 'BootVM', [$VMID]);
    $OneCloud->OneCloud_Log("OneCloud VM PowerOn", $params, "{\"VM ID\": \"" . $VMID . "\" }", $BootVM);
    $result = OneCloud_jsonActionResult($BootVM, $_LANG["vmStartMsg"], $params, $VMID);
    OneCloud_jsonExit($result);
}
if($Action == "AjaxStop") {
    $ShutdownVM = OneCloud_panelMutation($OneCloud, $params, $Action, 'ShutdownVM', [$VMID]);
    $OneCloud->OneCloud_Log("OneCloud VM PowerOff", $params, "{\"VM ID\": \"" . $VMID . "\" }", $ShutdownVM);
    $result = OneCloud_jsonActionResult($ShutdownVM, $_LANG["vmShutMsg"], $params, $VMID);
    OneCloud_jsonExit($result);
}
if($Action == "AjaxPowerOff") {
    $PowerOffVM = OneCloud_panelMutation($OneCloud, $params, $Action, 'PowerOffVM', [$VMID]);
    $OneCloud->OneCloud_Log("OneCloud VM Power Off", $params, "{\"VM ID\": \"" . $VMID . "\" }", $PowerOffVM);
    $result = OneCloud_jsonActionResult($PowerOffVM, isset($_LANG["vmShutMsg"]) ? $_LANG["vmShutMsg"] : "VM power off requested.", $params, $VMID);
    OneCloud_jsonExit($result);
}
if($Action == "AjaxpaeOn") {
    $PaeON = OneCloud_panelMutation($OneCloud, $params, $Action, 'TurnPAEOnOffVM', [$VMID, "on"]);
    $OneCloud->OneCloud_Log("OneCloud VM PAE ON", $params, "{\"VM ID\": \"" . $VMID . "\" }", $PaeON);
    $result = OneCloud_jsonActionResult($PaeON, $_LANG["vmPAEEnb"], $params, $VMID);
    OneCloud_jsonExit($result);
}
if($Action == "AjaxpaeOff") {
    $PaeOff = OneCloud_panelMutation($OneCloud, $params, $Action, 'TurnPAEOnOffVM', [$VMID, "off"]);
    $OneCloud->OneCloud_Log("OneCloud VM PAE OFF", $params, "{\"VM ID\": \"" . $VMID . "\" }", $PaeOff);
    $result = OneCloud_jsonActionResult($PaeOff, $_LANG["vmPAEDis"], $params, $VMID);
    OneCloud_jsonExit($result);
}
if($Action == "AjaxChangeVNCPassword") {
    OneCloud_jsonExit(["status" => "unavailable", "message" => "VNC credentials are managed by the authenticated console bridge."]);
}
if($Action == "Rebuild") {
    $LinuxOS = OneCloud_extractApiValue(isset($_POST["LinuxOS"]) ? $_POST["LinuxOS"] : "");
    if($LinuxOS === "" || strlen($LinuxOS) > 120 || !preg_match("/^[a-zA-Z0-9_.:-]+$/", $LinuxOS)) {
        OneCloud_jsonExit(["status" => "OS template is required."]);
    }
    $rebuildLock = OneCloud_acquireServiceActionLock(isset($params["serviceid"]) ? (int) $params["serviceid"] : 0, "rebuild");
    if($rebuildLock === "") {
        OneCloud_jsonExit(["status" => "error", "message" => "درخواست نصب مجدد دیگری در حال انجام است. چند لحظه بعد دوباره تلاش کنید."]);
    }
    try {
        $evidence = WHMCS\Module\Server\OneCloud\OperationRecovery::rebuildContext($OneCloud, $params, $VMID, $LinuxOS);
        $ReinstallVM = WHMCS\Module\Server\OneCloud\Runtime::mutation((int) $params['serviceid'], 'Rebuild', ['template' => $LinuxOS, 'rebuild_evidence' => $evidence], function () use ($OneCloud, $VMID, $LinuxOS) {
            return $OneCloud->ReinstallVM($VMID, $LinuxOS);
        });
    } finally {
        OneCloud_releaseProvisionLock($rebuildLock);
    }
    $OneCloud->OneCloud_Log("OneCloud VM Reinstall", $params, "{\"VM ID\": \"" . $VMID . "\", \"OS ID\": \"" . $LinuxOS . "\" }", $ReinstallVM);
    $result = OneCloud_jsonActionResult($ReinstallVM, $_LANG["vmRebuildMsg"], $params, $VMID);
    if(OneCloud_isApiSuccess($ReinstallVM)) {
        $newPassword = OneCloud_extractCredentialValue($ReinstallVM, ["rootpassword", "root_password", "rootPassword", "password"]);
        WHMCS\Module\Server\OneCloud\Runtime::write('credential.' . (int) $params['serviceid'], ['pending' => true, 'at' => time()]);
        $newUsername = OneCloud_extractCredentialValue($ReinstallVM, ["username", "user", "login_user", "loginUser"], 128);
        if($newUsername === "") {
            $templateName = '';
            foreach (WHMCS\Module\Server\OneCloud\Catalog::get($OneCloud, 'templates', true) as $candidate) {
                if ((string) ($candidate['TemplateID'] ?? '') === $LinuxOS) { $templateName = $candidate['TemplateName'] ?? ''; break; }
            }
            $newUsername = OneCloud_serviceUsername(array_diff_key($params, ['username' => true]), ["template" => $templateName]);
        }
        if($newPassword !== "") {
            $stored = OneCloud_updateClientProductFields($params["serviceid"], [
                "serviceusername" => $newUsername,
                "servicepassword" => $newPassword,
            ]);
            $result["username"] = $newUsername;
            $result["password"] = $newPassword;
            if ($stored['success']) {
                WHMCS\Module\Server\OneCloud\Runtime::write('credential.' . (int) $params['serviceid'], ['pending' => false, 'at' => time()]);
            }
            if(!$stored["success"]) {
                OneCloud_appendServiceNote($params["serviceid"], "OneCloud warning: reinstall returned new credentials, but WHMCS could not persist them. Reset the VM password after resolving the Local API error.");
                $result["status"] = "warning";
                $result["message"] = "نصب مجدد آغاز شد، اما ذخیره رمز جدید در WHMCS ناموفق بود. رمز نمایش‌داده‌شده را همین حالا نگه دارید.";
            }
        }
    }
    $result['operation'] = WHMCS\Module\Server\OneCloud\Runtime::operationStatus((int) $params['serviceid']);
    OneCloud_jsonExit($result);
}
if($Action == "IsoMount") {
    $isoimg = isset($_POST["isoimg"]) ? OneCloud_scalarText($_POST["isoimg"], "", 255) : "";
    if($isoimg === "" || strlen($isoimg) > 255 || preg_match("/[\x00-\x1F\x7F]/", $isoimg)) {
        OneCloud_jsonExit(["status" => "ISO image is required."]);
    }
    $Mount = OneCloud_panelMutation($OneCloud, $params, $Action, 'MountISOVM', [$VMID, $isoimg]);
    $OneCloud->OneCloud_Log("OneCloud VM ISO Mount", $params, "{\"VM ID\": \"" . $VMID . "\", \"ISO Image\": \"" . $isoimg . "\" }", $Mount);
    $result = OneCloud_jsonActionResult($Mount, $_LANG["vmISOMountMsg"], $params, $VMID);
    OneCloud_jsonExit($result);
}
if($Action == "IsoUnmount") {
    $IsoUnmount = OneCloud_panelMutation($OneCloud, $params, $Action, 'UnMountISOVM', [$VMID]);
    $OneCloud->OneCloud_Log("OneCloud VM ISO Unmount", $params, "{\"VM ID\": \"" . $VMID . "\" }", $IsoUnmount);
    $result = OneCloud_jsonActionResult($IsoUnmount, $_LANG["vmISOUnmountMsg"], $params, $VMID);
    OneCloud_jsonExit($result);
}
if($Action == "HostChange") {
    $hostname = OneCloud_normalizeHostname(isset($_POST["hostname"]) ? $_POST["hostname"] : "");
    if(!OneCloud_isValidHostname($hostname)) {
        OneCloud_jsonExit(["status" => "Invalid hostname."]);
    }
    $ChangeVMHostname = OneCloud_panelMutation($OneCloud, $params, $Action, 'ChangeVMHostname', [$VMID, $hostname]);
    $OneCloud->OneCloud_Log("OneCloud VM Hostname Change", $params, "{\"VM ID\": \"" . $VMID . "\", \"Hostname\": \"" . $hostname . "\" }", $ChangeVMHostname);
    if(OneCloud_isApiSuccess($ChangeVMHostname)) {
        $stored = OneCloud_updateClientProductFields($params["serviceid"], ["domain" => $hostname]);
        $result['hostname'] = $hostname;
        OneCloud_invalidateVmInformationCache($params, $VMID);
        if($stored["success"]) {
            $result["status"] = "success";
            $result["message"] = $_LANG["vmHostChMsg"];
        } else {
            $result["status"] = "warning";
            $result['code'] = 'hostname_sync_pending';
            $result["message"] = "Hostname changed in OneProvider, but WHMCS could not save it. " . $stored["message"];
        }
    } else {
        $result["status"] = OneCloud_apiMessage($ChangeVMHostname);
    }
    OneCloud_jsonExit($result);
}
if($Action == "RescueEnable") {
    $rescuePassword = $_POST['rescue_password'] ?? '';
    if (!is_string($rescuePassword) || strlen($rescuePassword) < 12 || strlen($rescuePassword) > 128 || preg_match('/[\x00-\x1F\x7F]/', $rescuePassword)) {
        throw new \InvalidArgumentException('A rescue password of 12 to 128 characters is required.');
    }
    $Rescue = OneCloud_panelMutation($OneCloud, $params, $Action, 'EnableRescueVM', [$VMID, $rescuePassword]);
    $OneCloud->OneCloud_Log("OneCloud VM Rescue Enable", $params, "{\"VM ID\": \"" . $VMID . "\" }", $Rescue);
    OneCloud_jsonExit(OneCloud_jsonActionResult($Rescue, "Rescue mode enabled.", $params, $VMID));
}
if($Action == "RescueDisable") {
    $Rescue = OneCloud_panelMutation($OneCloud, $params, $Action, 'DisableRescueVM', [$VMID]);
    $OneCloud->OneCloud_Log("OneCloud VM Rescue Disable", $params, "{\"VM ID\": \"" . $VMID . "\" }", $Rescue);
    OneCloud_jsonExit(OneCloud_jsonActionResult($Rescue, "Rescue mode disabled.", $params, $VMID));
}
if($Action == "Ipv6Enable") {
    $Ipv6 = OneCloud_panelMutation($OneCloud, $params, $Action, 'EnableIpv6VM', [$VMID]);
    $OneCloud->OneCloud_Log("OneCloud VM IPv6 Enable", $params, "{\"VM ID\": \"" . $VMID . "\" }", $Ipv6);
    OneCloud_jsonExit(OneCloud_jsonActionResult($Ipv6, "IPv6 enable requested.", $params, $VMID));
}
if($Action == "RdnsGet") {
    OneCloud_jsonExit(WHMCS\Module\Server\OneCloud\ReverseDns::read($OneCloud, $GetVMInformation));
}
if($Action == "RdnsAdd") {
    $ip = isset($_POST["ip"]) ? OneCloud_scalarText($_POST["ip"], "", 64) : "";
    $hostname = OneCloud_normalizeHostname(isset($_POST["hostname"]) ? $_POST["hostname"] : "");
    if(!filter_var($ip, FILTER_VALIDATE_IP) || !OneCloud_isValidHostname($hostname)) {
        OneCloud_jsonExit(["status" => "Invalid rDNS input."]);
    }
    $Rdns = OneCloud_panelMutation($OneCloud, $params, $Action, 'ReverseDnsAdd', [$ip, $hostname]);
    $OneCloud->OneCloud_Log("OneCloud VM rDNS Add", $params, "{\"VM ID\": \"" . $VMID . "\", \"IP\": \"" . $ip . "\", \"Hostname\": \"" . $hostname . "\" }", $Rdns);
    OneCloud_jsonExit(OneCloud_jsonActionResult($Rdns, "Reverse DNS record added.", $params, $VMID));
}
if($Action == "RdnsEdit") {
    $recordId = OneCloud_extractApiValue(isset($_POST["record_id"]) ? $_POST["record_id"] : "");
    $hostname = OneCloud_normalizeHostname(isset($_POST["hostname"]) ? $_POST["hostname"] : "");
    if(!filter_var($recordId, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !OneCloud_isValidHostname($hostname)) {
        OneCloud_jsonExit(["status" => "Invalid rDNS input."]);
    }
    $Rdns = OneCloud_panelMutation($OneCloud, $params, $Action, 'ReverseDnsEdit', [$recordId, $hostname]);
    $OneCloud->OneCloud_Log("OneCloud VM rDNS Edit", $params, "{\"VM ID\": \"" . $VMID . "\", \"Record ID\": \"" . $recordId . "\" }", $Rdns);
    OneCloud_jsonExit(OneCloud_jsonActionResult($Rdns, "Reverse DNS record updated.", $params, $VMID));
}
if($Action == "RdnsDelete") {
    $recordId = OneCloud_extractApiValue(isset($_POST["record_id"]) ? $_POST["record_id"] : "");
    if(!filter_var($recordId, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        OneCloud_jsonExit(["status" => "rDNS record id is required."]);
    }
    $Rdns = OneCloud_panelMutation($OneCloud, $params, $Action, 'ReverseDnsDelete', [$recordId]);
    $OneCloud->OneCloud_Log("OneCloud VM rDNS Delete", $params, "{\"VM ID\": \"" . $VMID . "\", \"Record ID\": \"" . $recordId . "\" }", $Rdns);
    OneCloud_jsonExit(OneCloud_jsonActionResult($Rdns, "Reverse DNS record deleted.", $params, $VMID));
}
if($Action == "getTemplates") {
    if(method_exists($OneCloud, "setRequestTimeouts")) {
        $OneCloud->setRequestTimeouts(5, 13, 1);
    }
    $catalog = WHMCS\Module\Server\OneCloud\Catalog::read($OneCloud, 'templates');
    if (!OneCloud_isApiSuccess($catalog['data'])) {
        OneCloud_jsonExit(['status' => 'error', 'code' => 'templates_unavailable',
            'retryAfter' => $catalog['retry_after'], 'message' => 'Operating system templates are temporarily unavailable.']);
    }
    $templates = WHMCS\Module\Server\OneCloud\OsPolicy::filter($catalog['data']['items']);
    OneCloud_jsonExit([
        "status" => "success",
        "templates" => is_array($templates) ? array_values($templates) : [],
        'cache' => $catalog['cache'],
    ]);
}
if($Action == "AjaxVncInfo") {
    OneCloud_jsonExit(WHMCS\Module\Server\OneCloud\ConsoleSession::create($OneCloud, $params, $VMID));
}
if($Action == "AjaxServerStatus") {
    $serverState = isset($GetVMInformation["response"]["server_state"]) && is_array($GetVMInformation["response"]["server_state"]) ? $GetVMInformation["response"]["server_state"] : [];
    $serverInfo = isset($GetVMInformation["response"]["server_info"]) && is_array($GetVMInformation["response"]["server_info"]) ? $GetVMInformation["response"]["server_info"] : [];
    $serverState = array_merge(["state" => "unknown", "pae" => "", "bootorder" => "", "iso" => "", "progress" => ""], $serverState);
    $serverInfo = array_merge(["template" => "", "hostname" => "", "city" => "", "country" => "", "username" => "", "cpus" => "", "space_gb" => "", "ram_mb" => "", "ipaddress" => "", "rootpassword" => ""], $serverInfo);
    $serverInfo["username"] = OneCloud_serviceUsername($params, $serverInfo);
    $status = $serverState["state"];
    $pae = $serverState["pae"];
    $bootorder = $serverState["bootorder"];
    $iso = $serverState["iso"];
    $template = $serverInfo["template"];
    $result["template"] = $serverInfo["template"];
    $assetPrefix = !empty($_SESSION["adminid"]) ? "../" : "";
    $identity = OneCloud_serverIdentityPayload($OneCloud, $serverInfo, $assetPrefix);
    $serverInfo["country_code"] = $identity["country_code"];
    $serverInfo["country_flag_url"] = $identity["country_flag_url"];
    $serverInfo["location_label"] = $identity["location_label"];
    $result["ServerInfo"] = WHMCS\Module\Server\OneCloud\Runtime::publicPayload($serverInfo);
    $result["installing"] = OneCloud_booleanValue(isset($GetVMInformation["response"]["is_installing"]) ? $GetVMInformation["response"]["is_installing"] : false, false) ? "yes" : "no";
    $result["progress"] = isset($GetVMInformation["response"]["progress"]) ? $GetVMInformation["response"]["progress"] : "";
    $result["countryCode"] = $identity["country_code"];
    $result["countryFlagUrl"] = $identity["country_flag_url"];
    $result["locationLabel"] = $identity["location_label"];
    if($tpl == "lagom2") {
        $result["twenty"] = "no";
        $result["tpl"] = "lagom2";
    } elseif($tpl == "six") {
        $result["twenty"] = "no";
        $result["tpl"] = "six";
    } else {
        $result["twenty"] = "yes";
        $result["tpl"] = "twenty";
    }
    $result["templateImg"] = $identity["os_image_html"];
    $result["templateImgName"] = $identity["template_img_name"];
    if($status == "online") {
        $result["srvstatus"] = "online";
    } else {
        $result["srvstatus"] = in_array($status, ['offline', 'installing', 'suspended'], true) ? $status : 'unknown';
    }
    if($pae) {
        $result["pae"] = "yes";
    } else {
        $result["pae"] = "no";
    }
    if($bootorder == "cda") {
        $result["bootorder"] = "cda";
    } else {
        $result["bootorder"] = "dca";
    }
    if($iso) {
        $result["iso"] = "yes";
        $result["isoimg"] = $iso;
    } else {
        $result["iso"] = "no";
    }
    $result["template"] = $template;
    OneCloud_jsonExit($result);
} else {
    if($Action == "Ajaxcda") {
        $cda = OneCloud_panelMutation($OneCloud, $params, $Action, 'ChangeBootOrderVM', [$VMID, "cda"]);
        $OneCloud->OneCloud_Log("OneCloud VM Bootorder Change CDA", $params, "{\"VM ID\": \"" . $VMID . "\" }", $cda);
        $result = OneCloud_jsonActionResult($cda, $_LANG["vmBootChangeMgs"], $params, $VMID);
        OneCloud_jsonExit($result);
    }
    if($Action == "Ajaxdca") {
        $dca = OneCloud_panelMutation($OneCloud, $params, $Action, 'ChangeBootOrderVM', [$VMID, "dca"]);
        $OneCloud->OneCloud_Log("OneCloud VM Bootorder Change DCA", $params, "{\"VM ID\": \"" . $VMID . "\" }", $dca);
        $result = OneCloud_jsonActionResult($dca, $_LANG["vmBootChangeMgs"], $params, $VMID);
        OneCloud_jsonExit($result);
    }
    if($Action == "getInstancelogs") {
        $output = [];
        $logs = isset($GetVMInformation["response"]["log"]) && is_array($GetVMInformation["response"]["log"]) ? $GetVMInformation["response"]["log"] : [];
        foreach ($logs as $log) {
            if(!is_array($log)) {
                continue;
            }
            $logTime = isset($log["time"]) ? OneCloud_scalarText($log["time"], "", 80) : "";
            $output[] = [
                htmlspecialchars(isset($log["log"]) ? WHMCS\Module\Server\OneCloud\Runtime::redactText(OneCloud_scalarText($log["log"], "", 2000)) : "", ENT_QUOTES, "UTF-8"),
                $logTime,
            ];
        }
        OneCloud_jsonExit(['cache' => $GetVMInformation['_onecloud_cache_status'] ?? 'live'] + OneCloud_dataTablesPayload($output));
    } else {
        if($Action == "AjaxInstallStatus") {
            $VmInfo = isset($GetVMInformation) && is_array($GetVMInformation) ? $GetVMInformation : OneCloud_getVmInformationResilient($OneCloud, $params, $VMID, false);
            $vmResponse = isset($VmInfo["response"]) && is_array($VmInfo["response"]) ? $VmInfo["response"] : [];
            if(OneCloud_booleanValue(isset($vmResponse["is_installing"]) ? $vmResponse["is_installing"] : false, false)) {
                $result["progress"] = isset($vmResponse["progress"]) && is_numeric($vmResponse["progress"]) ? max(0, min(100, (float) $vmResponse["progress"])) : "";
                $result["message"] = $_LANG["vmInstallingMsg"];
                $result["installing"] = "yes";
            } else {
                $result["progress"] = "";
                $result["installing"] = "no";
            }
            OneCloud_jsonExit($result);
        }
        if($Action == "AjaxPassChange") {
            $passwordLock = OneCloud_acquireServiceActionLock(isset($params["serviceid"]) ? (int) $params["serviceid"] : 0, "password");
            if($passwordLock === "") {
                OneCloud_jsonExit(["status" => "error", "message" => "درخواست تغییر رمز دیگری در حال انجام است. چند لحظه بعد دوباره تلاش کنید."]);
            }
            try {
                $passwordResult = OneCloud_resetVmPassword($OneCloud, $params, $VMID, "OneCloud VM Password Change");
            } finally {
                OneCloud_releaseProvisionLock($passwordLock);
            }
            OneCloud_jsonExit($passwordResult);
        }
        if($Action == "getIPs") {
            $output = [];
            $ipsList = isset($GetVMInformation["response"]["ips"]) && is_array($GetVMInformation["response"]["ips"]) ? $GetVMInformation["response"]["ips"] : [];
            foreach ($ipsList as $ips) {
                if(!is_array($ips)) {
                    continue;
                }
                $output[] = [
                    htmlspecialchars(isset($ips["ip"]) ? OneCloud_scalarText($ips["ip"], "", 64) : "", ENT_QUOTES, "UTF-8"),
                    htmlspecialchars(isset($ips["gateway"]) ? OneCloud_scalarText($ips["gateway"], "", 64) : "", ENT_QUOTES, "UTF-8"),
                    htmlspecialchars(isset($ips["netmask"]) ? OneCloud_scalarText($ips["netmask"], "", 64) : "", ENT_QUOTES, "UTF-8"),
                ];
            }
            OneCloud_jsonExit(['cache' => $GetVMInformation['_onecloud_cache_status'] ?? 'live'] + OneCloud_dataTablesPayload($output));
        } else {
            $result["result"] = "error";
            $result["message"] = "Sub action not found";
            OneCloud_jsonExit($result);
        }
    }
}
