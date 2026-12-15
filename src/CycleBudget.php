<?php
declare(strict_types=1);
namespace CommitAtlas;

/** Bounded feedback control: never increase concurrency or bypass API cooldowns. */
final class CycleBudget
{
    public static function api(array $profiles,array $refresh,int $graphqlRetry,int $restRetry,int $now,bool $full):array
    {
        if(!$full)return ['total_seconds'=>245,'profile_seconds'=>20,'profile_limit'=>512,'annual_limit'=>600,'rest_seconds'=>45,'rest_pages'=>10,'rest_max_seconds'=>45,'geo_seconds'=>0,'geo_requests'=>0];
        $rate=(float)($profiles['updated']??0)/max(1.0,(float)($profiles['elapsed_seconds']??1));
        $profileSeconds=($profiles['attempted']??0)>=64 ? ($rate>=20?180:($rate<5?90:120)) : 120;
        $profileLimit=max(4000,min(8000,(int)ceil($rate*$profileSeconds*1.4)));
        $annualRate=(float)($refresh['attempted']??0)/max(1.0,(float)($refresh['elapsed_seconds']??1));
        $annualLimit=max(6000,min(12000,(int)ceil($annualRate*2400*1.4)));
        $restSeconds=$restRetry>$now+2700?0:180;
        if($graphqlRetry>$now+300)$profileSeconds=0;
        return ['total_seconds'=>2700,'profile_seconds'=>$profileSeconds,'profile_limit'=>$profileLimit,
            'annual_limit'=>$annualLimit,'rest_seconds'=>$restSeconds,'rest_pages'=>500,
            'rest_max_seconds'=>600,'geo_seconds'=>600,'geo_requests'=>240];
    }

    public static function archive(array $last,?array $pending=null,int $workers=3):array
    {
        if($pending!==null&&isset($last['sources'])){
            $costs=[];
            foreach(['gharchive'=>10.0,'opendigger'=>45.0] as $source=>$fallback){
                $stats=$last['sources'][$source]??[];
                $costs[$source]=($stats['hours']??0)>0?max(1.0,(float)$stats['seconds']/(int)$stats['hours']):$fallback;
            }
            $stops=$last['stop_reasons']??[];
            $constrained=in_array('disk_reserve',$stops,true)||($last['worker_errors']??0)>0;
            $workers=max(1,min($workers,(int)($last['workers']??$workers)));
            // Match the available parallel API lane while keeping ample time
            // for worker merge, packing, integrity checks and upload.
            $seconds=$constrained?1500:2100;
            $capacity=$seconds*$workers*($constrained?0.60:0.82);
            $remaining=0.0;
            foreach($costs as $source=>$cost)$remaining+=max(0,(int)($pending[$source]??0))*$cost;
            $share=$remaining>0?min(1.0,$capacity/$remaining):0.0;
            $original=max(0,(int)($pending['gharchive']??0));
            $mirror=max(0,(int)($pending['opendigger']??0));
            $h=min($original,720,max($original?1:0,(int)floor($original*$share)));
            // Always leave room for recently available mirror hours.
            $m=min($mirror,240,max(min($mirror,24),(int)floor($mirror*$share)));
            return ['historical'=>$h,'mirror'=>$m,'seconds'=>$seconds,'cost_seconds'=>$costs,'pending'=>$pending,'predicted_worker_seconds'=>round($h*$costs['gharchive']+$m*$costs['opendigger'],2)];
        }
        $historical=max(72,min(480,(int)($last['historical_budget']??144)));
        $mirror=max(12,min(96,(int)($last['mirror_budget']??24)));
        if(!isset($last['elapsed_seconds']))return ['historical'=>$historical,'mirror'=>$mirror,'seconds'=>1500];
        $elapsed=max(1.0,(float)$last['elapsed_seconds']);
        $hours=max(0,(int)($last['hours']??0));
        $failed=max(0,(int)($last['failed']??0));
        $stops=$last['stop_reasons']??array_filter([$last['stop_reason']??null]);
        if(in_array('disk_reserve',$stops,true)||($last['worker_errors']??0)>0){
            $factor=0.65;
        }elseif($failed>max(3,0.2*($hours+$failed))){
            $factor=1.0;
        }elseif($hours>=0.8*($historical+$mirror)){
            $factor=max(0.75,min(1.6,1150/$elapsed));
        }else{
            // Some source hours may not exist yet; don't infer throughput
            // from a short run that exhausted its eligible targets.
            $factor=1.0;
        }
        $mirrorFactor=$factor;
        $mirrorDone=(int)($last['sources']['opendigger']['hours']??0);
        if($factor>=1.0&&$mirrorDone>=$mirror&&$mirror>0)$mirrorFactor=max($factor,1.25);
        return ['historical'=>max(72,min(480,(int)ceil($historical*$factor))),
            'mirror'=>max(12,min(96,(int)ceil($mirror*$mirrorFactor))),'seconds'=>1500];
    }

