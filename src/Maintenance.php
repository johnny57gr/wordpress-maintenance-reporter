<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;
use JPTC\MaintenanceReporter\Storage\{Primary,WpStore};

/** Fair expiry/retention dispatcher. Each examined candidate consumes the shared 25 budget. */
final class Maintenance
{
    public const WORK_NS=2000000000; // Admission between candidates; in-flight DB calls retain their own bounded deadlines.
    public static function scheduleRecovery(int $at): void
    {
        $next = wp_next_scheduled('mr_recovery');
        if ($next !== false && $next <= $at) { return; }
        if ($next !== false) { wp_unschedule_event($next, 'mr_recovery'); }
        if (!wp_schedule_single_event($at, 'mr_recovery') && !wp_next_scheduled('mr_recovery')) {
            set_transient('mr_recovery_failure', 1, DAY_IN_SECONDS);
        }
    }
    /** Cheap indexed admission probe; never caches permission or publication authority. */
    public static function maybeRecover(bool $system = false): void
    {
        if (is_multisite() || (!$system && !current_user_can(Capabilities::MANAGE))) { return; }
        if (!$system && get_transient('mr_recovery_cooldown')) { return; }
        global $wpdb;
        $key = 'mrrecover:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 48);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $key)) !== 1) { return; }
        $previous = $wpdb->suppress_errors(true);
        try {
            // Re-read the shared cooldown after acquiring the nonblocking lock.
            wp_cache_delete('_transient_mr_recovery_cooldown', 'options');
            wp_cache_delete('notoptions', 'options');
            if (!$system && get_transient('mr_recovery_cooldown')) { return; }
            set_transient('mr_recovery_cooldown', 1, 60);
            [$events] = Schema::tables();
            $due = $wpdb->get_var("SELECT id FROM `{$events}` WHERE observation_state='collecting' AND observation_deadline<=UTC_TIMESTAMP(6) ORDER BY observation_deadline,id LIMIT 1");
            if ($wpdb->last_error !== '') { throw new \RuntimeException('Recovery probe unavailable.'); }
            if ($due === null) { delete_transient('mr_recovery_failure'); return; }
            // The probe grants no authority. All existing schema/primary/permission checks remain fresh.
            if (!Lifecycle::isInitialized()) { throw new \RuntimeException('Recovery initialization pending.'); }
            $result = self::run($system, null, false);
            self::scheduleRecovery(time() + 60); // Drain the next bounded page, including interrupted requests.
            if ($result['errors']) { throw new \RuntimeException('Recovery incomplete.'); }
            delete_transient('mr_recovery_failure');
        } catch (\Throwable $ignored) {
            set_transient('mr_recovery_failure', 1, DAY_IN_SECONDS);
            self::scheduleRecovery(time() + 300);
        } finally {
            $wpdb->suppress_errors($previous);
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }
    public static function cutoff(string $now,int $months): string
    {
        $d=new \DateTimeImmutable($now,new \DateTimeZone('UTC'));
        $first=$d->modify('first day of this month')->modify('-'.$months.' months');
        $day=min((int)$d->format('d'),(int)$first->format('t'));
        return $first->setDate((int)$first->format('Y'),(int)$first->format('m'),$day)->format('Y-m-d H:i:s');
    }
    public static function run(bool $system=false,?string $resume=null,bool $retention=true): array
    {
        if(!$system){Capabilities::require(Capabilities::MANAGE);}
        $probe=Primary::open();$g=WpStore::gate($probe);unset($probe);
        if($g['mode']!=='active'){return ['examined'=>0,'errors'=>0];}
        $a=Authority::start('maintenance',[],$resume,$system);$result=['examined'=>0,'errors'=>0];
        try{
            if($a->state()['dataset']!==$g['dataset_uuid']){throw new \RuntimeException('Maintenance dataset mismatch.');}
            Schema::verify($a->db);
            if ($a->state()['status']==='complete') { return $result; }
            if ($a->state()['intent']) {
                // Resolve an interrupted bounded intent before authorizing any new target list.
                $a->transaction(function(Authority $a):void{
                    $in=$a->state()['intent'];
                    if(($in['kind']??'')!=='retention'||count($in['targets']??[])!==1){throw new \RuntimeException('Invalid suspended maintenance intent.');}
                    $g=WpStore::gate($a->db,'share',['dataset'=>$in['dataset'],'epoch'=>$in['epoch']]);
                    $r=$a->db->select(Schema::tables()[0],[['id','=',$in['targets'][0]['id']]],[],1,'update')[0]??null;
                    if($r&&$r['event_uuid']!==$in['targets'][0]['uuid']){throw new \RuntimeException('Suspended target replaced.');}
                    $a->save('maintenance',['resolved_intent'=>$r?'present_cancelled':'absent'],[]);
                });
            }
            $cursor=Authority::option($a->db,'maintenance_reporter_recovery_cursor');
            if($cursor===null){$cursor=['dataset'=>$g['dataset_uuid'],'epoch'=>$g['publication_epoch'],'expiry'=>0,'retention'=>0,'turn'=>0];}
            if(!is_array($cursor)||array_keys($cursor)!==['dataset','epoch','expiry','retention','turn']||$cursor['dataset']!==$g['dataset_uuid']){throw new \RuntimeException('Invalid maintenance checkpoint.');}
            if(!is_int($cursor['expiry'])||!is_int($cursor['retention'])||min($cursor['expiry'],$cursor['retention'])<0||!in_array($cursor['turn'],[0,1],true)){throw new \RuntimeException('Invalid maintenance cursor values.');}
            if($cursor['epoch']!==$g['publication_epoch']){$cursor=['dataset'=>$g['dataset_uuid'],'epoch'=>$g['publication_epoch'],'expiry'=>0,'retention'=>0,'turn'=>0];}
            $seen=[];$empty=[];$now=$a->db->now();
            $started=hrtime(true);
            for($i=0;$i<50&&$result['examined']<25&&count($empty)<2&&hrtime(true)-$started<self::WORK_NS;++$i){
                $q=$cursor['turn']===0?'expiry':'retention';$cursor['turn']=1-$cursor['turn'];if(isset($empty[$q])){continue;}
                if($q==='retention'&&!$retention){$empty[$q]=true;continue;}
                $p=Authority::option($a->db,Settings::OPTION);if(!is_array($p)||Settings::normalize($p)!==$p){throw new \RuntimeException('Invalid maintenance policy.');}
                $cutoff=self::cutoff($now,$p['retention_months']);
                $where=$q==='expiry'?[['observation_state','=','collecting'],['observation_deadline','<=',$now]]:[['recorded_at','<=',$cutoff]];
                $rows=$a->db->select(Schema::tables()[0],[...$where,['id','>',$cursor[$q]]],['id'],1);
                if(!$rows){$cursor[$q]=0;$rows=$a->db->select(Schema::tables()[0],$where,['id'],1);}
                if(!$rows||isset($seen[$q.':'.$rows[0]['id']])){$empty[$q]=true;continue;}
                $row=$rows[0];$seen[$q.':'.$row['id']]=true;$cursor[$q]=(int)$row['id'];++$result['examined'];
                try{
                    // The intent is committed before destructive work, with fixed decision/cutoff and exact target.
                    if($q==='retention'){
                        $a->transaction(function(Authority $a)use($g,$p,$row,$now,$cutoff):void{
                            $current=WpStore::gate($a->db,'share',['dataset'=>$g['dataset_uuid'],'epoch'=>$g['publication_epoch']]);
                            $raw=Authority::option($a->db,Settings::OPTION,'update');
                            if($raw!==$p||hash('sha256',serialize($raw))!==$current['policy_digest']){throw new \RuntimeException('Policy changed.');}
                            $a->save('retention_intent',[],['kind'=>'retention','uuid'=>wp_generate_uuid4(),'dataset'=>$g['dataset_uuid'],'epoch'=>$g['publication_epoch'],
                                'revision'=>$current['policy_revision'],'digest'=>$current['policy_digest'],'policy'=>$p,'decision'=>$now,'cutoff'=>$cutoff,
                                'targets'=>[['id'=>(int)$row['id'],'uuid'=>$row['event_uuid']]],'progress'=>0]);
                        });
                    }
                    $a->transaction(function(Authority $a)use($g,$q,$row,$now):void{
                        $current=WpStore::gate($a->db,'share',['dataset'=>$g['dataset_uuid'],'epoch'=>$g['publication_epoch']]);
                        if($q==='retention'){
                            $in=$a->state()['intent'];$raw=Authority::option($a->db,Settings::OPTION,'update');
                            if($current['policy_revision']!=$in['revision']||$current['policy_digest']!==$in['digest']||$raw!==$in['policy']){throw new \RuntimeException('Retention authority changed.');}
                        }
                        $r=$a->db->select(Schema::tables()[0],[['id','=',$row['id']]],[],1,'update')[0]??null;
                        if($r&&($r['dataset_uuid']!==$g['dataset_uuid']||$r['event_uuid']!==$row['event_uuid'])){throw new \RuntimeException('Candidate identity changed.');}
                        if($r&&$q==='expiry'&&$r['observation_state']==='collecting'&&$r['observation_deadline']<=$now){WpStore::closeRow($a->db,$r);}
                        if($r&&$q==='retention'&&$r['recorded_at']<=$a->state()['intent']['cutoff']){WpStore::deleteRow($a->db,(int)$r['id']);}
                        $a->save('maintenance',[],[]);
                    });
                }catch(\Throwable $e){++$result['errors'];}
                // Independent checkpoint transaction: rollback of one candidate does not rewind the scan.
                $a->transaction(function(Authority $a)use($cursor,$result):void{$a->optionWrite('maintenance_reporter_recovery_cursor',$cursor);$a->save('maintenance',['errors'=>$result['errors']]);});
            }
            $a->finish();return $result;
        }finally{$a->release();}
    }
}
