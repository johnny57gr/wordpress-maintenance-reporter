<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;
use JPTC\MaintenanceReporter\Storage\{Primary,WpStore,Connection};

final class Lifecycle
{
    public const OPTION='maintenance_reporter_initialized';
    public const GRANTS_OPTION='maintenance_reporter_initial_grants';
    public const VERSION=2;
    // These releases share the verified RC7 schema/protocol/settings contract.
    // Native ZIP replacement does not rerun activation. Keep its completed stamp
    // as historical metadata; never auto-activate, rewrite it or adopt unknown data.
    private const COMPATIBLE_ACTIVATIONS=['1.0.0-rc.7','1.0.0-rc.7.1','1.0.0-rc.7.2','1.0.0-rc.8','1.0.0-rc.8.1','1.0.0-rc.8.2','1.0.0-rc.8.3','1.0.0-rc.8.4','1.0.0-rc.8.5','1.0.0'];
    public static function isInitialized(): bool
    {
        try{
            $d=Primary::open();$d->begin();try{
                $s=Authority::option($d,Authority::OPTION,'share');$g=WpStore::gate($d);
                if(!is_array($s)){throw new \RuntimeException('Authority absent.');}Authority::valid($s);Schema::verify($d);
                $p=Authority::option($d,Settings::OPTION,'share');
                $ok=is_array($s)&&$s['status']==='complete'&&$s['dataset']===$g['dataset_uuid']&&$g['mode']==='active'
                    &&(string)Authority::option($d,Schema::OPTION)==='2'&&(string)Authority::option($d,self::OPTION)==='2'
                    &&in_array(Authority::option($d,Schema::PLUGIN_OPTION),[Bootstrap::VERSION,...self::COMPATIBLE_ACTIVATIONS],true)
                    &&is_array($p)&&Settings::normalize($p)===$p&&hash('sha256',serialize($p))===$g['policy_digest'];
                $d->commit();return $ok;
            }catch(\Throwable $e){$d->rollback();throw $e;}
        }catch(\Throwable $e){return false;}
    }
    public static function activate(bool $networkWide=false,?string $resume=null,?array $cutover=null): void
    {
        Capabilities::require(Capabilities::MANAGE);
        if($networkWide||is_multisite()){throw new \RuntimeException('Multisite unsupported.');}
        $probe=Primary::open();$old=Authority::option($probe,Authority::OPTION);
        $legacy=(string)Authority::option($probe,Schema::OPTION)==='1';
        if($legacy||$cutover!==null){
            if(!is_array($cutover)||array_keys($cutover)!==['manifest','drain_evidence']||$cutover['manifest']!==hash('sha256',serialize(Schema::definitions(true)))
                ||!is_string($cutover['drain_evidence'])||!preg_match('/^[a-f0-9]{64}$/D',$cutover['drain_evidence'])){throw new \RuntimeException('Explicit v1 deployment-drain receipt required.');}
        }
        $kind=$resume!==null?($old['kind']??'install'):($old===null?'install':'activate');unset($probe);
        if(!in_array($kind,['install','activate'],true)){throw new \RuntimeException('Activation cannot replace pending cleanup.');}
        $a=Authority::start($kind,$cutover??[],$resume);
        try{
            if($a->state()['status']==='complete'){return;}
            if($kind==='install'&&!isset($a->state()['checkpoint']['enabled'])){Schema::install($a);}else{Schema::verify($a->db);}
            if(!isset($a->state()['checkpoint']['enabled'])){
                $a->transaction(function(Authority $a):void{
                    [$e,$f,$c]=Schema::tables();$s=$a->state();
                    $rows=$a->db->select($c,[],[],2,'update');$g=$rows[0]??null;
                    if(count($rows)>1||($g&&($g['dataset_uuid']!==$s['dataset']||$g['mode']==='deleting'))){throw new \RuntimeException('Dataset unavailable for activation.');}
                    if(!$g&&$s['kind']!=='install'){throw new \RuntimeException('Missing gate is not repair authority.');}
                    $p=Authority::option($a->db,Settings::OPTION,'update');
                    if($p===null&&$s['kind']==='install'){
                        $zone=get_option('timezone_string','UTC');if(!is_string($zone)||!in_array($zone,timezone_identifiers_list(),true)){$zone='UTC';}
                        $p=Settings::normalize(['reporting_timezone'=>$zone]);$a->optionWrite(Settings::OPTION,$p);
                    }
                    if(!is_array($p)||Settings::normalize($p)!==$p){throw new \RuntimeException('Invalid authoritative settings.');}
                    $data=['id'=>1,'dataset_uuid'=>$s['dataset'],'publication_epoch'=>wp_generate_uuid4(),'mode'=>'active','protocol_version'=>2,
                        'lifecycle_op_uuid'=>$s['operation'],'lifecycle_kind'=>$s['kind'],'lifecycle_phase'=>'enabled',
                        'policy_revision'=>$g['policy_revision']??1,'policy_digest'=>hash('sha256',serialize($p))];
                    if($g){if($g['policy_digest']!==$data['policy_digest']){throw new \RuntimeException('Policy drift.');}$a->db->update($c,$data,[['id','=',1]]);}
                    else{$a->db->insert($c,$data);}
                    $a->optionWrite(Schema::OPTION,2);$a->optionWrite(Schema::PLUGIN_OPTION,Bootstrap::VERSION);$a->optionWrite(self::OPTION,2);
                    if($s['kind']==='install'){$a->optionWrite('maintenance_reporter_recovery_cursor',null,true);$a->optionWrite('maintenance_reporter_schema.lock',null,true);}
                    $a->save('enabled',['enabled'=>true]);
                });
            }
            $a->finish();
        }finally{$a->release();}
    }
    public static function pause(string $kind='deactivate',?string $resume=null): void
    {
        if(!in_array($kind,['deactivate','retain'],true)){throw new \RuntimeException('Invalid pause.');}
        $a=Authority::start($kind,[],$resume);
        try{
            if($a->state()['status']==='complete'){return;}
            Schema::verify($a->db);
            if (!isset($a->state()['checkpoint']['paused'])) { $a->transaction(function(Authority $a)use($kind):void{
                $g=WpStore::gate($a->db,'update');$s=$a->state();
                if($g['dataset_uuid']!==$s['dataset']||$g['mode']==='deleting'){throw new \RuntimeException('Pause dataset mismatch.');}
                if($g['lifecycle_op_uuid']!==$s['operation']){
                    $a->db->update(Schema::tables()[2],['mode'=>'retained','publication_epoch'=>wp_generate_uuid4(),
                        'lifecycle_op_uuid'=>$s['operation'],'lifecycle_kind'=>$kind,'lifecycle_phase'=>'paused'],[['id','=',1]]);
                }
                if($kind==='retain'){foreach([self::OPTION,self::GRANTS_OPTION,'maintenance_reporter_recovery_cursor'] as $key){$a->optionWrite($key,null,true);}}
                $a->save('paused',['paused'=>true],[]);
            }); }
            $a->finish();
        }finally{$a->release();}
    }
}