    public static function annualRemaining(int $deadline,int $now,bool $full):int
    {
        return max(0,min($full?2550:180,$deadline-$now));
    }

    public static function geoTopUpSeconds(int $deadline,int $now,bool $full):int
    {
        // Use slack only after the annual lane finished its planned work.
        // Keep the same per-request pacing and shared API cooldowns.
        $seconds=min(1200,max(0,$deadline-$now-5));
        return $full&&$seconds>=30?$seconds:0;
    }

    public static function runApi(Database $db,string $token,bool $full):array
    {
        $now=time();
        $plan=self::api(json_decode($db->meta('last_profiles','{}'),true)?:[],
            json_decode($db->meta('last_refresh','{}'),true)?:[],
            (int)$db->meta('graphql_retry_at','0'),(int)$db->meta('rest_retry_at','0'),$now,$full);
        $deadline=$now+$plan['total_seconds'];
        $result=['mode'=>$full?'full':'smoke','plan'=>$plan,'lanes'=>[]];
        $run=function(string $lane,callable $action)use(&$result):void{
            $start=microtime(true);
            try{
                $action();$status='completed';
            }catch(\Throwable $e){
                // Keep successful transactional work, without printing arbitrary upstream data.
                $status='interrupted';
                fwrite(STDERR,"API lane $lane interrupted; retaining committed results\n");
            }
            $result['lanes'][$lane]=['status'=>$status,'elapsed_seconds'=>round(microtime(true)-$start,2)];
        };
        if($plan['profile_seconds']>0&&(int)$db->meta('graphql_retry_at','0')<=time()){
            $run('profiles',fn()=>(new GitHub($db,new Http($token)))->profiles($plan['profile_limit'],$plan['profile_seconds']));
        }
        // Freeze candidates before discovery adds accounts outside the
        // authoritative bounded plan. Run the cheap, capped lanes first and
        // give the expensive annual lane their actual unused time, rather
        // than permanently subtracting pessimistic reservations.
        $queues=null;
        if((int)$db->meta('graphql_retry_at','0')<=time()){
            $run('annual_plan',function()use($db,$token,$plan,&$queues):void{
                $queues=(new GitHub($db,new Http($token)))->annualCandidates($plan['annual_limit'],time());
            });
        }
        $geoSeconds=$full&&(int)$db->meta('search_retry_at','0')<=time()&&(int)$db->meta('graphql_retry_at','0')<=time()?$plan['geo_seconds']:0;
        if($geoSeconds>0){
            $geoSeconds=max(0,min($geoSeconds,$deadline-time()-$plan['rest_seconds']));
            if($geoSeconds>5)$run('geo',fn()=>(new GeoDiscovery($db,new Http($token)))->run($geoSeconds,$plan['geo_requests']));
        }
        $restBefore=(int)$db->meta('rest_retry_at','0');
        $restSeconds=max(0,min($plan['rest_seconds'],$plan['rest_max_seconds'],$deadline-time()));
        if($restSeconds>0&&$restBefore<=time()){
            $run('discovery',fn()=>(new GitHub($db,new Http($token)))->discover($plan['rest_pages'],$restSeconds));
        }
        $restAfter=(int)$db->meta('rest_retry_at','0');
        $annualSeconds=self::annualRemaining($deadline,time(),$full);
        // A newly imposed REST cooldown may be a shared secondary limit.
        // Be conservative rather than starting another lane on that token.
        if($queues!==null&&$annualSeconds>0&&(int)$db->meta('graphql_retry_at','0')<=time()&&
           !($restAfter>$restBefore&&$restAfter>time())){
            $result['annual_budget_seconds']=$annualSeconds;
            $run('annual',fn()=>(new GitHub($db,new Http($token)))->refresh($plan['annual_limit'],$annualSeconds,$queues));
        }
        $extra=self::geoTopUpSeconds($deadline,time(),$full);
        if($extra>0&&($result['lanes']['annual']['status']??null)==='completed'&&
            ($result['lanes']['geo']['status']??null)==='completed'&&
            max((int)$db->meta('search_retry_at','0'),(int)$db->meta('graphql_retry_at','0'),(int)$db->meta('rest_retry_at','0'))<=time()){
            $run('geo_top_up',function()use($db,$token,$extra):void{
                $first=json_decode($db->meta('last_geo','{}'),true)?:[];
                $later=(new GeoDiscovery($db,new Http($token)))->run($extra,(int)ceil($extra/2.5));
                foreach(['requests','estimate_requests','candidates','verified','resolved','unresolved','splits','incomplete','saturated','elapsed_seconds'] as $key)
                    $later[$key]=($first[$key]??0)+($later[$key]??0);
                $later['top_up_seconds']=$extra;
                $later['http_initial']=$first['http']??null;
                $db->setMeta('last_geo',json_encode($later,JSON_THROW_ON_ERROR));
            });
        }
        $result['elapsed_seconds']=time()-$now;
        $db->setMeta('last_api_cycle',json_encode($result,JSON_THROW_ON_ERROR));
        return $result;
    }
}
