<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;
use JPTC\MaintenanceReporter\Storage\{Primary,WpStore,Connection};

final class Uninstall
{
    public static function run(?string $resume=null): void
    {
        if(is_multisite()){return;}Capabilities::require(Capabilities::MANAGE);
        $probe=Primary::open();$old=Authority::option($probe,Authority::OPTION);
        if($resume===null){
            $p=Authority::option($probe,Settings::OPTION);
            try{$delete=is_array($p)&&Settings::normalize($p)===$p&&$p['delete_on_uninstall']===true;}catch(\Throwable $e){$delete=false;}
            if(!$delete){unset($probe);Lifecycle::pause('retain');return;}
        }elseif(($old['kind']??'')!=='delete'){unset($probe);Lifecycle::pause('retain',$resume);return;}
        unset($probe);$a=Authority::start('delete',[],$resume);
        try{
            if($a->state()['status']==='complete'){return;}
            if(!$a->state()['intent']){
                Schema::verify($a->db);
                $a->transaction(function(Authority $a):void{
                    $g=WpStore::gate($a->db,'update');$p=Authority::option($a->db,Settings::OPTION,'update');$s=$a->state();
                    if($g['dataset_uuid']!==$s['dataset']||$g['mode']==='deleting'||!is_array($p)||Settings::normalize($p)!==$p
                        ||$p['delete_on_uninstall']!==true||hash('sha256',serialize($p))!==$g['policy_digest']){throw new \RuntimeException('Destructive policy refused.');}
                    $epoch=wp_generate_uuid4();
                    $a->db->update(Schema::tables()[2],['mode'=>'deleting','publication_epoch'=>$epoch,'lifecycle_op_uuid'=>$s['operation'],
                        'lifecycle_kind'=>'delete','lifecycle_phase'=>'intent_committed'],[['id','=',1]]);
                    $a->save('intent_committed',[],['kind'=>'delete','dataset'=>$s['dataset'],'epoch'=>$epoch,'schema'=>2,
                        'manifest'=>hash('sha256',serialize(Schema::definitions())),'revision'=>$g['policy_revision'],'digest'=>$g['policy_digest'],'policy'=>$p]);
                });
            }
            $in=$a->state()['intent'];
            if(($in['kind']??'')!=='delete'||$in['dataset']!==$a->state()['dataset']||$in['manifest']!==hash('sha256',serialize(Schema::definitions()))){throw new \RuntimeException('Cleanup intent mismatch.');}
            [$e,$f,$c]=Schema::tables();
            // A confirmed DROP owns absence, never a later object under the same name.
            // Check every completed target before dispatching any further destructive work.
            foreach ([$f,$e,$c] as $table) {
                if (isset($a->state()['checkpoint']['drop_'.$table]) && $a->db->describe($table)!==null) {
                    throw new \RuntimeException('Completed cleanup object reappeared.');
                }
            }
            foreach([$f,$e,$c] as $table){
                $raw=Authority::option($a->db,Settings::OPTION);
                if (!isset($a->state()['checkpoint']['options_removed']) && $raw!==$in['policy']) { throw new \RuntimeException('Committed cleanup policy drift.'); }
                // No DROP of even an expected name with an unexpected schema or a new dataset.
                $shape=$a->db->describe($table);
                if($shape!==null&&!Schema::matches($shape,Schema::definitions()[$table])){throw new \RuntimeException('Cleanup object mismatch.');}
                if($a->db->describe($c)!==null){$g=WpStore::gate($a->db);if($g['dataset_uuid']!==$in['dataset']||$g['publication_epoch']!==$in['epoch']||$g['mode']!=='deleting'){throw new \RuntimeException('Cleanup gate mismatch.');}}
                if($table!==$c&&$a->db->describe($c)===null&&$shape!==null){throw new \RuntimeException('Missing cleanup ownership gate.');}
                $a->ddl('drop_'.$table,'DROP TABLE `'.$table.'` /* owned-v2 */',static fn(Connection $d)=>$d->describe($table)===null);
            }
            if(!isset($a->state()['checkpoint']['options_removed'])){
                $a->transaction(function(Authority $a):void{
                    foreach(Authority::OPTIONS as $key){if($key!==Authority::OPTION){$a->optionWrite($key,null,true);}}
                    $a->save('options_removed',['options_removed'=>true]);
                });
            }
            $a->flush();
            // Final removal is last protected write. A lost ACK cannot authorize replay or reinstall.
            $a->transaction(function(Authority $a):void{$a->save('terminal');});
            $a->db->begin();try{
                $s=Authority::option($a->db,Authority::OPTION,'update');Authority::freshPermission($a->db);
                if(!$a->db->owns($a->mutex)||$s['token']!==$a->state()['token']||$s['session']!==$a->db->id()||$s['phase']!=='terminal'){throw new \RuntimeException('Terminal authority refused.');}
                Authority::remove($a->db,Authority::OPTION);$a->db->commit();
            }catch(\Throwable $e){$a->db->rollback();throw $e;}
            wp_cache_delete(Authority::OPTION,'options');
        }finally{$a->release();}
    }
}
