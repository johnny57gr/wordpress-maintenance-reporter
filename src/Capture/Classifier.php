<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter\Capture;

final class Classifier
{
    public static function project(array $event,array $evidence,bool $stale=false): array
    {
        $manual=$event['kind']!=='update'||(($event['source']??'')==='manual'&&($event['verification']??'')==='manual_assertion');
        $observed=$event['observed_version']??null;
        foreach($evidence as $row){if($row['evidence_type']==='version_observed'){$observed=json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR)['version']??null;}}
        return ['status'=>$manual?$event['status']:'unknown','verification'=>$manual?$event['verification']:'unverified','observed_version'=>$observed];
    }
}
