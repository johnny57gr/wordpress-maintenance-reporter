<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;
use JPTC\MaintenanceReporter\Storage\Connection;

abstract class SchemaDefinition
{
    public static function tables(): array
    {
        global $wpdb;
        if (!preg_match('/^[A-Za-z0-9_]{1,33}$/D',$wpdb->prefix)) { throw new \RuntimeException('Unsupported prefix.'); }
        return array_map(static fn($s)=>$wpdb->prefix.'maintenance_reporter_'.$s,['events','evidence','control']);
    }
    public static function definitions(bool $legacy=false): array
    {
        [$e,$f,$c]=self::tables();
        $cols=[
            $e=>['id'=>'bigint unsigned NOT NULL AUTO_INCREMENT','event_uuid'=>'char(36) NOT NULL','run_uuid'=>'char(36) DEFAULT NULL',
                'kind'=>'varchar(32) NOT NULL','component_type'=>'varchar(16) NOT NULL','component_key'=>'varchar(191) DEFAULT NULL',
                'from_version'=>'varchar(64) DEFAULT NULL','target_version'=>'varchar(64) DEFAULT NULL','observed_version'=>'varchar(64) DEFAULT NULL',
                'source'=>'varchar(24) NOT NULL','status'=>'varchar(24) NOT NULL','verification'=>'varchar(24) NOT NULL',
                'client_summary'=>'varchar(255) NOT NULL','actor_user_id'=>'bigint unsigned DEFAULT NULL','occurred_at'=>'datetime NOT NULL',
                'recorded_at'=>'datetime NOT NULL','format_version'=>'smallint unsigned NOT NULL DEFAULT 1'],
            $f=>['id'=>'bigint unsigned NOT NULL AUTO_INCREMENT','event_id'=>'bigint unsigned NOT NULL','sequence'=>'int unsigned NOT NULL',
                'dedupe_key'=>'varchar(64) DEFAULT NULL','evidence_type'=>'varchar(32) NOT NULL','payload_version'=>'smallint unsigned NOT NULL DEFAULT 1',
                'payload'=>'longtext NOT NULL','recorded_at'=>'datetime NOT NULL']];
        $idx=[$e=>['PRIMARY'=>['id'],'event_uuid'=>['event_uuid'],'occurred_at'=>['occurred_at','id'],'retention'=>['recorded_at','id'],'run_uuid'=>['run_uuid']],
            $f=>['PRIMARY'=>['id'],'event_sequence'=>['event_id','sequence'],'event_dedupe'=>['event_id','dedupe_key']]];
        if (!$legacy) {
            $cols[$e]+=['dataset_uuid'=>'char(36) DEFAULT NULL','observation_state'=>'varchar(16) DEFAULT NULL','observation_deadline'=>'datetime(6) DEFAULT NULL',
                'observation_closed_at'=>'datetime(6) DEFAULT NULL','closure_reason'=>'varchar(24) DEFAULT NULL','observation_flags'=>'smallint unsigned NOT NULL DEFAULT 0'];
            $cols[$f]['delivery_after_close']='tinyint unsigned DEFAULT NULL';
            $idx[$e]['expiry']=['observation_state','observation_deadline','id'];
            $cols[$c]=['id'=>'bigint unsigned NOT NULL','dataset_uuid'=>'char(36) NOT NULL','publication_epoch'=>'char(36) NOT NULL','mode'=>'varchar(16) NOT NULL',
                'protocol_version'=>'smallint unsigned NOT NULL','lifecycle_op_uuid'=>'char(36) NOT NULL','lifecycle_kind'=>'varchar(16) NOT NULL',
                'lifecycle_phase'=>'varchar(24) NOT NULL','policy_revision'=>'bigint unsigned NOT NULL','policy_digest'=>'char(64) NOT NULL'];
            $idx[$c]=['PRIMARY'=>['id']];
        }
        $out=[]; foreach($cols as $t=>$v){$out[$t]=['columns'=>$v,'indexes'=>$idx[$t]];} return $out;
    }
    public static function collation(): string
    {
        global $wpdb;
        if ($wpdb->charset!=='utf8mb4'||!preg_match('/^utf8mb4_[a-z0-9_]+$/D',$wpdb->collate)){throw new \RuntimeException('Unsupported encoding.');}
        return $wpdb->collate;
    }
    public static function matches(?array $a,array $e): bool
    {
        if(!$a||$a['engine']!=='InnoDB'||$a['collation']!==self::collation()||count($a['columns'])!==count($e['columns'])){return false;}
        foreach($a['columns'] as $c){
            $d=$e['columns'][$c['Field']]??''; preg_match('/^(.+?) (?:NOT NULL|DEFAULT NULL)/',$d,$m);preg_match('/DEFAULT ([0-9]+)/',$d,$v);
            $type=preg_replace('/\b(bigint|smallint|tinyint|int)\([0-9]+\)/','$1',strtolower($c['Type']));
            if($type!==($m[1]??'')||$c['Null']!==(str_contains($d,'NOT NULL')?'NO':'YES')||$c['Default']!==($v[1]??null)
                ||$c['Extra']!==(str_contains($d,'AUTO_INCREMENT')?'auto_increment':'')||(($c['Collation']??null)!==null&&$c['Collation']!==self::collation())){return false;}
        }
        $idx=[];foreach($a['indexes'] as $i){
            $unique=in_array($i['Key_name'],['PRIMARY','event_uuid','event_sequence','event_dedupe'],true);
            if((int)$i['Non_unique']!==($unique?0:1)||$i['Sub_part']!==null){return false;}
            $idx[$i['Key_name']][(int)$i['Seq_in_index']]=$i['Column_name'];
        }
        foreach($idx as &$parts){ksort($parts);$parts=array_values($parts);}unset($parts);return $idx==$e['indexes'];
    }
    public static function verify(Connection $db): void
    {
        foreach(self::definitions() as $t=>$d){if(!self::matches($db->describe($t),$d)){throw new \RuntimeException('Schema manifest mismatch.');}}
    }
    public static function verifyAdoption(Connection $db): void
    {
        $v=Authority::option($db,Schema::OPTION);$tables=self::tables();
        if($v===null&&count(array_filter($tables,static fn($t)=>$db->describe($t)!==null))===0){
            foreach(Authority::OPTIONS as $key){if(Authority::option($db,$key)!==null){throw new \RuntimeException('Orphan lifecycle metadata requires review.');}}
            return;
        }
        if((string)$v!=='1'||$db->describe($tables[2])!==null){throw new \RuntimeException('Owned v1 or empty manifest required.');}
        foreach(self::definitions(true) as $t=>$d){if(!self::matches($db->describe($t),$d)){throw new \RuntimeException('Unrecognized v1 schema.');}}
    }
    private static function indexSql(string $k,array $v): string
    {
        return ($k==='PRIMARY'?'PRIMARY KEY':(in_array($k,['event_uuid','event_sequence','event_dedupe'],true)?'UNIQUE KEY':'KEY').' `'.$k.'`').' (`'.implode('`,`',$v).'`)';
    }
    public static function install(Authority $a): void
    {
        if($a->state()['kind']!=='install'){throw new \RuntimeException('Install authority required.');}
        $db=$a->db;$defs=self::definitions();$digest=hash('sha256',serialize($defs));
        $a->transaction(function(Authority $a)use($digest):void{
            $s=$a->state();if(!$s['intent']){
                $existing=[];foreach(self::tables() as $t){if($a->db->describe($t)!==null){$existing[]=$t;}}
                $a->save('install_prepared',[],['kind'=>'install','dataset'=>$s['dataset'],'schema'=>2,'manifest'=>$digest,'existing'=>$existing]);
            }
            elseif(($s['intent']['manifest']??'')!==$digest){throw new \RuntimeException('Install intent mismatch.');}
            $a->optionWrite(Lifecycle::OPTION,null,true);
        });
        foreach($defs as $table=>$def){
            $actual=$db->describe($table);
            if($actual===null){
                if(in_array($table,$a->state()['intent']['existing'],true)||isset($a->state()['checkpoint']['create_'.$table])){throw new \RuntimeException('Previously owned schema object disappeared.');}
                $parts=[];foreach($def['columns'] as $k=>$v){$parts[]='`'.$k.'` '.$v;}foreach($def['indexes'] as $k=>$v){$parts[]=self::indexSql($k,$v);}
                $a->ddl('create_'.$table,'CREATE TABLE `'.$table.'` ('.implode(',',$parts).') ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE '.self::collation(),static fn(Connection $d)=>self::matches($d->describe($table),$def));
            }elseif(!self::matches($actual,$def)){
                $base=self::definitions(true)[$table]??null;if(!$base){throw new \RuntimeException('Unknown partial schema.');}
                // Recognize only exact states on the ordered additive path, including interrupted later steps.
                $path=[$base];$steps=[];
                foreach($def['columns'] as $k=>$v){if(isset($base['columns'][$k])){continue;}$base['columns'][$k]=$v;$path[]=$base;$steps[]=['add_'.$k,'ADD COLUMN `'.$k.'` '.$v];}
                foreach($def['indexes'] as $k=>$v){if(isset($base['indexes'][$k])){continue;}$base['indexes'][$k]=$v;$path[]=$base;$steps[]=['index_'.$k,'ADD '.self::indexSql($k,$v)];}
                $position=null;foreach($path as $i=>$shape){if(self::matches($actual,$shape)){$position=$i;break;}}
                if($position===null){throw new \RuntimeException('Migration shape mismatch.');}
                for($i=$position;$i<count($steps);++$i){[$key,$sql]=$steps[$i];$target=$path[$i+1];$a->ddl($key,'ALTER TABLE `'.$table.'` '.$sql,static fn(Connection $d)=>self::matches($d->describe($table),$target));}
            }
        }
        self::verify($db);[$events]=self::tables();$cursor=(int)($a->state()['checkpoint']['backfill']??0);
        $processed=0;$deadline=hrtime(true)+2000000000;
        do{
            $rows=$db->select($events,[['id','>',$cursor]],['id'],25);
            if($rows&&($processed>=250||hrtime(true)>=$deadline)){
                throw new \RuntimeException('Activation backfill checkpoint saved; explicit lifecycle resume required for operation '.$a->state()['operation'].'.');
            }
            if($rows){$a->transaction(function(Authority $a)use($events,$rows):void{
                foreach($rows as $row){
                    $r=$a->db->select($events,[['id','=',$row['id']]],[],1,'update')[0];$data=['dataset_uuid'=>$a->state()['dataset']];
                    if($r['kind']==='update'&&!($r['source']==='manual'&&$r['verification']==='manual_assertion')){$data+=['status'=>'unknown','verification'=>'unverified','observation_state'=>'closed','closure_reason'=>'legacy_import'];}
                    $a->db->update($events,$data,[['id','=',$row['id']]]);$a->save('backfill',['backfill'=>(int)$row['id']]);
                }
            });$cursor=(int)$rows[count($rows)-1]['id'];$processed+=count($rows);}
        }while(count($rows)===25);
    }
}
