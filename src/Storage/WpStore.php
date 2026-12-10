<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter\Storage;
use JPTC\MaintenanceReporter\{Schema,Authority,Lifecycle};

/** All publication operations bind to an epoch captured before the native mutation. */
final class WpStore implements EventRepository,EvidenceRepository
{
    public readonly Connection $db;
    private array $tables;
    private ?array $context=null;
    private array $bound=[];
    private array $attempted=[];
    public function __construct(?Connection $db=null,private ?Authority $admin=null)
    {
        $this->db=$db??($admin?->db??Primary::open());$this->tables=Schema::tables();
    }
    public static function gate(Connection $db,string $lock='share',?array $context=null,bool $publishing=false): array
    {
        if ($publishing) {
            $s=Authority::option($db,Authority::OPTION,'share');
            if(!is_array($s)){throw new \RuntimeException('Authority absent.');}Authority::valid($s);
            if($s['status']!=='complete'&&$s['kind']!=='maintenance'){throw new \RuntimeException('Administrative completion pending.');}
        }
        if ((string)Authority::option($db,Schema::OPTION)!=='2') { throw new \RuntimeException('Unsupported schema marker.'); }
        $rows=$db->select(Schema::tables()[2],[],[],2,$lock);$g=$rows[0]??[];
        if(count($rows)!==1||(int)($g['id']??0)!==1||(int)($g['protocol_version']??0)!==2
            ||!in_array($g['mode']??'', ['active','retained','deleting'],true)){throw new \RuntimeException('Publication unavailable.');}
        Validation::uuid($g['dataset_uuid']);Validation::uuid($g['publication_epoch']);
        if($publishing&&$s['dataset']!==$g['dataset_uuid']){throw new \RuntimeException('Publication authority dataset mismatch.');}
        if($context!==null&&($g['mode']!=='active'||$g['dataset_uuid']!==$context['dataset']||$g['publication_epoch']!==$context['epoch'])){throw new \RuntimeException('Stale publication context.');}
        return $g;
    }
    public function arm(): array
    {
        if($this->context!==null){return $this->context;}
        $this->db->begin();try{
            $g=self::gate($this->db,'share',null,$this->admin===null);if($g['mode']!=='active'){throw new \RuntimeException('Publication paused.');}
            Schema::verify($this->db);
            if($this->admin&&$this->admin->state()['dataset']!==$g['dataset_uuid']){throw new \RuntimeException('Administrative dataset mismatch.');}
            $this->db->commit();return $this->context=['dataset'=>$g['dataset_uuid'],'epoch'=>$g['publication_epoch']];
        }catch(\Throwable $e){$this->db->rollback();throw $e;}
    }
    public function context(): ?array{return $this->context;}
    private function transaction(callable $fn): mixed
    {
        if($this->context===null){throw new \RuntimeException('Unarmed publication.');}
        $work=function()use($fn):mixed{self::gate($this->db,'share',$this->context,$this->admin===null);return $fn();};
        if($this->admin){return $this->admin->transaction($work);}
        $this->db->begin();try{$r=$work();$this->db->commit();return $r;}catch(\Throwable $e){$this->db->rollback();throw $e;}
    }
    public function create(array $event): int
    {
        $data=Validation::event($event);$uuid=$data['event_uuid'];
        if(isset($this->attempted[$uuid])){throw new \RuntimeException('Registration cannot be replayed.');}
        $this->attempted[$uuid]=true;
        $native=$data['kind']==='update'&&!($data['source']==='manual'&&$data['verification']==='manual_assertion');
        if(!$native&&($this->admin===null||$this->admin->state()['kind']!=='record')){throw new \RuntimeException('Manual recording requires administrative record scope.');}
        $id=$this->transaction(function()use($data,$native):int{
            if($this->db->select($this->tables[0],[['event_uuid','=',$data['event_uuid']]],[],1,'update')){throw new \RuntimeException('Existing registration requires read-only resolve.');}
            $now=$this->db->now();$d=$data;
            $d+=['recorded_at'=>substr($now,0,19),'format_version'=>2,'dataset_uuid'=>$this->context['dataset'],
                'observation_state'=>null,'observation_deadline'=>null,'observation_closed_at'=>null,'closure_reason'=>null,'observation_flags'=>0];
            if($native){$d['status']='unknown';$d['verification']='unverified';$d['observation_state']='collecting';$d['observation_deadline']=self::plus($now,600);}
            return $this->db->insert($this->tables[0],$d);
        });
        $this->bound[$id]=['uuid'=>$uuid,'run'=>$data['run_uuid'],'dataset'=>$this->context['dataset']];return $id;
    }
    public static function plus(string $date,int $seconds): string{return (new \DateTimeImmutable($date,new \DateTimeZone('UTC')))->modify('+'.$seconds.' seconds')->format('Y-m-d H:i:s.u');}
    /** Resolve never re-registers a missing UUID or acquires a fresh epoch. */
    public function resolve(string $uuid,string $run,?Connection $resolver=null): ?array
    {
        Validation::uuid($uuid);Validation::uuid($run);
        if($resolver!==null){
            if($this->context===null){throw new \RuntimeException('Unarmed resolution.');}
            $resolver->begin();try{
                self::gate($resolver,'share',$this->context);
                $r=$resolver->select($this->tables[0],[['event_uuid','=',$uuid],['run_uuid','=',$run],['dataset_uuid','=',$this->context['dataset']]],[],1,'share')[0]??null;
                $resolver->commit();return $r; // Never transfers a dead actor's publication authority.
            }catch(\Throwable $e){$resolver->rollback();throw $e;}
        }
        return $this->transaction(function()use($uuid,$run):?array{
            $r=$this->db->select($this->tables[0],[['event_uuid','=',$uuid],['run_uuid','=',$run],['dataset_uuid','=',$this->context['dataset']]],[],1,'share')[0]??null;
            if($r){$this->bound[(int)$r['id']]=['uuid'=>$uuid,'run'=>$run,'dataset'=>$this->context['dataset']];}return $r;
        });
    }
    public function find(int $id): ?array{return $this->db->select($this->tables[0],[['id','=',$id]],[],1)[0]??null;}
    private function target(int $id): array
    {
        $b=$this->bound[$id]??null;if(!$b){throw new \RuntimeException('Unbound target.');}
        $r=$this->db->select($this->tables[0],[['id','=',$id]],[],1,'update')[0]??null;
        if(!$r||$r['event_uuid']!==$b['uuid']||$r['run_uuid']!==$b['run']||$r['dataset_uuid']!==$b['dataset']){throw new \RuntimeException('Target absent or replaced.');}return $r;
    }
    public function append(int $eventId,string $type,array $payload,?string $dedupeKey=null): int
    {
        $json=Validation::evidence($type,$payload);$dedupeKey??=hash('sha256',$type.$json);
        if(!preg_match('/^[a-z0-9_-]{1,64}$/D',$dedupeKey)){throw new \InvalidArgumentException('Invalid dedupe.');}
        return $this->transaction(function()use($eventId,$type,$json,$payload,$dedupeKey):int{
            $r=$this->target($eventId);$facts=$this->forEvent($eventId,65);
            $duplicate=null;
            foreach($facts as $i=>$f){
                $decoded=json_decode($f['payload'],true,8,JSON_THROW_ON_ERROR);
                if((int)$f['sequence']!==$i+1||!is_array($decoded)||Validation::evidence($f['evidence_type'],$decoded)!==$f['payload']) { throw new \RuntimeException('Corrupt evidence envelope.'); }
                if($f['dedupe_key']===$dedupeKey&&($f['evidence_type']!==$type||$f['payload']!==$json)){throw new \RuntimeException('Conflicting evidence key.');}
                if($f['evidence_type']===$type&&$f['payload']===$json){$duplicate=(int)$f['id'];}
            }
            if($duplicate!==null){return $duplicate;}
            if(count($facts)>=64){$this->db->update($this->tables[0],['observation_flags'=>(int)$r['observation_flags']|(count($facts)>64?9:1)],[['id','=',$eventId]]);return 0;}
            $now=$this->db->now();$late=$r['observation_state']==='closed'||($r['observation_deadline']!==null&&$r['observation_deadline']<=$now);
            $id=$this->db->insert($this->tables[1],['event_id'=>$eventId,'sequence'=>count($facts)+1,'dedupe_key'=>$dedupeKey,'evidence_type'=>$type,
                'payload_version'=>1,'payload'=>$json,'recorded_at'=>substr($now,0,19),'delivery_after_close'=>$late?1:0]);
            if($r['observation_state']!==null){
                $data=['status'=>'unknown','verification'=>'unverified'];
                if($type==='version_observed'){$data['observed_version']=$payload['version']??null;}
                $this->db->update($this->tables[0],$data,[['id','=',$eventId]]);
            }return $id;
        });
    }
    public function close(int $id): void
    {
        $this->transaction(function()use($id):void{$r=$this->target($id);self::closeRow($this->db,$r);});
    }
    public function flag(int $id,int $flag): void
    {
        if(!in_array($flag,[1,2,4,8],true)){throw new \InvalidArgumentException('Unknown observation flag.');}
        $this->transaction(function()use($id,$flag):void{$r=$this->target($id);$this->db->update($this->tables[0],['observation_flags'=>(int)$r['observation_flags']|$flag],[['id','=',$id]]);});
    }
    public static function closeRow(Connection $db,array $r): void
    {
        if($r['observation_state']!=='collecting'){return;}$now=$db->now();
        $db->update(Schema::tables()[0],['observation_state'=>'closed','observation_closed_at'=>$now,
            'closure_reason'=>$r['observation_deadline']<=$now?'deadline_expired':'collector_end','status'=>'unknown','verification'=>'unverified'],[['id','=',$r['id']]]);
    }
    public function forEvent(int $eventId,int $limit=100): array
    {
        if($eventId<1||$limit<1||$limit>500){throw new \InvalidArgumentException('Invalid evidence read.');}
        return $this->db->select($this->tables[1],[['event_id','=',$eventId]],['sequence'], $limit);
    }
    public function delete(int $id,?string $uuid=null): void
    {
        if(!$this->admin){throw new \RuntimeException('Deletion requires administrative scope.');}
        Validation::uuid($uuid);
        if($this->admin->state()['kind']!=='record'||$this->admin->state()['parameters']!==hash('sha256',serialize(['delete'=>$id,'event_uuid'=>$uuid]))){throw new \RuntimeException('Deletion target not authorized.');}
        $this->transaction(function()use($id,$uuid):void{
            $r=$this->db->select($this->tables[0],[['id','=',$id]],[],1,'update')[0]??null;
            if($r&&($r['dataset_uuid']!==$this->context['dataset']||$r['event_uuid']!==$uuid)){throw new \RuntimeException('Deletion identity changed.');}
            if($r){self::deleteRow($this->db,$id);}
        });
    }
    public static function deleteRow(Connection $db,int $id): void
    {
        [$e,$f]=Schema::tables();$db->delete($f,[['event_id','=',$id]]);$db->delete($e,[['id','=',$id]]);
    }
    public function reconcile(int $id,bool $stale=false): void
    {
        $this->transaction(function()use($id):void{$r=$this->target($id);if($r['observation_state']!==null){$this->db->update($this->tables[0],['status'=>'unknown','verification'=>'unverified'],[['id','=',$id]]);}});
    }
    public function recoveryPage(int $after,int $limit=25): array
    {
        if($after<0||$limit<1||$limit>25){throw new \InvalidArgumentException('Invalid maintenance page.');}
        return $this->db->select($this->tables[0],[['id','>',$after]],['id'],$limit);
    }
}
