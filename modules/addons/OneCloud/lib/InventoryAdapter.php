<?php
namespace WHMCS\Module\Addon\OneCloud;
use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Accounts;
use WHMCS\Module\Server\OneCloud\Runtime;
use WHMCS\Module\Server\OneCloud\OneCloudSync;
use WHMCS\Module\Server\OneCloud\Network;
require_once dirname(__DIR__) . '/shared/AttachmentRecovery.php';

final class InventoryAdapter
{
    private $factory;
    public function __construct(callable $factory = null) { $this->factory = $factory; }
    private function api($account) { return $this->factory ? ($this->factory)($account) : Accounts::api($account); }
    public function module() { return 'OneCloud'; }
    public function operationReviewLive($sid, array $context)
    {
        $api = $this->api($context['account']); $api->setRequestTimeouts(3,12,0); $api->setRequestBudget(18);
        $reply = $api->GetVMInformation($context['vm']);
        if (!\OneCloud_hasUsableVmInfo($reply)) { throw new \RuntimeException('Provider VM information is not verified.'); }
        $reply = \OneCloud_normalizeVmInformation($reply);
        $data = $reply['response']; $state = strtolower(\OneCloud_scalarText($data['server_state']['state'] ?? ''));
        if ((isset($data['server_info']['id']) && (string)$data['server_info']['id'] !== $context['vm'])
            || empty($reply['_onecloud_installation_known']) || $data['is_installing'] !== false || !in_array($state,['online','offline'],true)) { throw new \RuntimeException('The provider VM is busy or unverified.'); }
        return ['vm'=>$context['vm'],'stable'=>true,'state'=>$state];
    }
    public function withBindingLock($sid, callable $fn) { return Runtime::locked('accounts', function () use ($sid, $fn) { return Runtime::locked('service.' . $sid, $fn); }); }
    public function accounts() { $out = []; foreach (Accounts::list() as $id => $a) { $out[$id] = $a['name']; } return $out; }
    public function cachedRows($account)
    {
        // Keep scheduled inventories from older installations visible during the UI transition.
        $cache = \OneCloud_adminVmCacheRead($account); $at = strtotime($cache['updated_at'] ?? '');
        if (empty($cache['complete']) || !$at) { return []; }
        $rows = [];
        foreach ($cache['rows'] as $source) {
            $row = is_array($source) ? \OneCloud_normalizeAdminVmRow($source) : null;
            if (!$row) { return []; }
            $rows[] = $this->normalize($row, \OneCloud_adminScalarValue($source['project'] ?? '')) + ['observedAt'=>$at,'fresh'=>true];
        }
        return $rows;
    }
    public function page($account, array $cursor)
    {
        $api = $this->api($account); $api->setRequestBudget(18); $api->setRequestTimeouts(3, 8, 0);
        if (!isset($cursor['projects'])) {
            $reply = $api->ProjectListsResponse();
            if (!\OneCloud_isApiSuccess($reply) || !is_array($reply['response']['projects'] ?? null)) { throw new \RuntimeException('Project listing not verified.'); }
            $projects = [];
            foreach ($reply['response']['projects'] as $p) { $id = \OneCloud_apiIdentifier($p['uuid'] ?? ''); if (!$id) { throw new \RuntimeException('Project identity missing.'); } $projects[] = $id; }
            $cursor = ['projects' => array_values(array_unique($projects)), 'index' => 0];
        }
        if (!$cursor['projects']) { return ['rows' => [], 'next' => [], 'done' => true]; }
        $project = $cursor['projects'][$cursor['index']];
        $reply = $api->vmsByProjectResponse($project);
        if (!\OneCloud_isApiSuccess($reply)) { throw new \RuntimeException('VM listing not verified.'); }
        $rows = []; $list = $reply['response'];
        if (isset($list['instances']) && is_array($list['instances'])) {
            foreach ($list['instances'] as $instance) {
                $row = is_array($instance) ? \OneCloud_normalizeAdminVmRow($instance) : null;
                if (!$row) { throw new \RuntimeException('Invalid provider VM row.'); } $rows[] = $this->normalize($row, $project);
            }
        } elseif (!\OneCloud_adminVmListingIsExplicitlyEmpty($list)) { throw new \RuntimeException('Unrecognized VM listing.'); }
        $cursor['index']++;
        return ['rows' => $rows, 'next' => $cursor, 'done' => $cursor['index'] >= count($cursor['projects'])];
    }
    private function normalize(array $s, $project)
    {
        return ['id' => (string) $s['id'], 'name' => $s['hostname'] ?? '', 'state' => $s['billing_status'] ?? 'unknown', 'project' => $project,
            'ipv4' => $s['ip'] ?? '', 'ipv6' => '', 'identity' => hash('sha256', (string) $s['id'])];
    }
    public function detail($account, $vm)
    {
        if (\OneCloud_apiIdentifier($vm) !== $vm) { throw new \RuntimeException('Invalid VM ID.'); }
        $api = $this->api($account); $api->setRequestTimeouts(3, 12, 0);
        $reply = $api->GetVMInformation($vm);
        if (!\OneCloud_hasUsableVmInfo($reply)) { throw new \RuntimeException('VM ownership could not be verified.'); }
        $s = $reply['response']['server_info'];
        if (isset($s['id']) && (string) $s['id'] !== $vm) { throw new \RuntimeException('Provider returned a different VM.'); }
        return $this->normalize(['id' => $vm, 'hostname' => $s['hostname'] ?? '', 'ip' => $s['ipaddress'] ?? $s['ip'] ?? '', 'billing_status' => $s['status'] ?? 'unknown'], $s['project'] ?? '')
            + ['addresses' => Network::addresses($reply['response'])];
    }
    public function bindings()
    {
        $out = [];
        // Attachment authorization must not use the display cache or suppress database failures.
        $rows = Capsule::table('tblcustomfieldsvalues AS v')->join('tblcustomfields AS f','f.id','=','v.fieldid')
            ->join('tblhosting AS h','h.id','=','v.relid')->join('tblproducts AS p','p.id','=','h.packageid')
            ->where('p.servertype','OneCloud')->where('f.type','product')->whereColumn('f.relid','h.packageid')
            ->where('v.value','<>','')->select('f.fieldname','v.value','h.id','h.userid','h.domainstatus')->get();
        $bindings = [];
        foreach (array_chunk($rows->pluck('id')->unique()->all(), 500) as $ids) {
            $keys = array_map(fn($id) => 'OneCloudV4.binding.' . $id, $ids);
            foreach (Capsule::table('tblconfiguration')->whereIn('setting',$keys)->get(['setting','value']) as $record) {
                $binding = json_decode($record->value, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($binding) || !is_string($binding['account'] ?? null)) { throw new \RuntimeException('Service account mapping is invalid.'); }
                $bindings[substr($record->setting, strlen('OneCloudV4.binding.'))] = $binding['account'];
            }
        }
        foreach ($rows as $s) {
            if (explode('|', $s->fieldname)[0] !== OneCloudSync::VM_ID_FIELD) { continue; }
            $vm = \OneCloud_apiIdentifier($s->value);
            if ($vm === '') { throw new \RuntimeException('Existing VM mapping is invalid.'); }
            $out[$vm][] = ['service'=>(int)$s->id,'client'=>(int)$s->userid,'account'=>$bindings[$s->id] ?? 'legacy','status'=>$s->domainstatus];
        }
        return $out;
    }
    public function assertUnbound($sid, $vm = '')
    {
        if (\OneCloud_serviceVmId(['serviceid' => $sid]) !== '' || Runtime::read('binding.' . $sid) || Runtime::read('operation.' . $sid)) { throw new \RuntimeException('Existing or pending service mapping preserved.'); }
        self::checkDisplayId($sid, $vm);
    }
    public function attachmentState($sid, $account, $vm)
    {
        self::checkDisplayId($sid, $vm);
        $binding = Runtime::read('binding.' . $sid); $operation = Runtime::read('operation.' . $sid);
        $rejected = \WhmcsProviderAttachmentRecoveryV1::rejectedCreate($operation, $this->module());
        if (\OneCloud_serviceVmId(['serviceid'=>$sid]) !== '' || (($binding || $operation) && !$rejected)) {
            throw new \RuntimeException('Existing or pending service mapping preserved. Only a rejected CreateAccount with no allocated VM can be recovered.');
        }
        if ($binding && ($binding['account'] ?? '') !== $account) { throw new \RuntimeException('Select the account already pinned to this service.'); }
        return ['rejected'=>$rejected, 'orphans'=>[], 'fingerprint'=>\WhmcsProviderAttachmentRecoveryV1::fingerprint([$binding, $operation])];
    }
    public function prepareAttachment($sid, $account, $vm, array $state)
    {
        if ($this->attachmentState($sid, $account, $vm) !== $state) { throw new \RuntimeException('Binding history changed. Verify and preview again.'); }
        if ($state['rejected']) {
            \WhmcsProviderAttachmentRecoveryV1::audit(Runtime::class, $sid, $sid, $vm, Runtime::read('operation.' . $sid));
            Runtime::write('operation.' . $sid, ['action'=>'AttachExistingVM','state'=>'success','at'=>time()]);
        }
    }
    private static function checkDisplayId($sid, $vm)
    {
        foreach (Capsule::table('tblcustomfieldsvalues AS v')->join('tblcustomfields AS f', 'f.id', '=', 'v.fieldid')->where('v.relid', $sid)->where('f.type', 'product')->select('f.fieldname', 'v.value')->get() as $f) {
            $value = trim((string) $f->value);
            if (in_array(strtolower(explode('|', $f->fieldname)[0]), ['vpsid','vmid'], true) && $value !== '' && $value !== $vm) { throw new \RuntimeException('The saved VM ID differs from this VM. Existing identity fields were preserved.'); }
        }
    }
    public function bind($service, $account, array $detail)
    {
        Runtime::write('binding.' . $service->id, ['account' => $account, 'project' => $detail['project'], 'at' => time(), 'attached_by' => (int) $_SESSION['adminid']]);
        if (!OneCloudSync::setServiceField($service->id, OneCloudSync::VM_ID_FIELD, $detail['id'])) { throw new \RuntimeException('VM identity field could not be saved.'); }
        $field = null;
        foreach (Capsule::table('tblcustomfields')->where(['type'=>'product','relid'=>$service->packageid])->get(['id','fieldname']) as $candidate) {
            if (strtolower(explode('|', $candidate->fieldname)[0]) === 'vpsid') { $field = $candidate->id; break; }
        }
        if (!$field) { $field = Capsule::table('tblcustomfields')->insertGetId(['type' => 'product', 'relid' => $service->packageid, 'fieldname' => 'vpsid', 'fieldtype' => 'text', 'description' => 'Provider VM ID', 'fieldoptions' => '', 'regexpr' => '', 'adminonly' => 'on', 'required' => '', 'showorder' => '', 'showinvoice' => '', 'sortorder' => 0]); }
        Capsule::table('tblcustomfieldsvalues')->updateOrInsert(['fieldid' => $field, 'relid' => $service->id], ['value' => $detail['id']]);
        Network::save($service->id, $detail['addresses'] ?? []);
    }
}
