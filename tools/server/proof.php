<?php /* prints SQL giving the same row counts and md5s as prove() */
putenv('PORTAL_DATA='.sys_get_temp_dir().'/pp'); require ''.__DIR__.'/../../site/private/lib.php'; require ''.__DIR__.'/../../site/private/rules.php'; require ''.__DIR__.'/../../site/private/move.php';
$q=[]; foreach([...COPY,'notifications','channel_reads'] as $t){ $key=ORDER[$t]??'id'; $c=array_values(array_diff(cols($t),LISTS,['n','emailed_at','email_token'])); sort($c);
 $l=implode("||'|'||",array_map(fn($k)=>preg_match('/_at$|^at$/',$k)?"coalesce(to_jsonb($k)#>>'{}','')":"coalesce($k::text,'')",$c));
 $w=$t==='notifications'||$t==='channel_reads'?" where user_id=(select id from public.profiles where role='admin')":'';
 $o=in_array($key,['id']) && in_array($t,['settings','audit_log'])?$key:"$key::text collate \"C\"";
 $q[]="select '$t' t, count(*) n, md5(coalesce(string_agg($l, E'\\n' order by $o),'')) h from public.$t$w"; }
echo implode("\nunion all ",$q);
