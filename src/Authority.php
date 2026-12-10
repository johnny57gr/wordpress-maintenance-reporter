<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

use JPTC\MaintenanceReporter\Storage\Connection;
use JPTC\MaintenanceReporter\Storage\Primary;

/** Administrative operation identity A, fencing token F and pinned physical session C. */
final class Authority
{
    private static ?Connection $sessionScope = null;
    public const OPTION = 'maintenance_reporter_lifecycle_authority';
    public const FIELDS = ['v','dataset','operation','kind','parameters','token','session','phase','status','pending_cache','checkpoint','intent'];
    public const OPTIONS = [self::OPTION, Settings::OPTION, Schema::OPTION, Schema::PLUGIN_OPTION,
        Lifecycle::OPTION, Lifecycle::GRANTS_OPTION, 'maintenance_reporter_recovery_cursor', 'maintenance_reporter_schema.lock'];
    public readonly Connection $db;
    public readonly string $mutex;
    private array $state;
    private string $token;
    private bool $system;
    private bool $held = false;
    private function __construct(Connection $db, bool $system)
    {
        global $wpdb;
        $this->db = $db; $this->system = $system;
        $this->mutex = 'mr2:' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : 'isolated') . ':' . $wpdb->prefix), 0, 56);
    }
    /** Test/native lifecycle handshake: reuse one pinned session across nested Core callbacks. */
    public static function withSession(Connection $db, callable $work): mixed
    {
        if (self::$sessionScope !== null) { throw new \RuntimeException('Nested session scope refused.'); }
        $holder = new self($db, false);
        Capabilities::require(Capabilities::MANAGE);
        if (!$db->mutex($holder->mutex, true)) { throw new \RuntimeException('Administrative operation busy.'); }
        self::$sessionScope = $db;
        try { return $work(); }
        finally {
            self::$sessionScope = null;
            try { if ($db->owns($holder->mutex)) { $db->mutex($holder->mutex, false); } } catch (\Throwable $ignored) {}
        }
    }
    public static function decode(?array $row): mixed
    {
        if ($row === null) { return null; }
        $raw = $row['option_value'];
        if (!is_string($raw) || strlen($raw) > 65536) { throw new \RuntimeException('Invalid metadata.'); }
        $v = @unserialize($raw, ['allowed_classes' => false]);
        if ($v === false && $raw !== 'b:0;') { return $raw; }
        return $v;
    }
    public static function option(Connection $db, string $key, string $lock = ''): mixed
    {
        global $wpdb;
        $rows = $db->select($wpdb->options, [['option_name', '=', $key]], [], 2, $lock);
        if (count($rows) > 1) { throw new \RuntimeException('Duplicate metadata.'); }
        return self::decode($rows[0] ?? null);
    }
    public static function put(Connection $db, string $key, mixed $value): void
    {
        global $wpdb;
        if (!in_array($key, self::OPTIONS, true) || $key === Lifecycle::GRANTS_OPTION || $key === 'maintenance_reporter_schema.lock') { throw new \RuntimeException('Metadata write refused.'); }
        $rows = $db->select($wpdb->options, [['option_name', '=', $key]], [], 2, 'update');
        $data = ['option_value' => serialize($value), 'autoload' => 'off'];
        if (strlen($data['option_value'])>65536) { throw new \RuntimeException('Metadata bound exceeded.'); }
        if ($rows) { $db->update($wpdb->options, $data, [['option_name', '=', $key]]); }
        else { $db->insert($wpdb->options, ['option_name' => $key] + $data); }
    }
    public static function remove(Connection $db, string $key): void
    {
        global $wpdb;
        if (!in_array($key, self::OPTIONS, true)) { throw new \RuntimeException('Metadata deletion refused.'); }
        $db->delete($wpdb->options, [['option_name', '=', $key]]);
    }
    public static function freshPermission(Connection $db): void
    {
        Capabilities::require(Capabilities::MANAGE);
        global $wpdb;
        // Native authorization above includes user_has_cap/map_meta_cap and their
        // denials. The locked primary rows below independently require stored
        // manage_options: filters or stale WP_User objects cannot grant a write.
        // Metadata overrides remain unsupported; they cannot replace that source.
        foreach (['get_user_metadata','pre_option','pre_option_' . $wpdb->prefix . 'user_roles','option_' . $wpdb->prefix . 'user_roles',
            'pre_option_' . Settings::OPTION,'option_' . Settings::OPTION,'pre_option_' . self::OPTION,'option_' . self::OPTION] as $filter) {
            if (has_filter($filter)) { throw new \RuntimeException('Dynamic permissions/metadata unsupported.'); }
        }
        $uid = get_current_user_id();
        if ($uid < 1 || count($db->select($wpdb->users, [['ID', '=', $uid]], [], 2, 'share')) !== 1) { throw new \RuntimeException('Unknown principal.'); }
        $rows = $db->select($wpdb->usermeta, [['user_id', '=', $uid], ['meta_key', '=', $wpdb->prefix . 'capabilities']], [], 2, 'share');
        if (count($rows) !== 1) { throw new \RuntimeException('Invalid principal metadata.'); }
        $caps = @unserialize($rows[0]['meta_value'], ['allowed_classes' => false]);
        $roles = self::option($db, $wpdb->prefix . 'user_roles', 'share');
        if (!is_array($caps) || !is_array($roles)) { throw new \RuntimeException('Invalid permission source.'); }
        $allow = false;
        foreach ($caps as $role => $value) {
            if ($value === true && ($roles[$role]['capabilities']['manage_options'] ?? false) === true) { $allow = true; }
        }
        if (array_key_exists('manage_options', $caps)) { $allow = $caps['manage_options'] === true; }
        if (!$allow) { throw new \RuntimeException('Primary permission denied.'); }
    }
    public static function valid(array $s): void
    {
        $keys = self::FIELDS;
        if (array_keys($s) !== $keys || $s['v'] !== 2 || !is_array($s['pending_cache']) || !is_array($s['checkpoint']) || !is_array($s['intent'])) { throw new \RuntimeException('Unknown authority format.'); }
        foreach (['dataset','operation','token'] as $k) { Storage\Validation::uuid($s[$k]); }
        if (!in_array($s['status'], ['running','complete'], true)) { throw new \RuntimeException('Unknown authority status.'); }
        if (!in_array($s['kind'], ['install','activate','deactivate','retain','delete','settings','maintenance','record'], true)
            || !in_array($s['phase'], ['prepared','ddl_pending','install_prepared','backfill','enabled','paused','complete','policy_written','retention_intent','maintenance','intent_committed','options_removed','terminal'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', $s['parameters']) || !preg_match('/^[0-9]+$/D', $s['session'])) { throw new \RuntimeException('Unknown authority state.'); }
        foreach($s['pending_cache'] as $key){if(!in_array($key,self::OPTIONS,true)){throw new \RuntimeException('Unknown pending cache key.');}}
        if($s['status']==='complete'&&($s['phase']!=='complete'||$s['pending_cache']!==[])){throw new \RuntimeException('False administrative completion.');}
        [$events,$evidence,$control]=Schema::tables();
        $checkpoints=match($s['kind']){
            'install'=>['ddl','backfill','enabled',...array_map(static fn($t)=>'create_'.$t,Schema::tables()),
                'add_dataset_uuid','add_observation_state','add_observation_deadline','add_observation_closed_at','add_closure_reason','add_observation_flags','add_delivery_after_close','index_expiry'],
            'activate'=>['enabled'],'deactivate','retain'=>['paused'],'settings'=>['policy_written'],
            'maintenance'=>['resolved_intent','errors'],'delete'=>['ddl','drop_'.$events,'drop_'.$evidence,'drop_'.$control,'options_removed'],default=>[]};
        if(array_diff(array_keys($s['checkpoint']),$checkpoints)){throw new \RuntimeException('Unknown operation checkpoint.');}
        if($s['intent']){
            $fields=match($s['kind']){
                'install'=>['kind','dataset','schema','manifest','existing'],
                'maintenance'=>['kind','uuid','dataset','epoch','revision','digest','policy','decision','cutoff','targets','progress'],
                'delete'=>['kind','dataset','epoch','schema','manifest','revision','digest','policy'],default=>[]};
            if(array_keys($s['intent'])!==$fields||($s['intent']['dataset']??'')!==$s['dataset']){throw new \RuntimeException('Unknown typed intent.');}
        }
    }
    public static function start(string $kind, array $parameters = [], ?string $resume = null, bool $system = false): self
    {
        if (!in_array($kind, ['install','activate','deactivate','retain','delete','settings','maintenance','record'], true)
            || ($system && $kind !== 'maintenance')) { throw new \RuntimeException('Invalid administrative scope.'); }
        if (!$system) { Capabilities::require(Capabilities::MANAGE); }
        $a = new self(self::$sessionScope ?? Primary::open(), $system);
        $borrowed = self::$sessionScope !== null && $a->db->owns($a->mutex);
        if (!$borrowed && !$a->db->mutex($a->mutex, true)) { throw new \RuntimeException('Administrative operation busy.'); }
        $a->held = !$borrowed;
        try {
            global $wpdb;
            foreach ([$wpdb->options, $wpdb->users, $wpdb->usermeta] as $t) {
                if (($a->db->describe($t)['engine'] ?? '') !== 'InnoDB') { throw new \RuntimeException('Transactional metadata required.'); }
            }
            $unique = array_filter($a->db->describe($wpdb->options)['indexes'], static fn($i) => $i['Column_name'] === 'option_name' && (int)$i['Non_unique'] === 0 && $i['Sub_part'] === null);
            if (count($unique)!==1) { throw new \RuntimeException('Unique authority option index required.'); }
            $index=array_values($unique)[0]['Key_name'];
            if(count(array_filter($a->db->describe($wpdb->options)['indexes'],static fn($i)=>$i['Key_name']===$index))!==1){throw new \RuntimeException('Composite authority key unsupported.');}
            $a->db->begin();
            $old = self::option($a->db, self::OPTION, 'update');
            if (!$system) { self::freshPermission($a->db); }
            $digest = hash('sha256', serialize($parameters));
            if ($old !== null) {
                if (!is_array($old)) { throw new \RuntimeException('Invalid authority.'); } self::valid($old);
                if ($resume !== null) {
                    if ($old['operation'] !== $resume || $old['kind'] !== $kind || $old['parameters'] !== $digest) { throw new \RuntimeException('Resume identity refused.'); }
                    if ($old['status'] === 'complete') { $a->state = $old; $a->token = $old['token']; $a->db->commit(); return $a; }
                } elseif ($old['status'] !== 'complete') { throw new \RuntimeException('Matching explicit resume required.'); }
            } elseif ($kind !== 'install' || $resume !== null) { throw new \RuntimeException('Missing lifecycle authority.'); }
            if ($old === null) {
                // Only an explicit install may adopt a strictly verified v1 or empty manifest.
                Schema::verifyAdoption($a->db);
            }
            $a->state = $resume !== null ? $old : [
                'v'=>2, 'dataset'=>$old['dataset'] ?? wp_generate_uuid4(), 'operation'=>wp_generate_uuid4(),
                'kind'=>$kind, 'parameters'=>$digest, 'token'=>'', 'session'=>'', 'phase'=>'prepared', 'status'=>'running',
                'pending_cache'=>[], 'checkpoint'=>[], 'intent'=>[]];
            $a->state['token'] = $a->token = wp_generate_uuid4(); $a->state['session'] = $a->db->id();
            self::put($a->db, self::OPTION, $a->state); $a->db->commit();
            $a->flush();
            return $a;
        } catch (\Throwable $e) { $a->db->rollback(); $a->release(); throw $e; }
    }
    public function state(): array { return $this->state; }
    public function transaction(callable $work): mixed
    {
        $this->db->begin();
        try {
            $s = self::option($this->db, self::OPTION, 'update');
            if (!is_array($s)) { throw new \RuntimeException('Authority absent.'); } self::valid($s);
            if (!$this->db->owns($this->mutex) || $s['token'] !== $this->token || $s['session'] !== $this->db->id()
                || $s['operation'] !== $this->state['operation'] || $s['status'] !== 'running') { throw new \RuntimeException('Stale administrative scope.'); }
            if (!$this->system) { self::freshPermission($this->db); }
            $this->state = $s;
            $result = $work($this);
            self::put($this->db, self::OPTION, $this->state);
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) { $this->db->rollback(); throw $e; }
    }
    public function save(string $phase, array $checkpoint = [], ?array $intent = null): void
    {
        $this->state['phase'] = $phase; $this->state['checkpoint'] = $checkpoint + $this->state['checkpoint'];
        if ($intent !== null) { $this->state['intent'] = $intent; }
    }
    public function optionWrite(string $key, mixed $value, bool $delete = false): void
    {
        $allowed=match($this->state['kind']) {
            'install'=>[Lifecycle::OPTION,Schema::OPTION,Schema::PLUGIN_OPTION,Settings::OPTION,'maintenance_reporter_recovery_cursor','maintenance_reporter_schema.lock'],
            'activate'=>[Lifecycle::OPTION,Schema::OPTION,Schema::PLUGIN_OPTION],
            'retain'=>[Lifecycle::OPTION,Lifecycle::GRANTS_OPTION,'maintenance_reporter_recovery_cursor'],
            'delete'=>array_values(array_diff(self::OPTIONS,[self::OPTION])),
            'settings'=>[Settings::OPTION],
            'maintenance'=>['maintenance_reporter_recovery_cursor'],default=>[]};
        if(!in_array($key,$allowed,true)||($this->state['kind']==='delete'&&!$delete)
            ||(in_array($key,[Lifecycle::GRANTS_OPTION,'maintenance_reporter_schema.lock'],true)&&!$delete)){throw new \RuntimeException('Option phase/target refused.');}
        if ($delete) { self::remove($this->db, $key); } else { self::put($this->db, $key, $value); }
        $this->state['pending_cache'] = array_values(array_unique([...$this->state['pending_cache'], $key]));
    }
    public function flush(): void
    {
        $keys = $this->state['pending_cache'];
        foreach (array_unique([...$keys, self::OPTION, 'alloptions', 'notoptions']) as $key) {
            wp_cache_delete($key, 'options'); $found = false; wp_cache_get($key, 'options', false, $found);
            if ($found) { throw new \RuntimeException('Cache invalidation incomplete.'); }
        }
        if ($keys) { $this->transaction(function (): void { $this->state['pending_cache'] = []; }); }
    }
    public function finish(): void
    {
        if ($this->state['status'] === 'complete') { return; }
        $this->flush();
        $this->transaction(function (): void {
            if (in_array($this->state['kind'], ['install','activate','deactivate','retain'], true)) {
                $g=Storage\WpStore::gate($this->db,'update');
                if ($g['dataset_uuid']!==$this->state['dataset'] || $g['lifecycle_op_uuid']!==$this->state['operation']) { throw new \RuntimeException('Lifecycle completion mismatch.'); }
                $this->db->update(Schema::tables()[2],['lifecycle_phase'=>'complete'],[['id','=',1]]);
            }
            $this->state['phase'] = 'complete'; $this->state['status'] = 'complete';
        });
        wp_cache_delete(self::OPTION, 'options');
    }
    /** DDL never shares a transaction: intent commit -> pinned-session inspect -> dispatch -> verify/checkpoint. */
    public function ddl(string $key, string $sql, callable $done): void
    {
        if (isset($this->state['checkpoint'][$key])) {
            if (!$done($this->db)) { throw new \RuntimeException('Completed DDL state changed.'); }
            return;
        }
        if ($done($this->db)) {
            $this->transaction(function () use ($key): void { $this->state['checkpoint'][$key] = true; unset($this->state['checkpoint']['ddl']); });
            return;
        }
        $this->transaction(function () use ($key, $sql): void {
            $this->save('ddl_pending', [], $this->state['intent'] + []);
            $this->state['checkpoint']['ddl'] = ['key'=>$key, 'digest'=>hash('sha256', $sql)];
        });
        if (!$this->db->owns($this->mutex)) { throw new \RuntimeException('DDL session lost.'); }
        $this->db->ddl($sql);
        if (!$done($this->db)) { throw new \RuntimeException('DDL verification failed.'); }
        $this->transaction(function () use ($key): void { $this->state['checkpoint'][$key] = true; unset($this->state['checkpoint']['ddl']); });
    }
    public function release(): void
    {
        if ($this->held) { $this->held = false; try { if ($this->db->owns($this->mutex)) { $this->db->mutex($this->mutex, false); } } catch (\Throwable $ignored) {} }
    }
    public function __destruct() { $this->release(); }
}
