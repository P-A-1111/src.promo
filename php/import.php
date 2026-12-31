<?php
require __DIR__.'/lib.php';
require __DIR__.'/travel.php';
require __DIR__.'/features.php';
require __DIR__.'/typesense.php';
require __DIR__.'/merchant.php';
require __DIR__.'/translate.php';
if(PHP_SAPI!=='cli'){http_response_code(403);exit("CLI only\n");}
$args=$argv;array_shift($args);
if(in_array('--travel-check',$args,true)){$c=tp_cfg();foreach($c as $k=>$v)echo "travelpayouts $k: ".($v!==''?'set':'MISSING')."\n";echo 'missing: '.(implode(',',tp_missing())?:'none')."\n";}
if(in_array('--seed',$args,true)){seed_demo();echo "seeded demo + guides\n";}
$only=null;foreach($args as $a)if(str_starts_with($a,'--source='))$only=substr($a,9);
if(in_array('--all',$args,true)||$only){foreach(import_all($only) as $r)echo $r[0].": ".$r[1]." (".$r[2].")\n";}
foreach($args as $a)if(str_starts_with($a,'--short-titles')){$n=max(1,min(1000,str_contains($a,'=')?(int)substr($a,strpos($a,'=')+1):200));$r=llm_short_titles($n);echo $r[0].": ".$r[1]." (".$r[2].")\n";}foreach($args as $a)if(str_starts_with($a,'--merchant-sync')){$n=max(1,min(30000,str_contains($a,'=')?(int)substr($a,strpos($a,'=')+1):200));$r=merchant_sync($n);echo $r[0].": ".$r[1]." (".$r[2].")\n";}foreach($args as $a)if(str_starts_with($a,'--merchant-us-shipping')){$n=max(1,min(500,str_contains($a,'=')?(int)substr($a,strpos($a,'=')+1):200));$r=merchant_fetch_us_shipping($n);echo $r[0].": ".$r[1]." (".$r[2].")\n";}if(in_array('--merchant-fix-issues',$args,true)){$r=merchant_apply_issue_fixes();echo $r[0].": ".$r[1]." (".$r[2].")\n";}foreach($args as $a)if(str_starts_with($a,'--merchant-shipping-all')){$n=max(1,min(300,str_contains($a,'=')?(int)substr($a,strpos($a,'=')+1):80));foreach(merchant_shipping_countries() as $t){$r=merchant_fetch_shipping($t['country'],$t['currency'],$t['language'],$n);echo $r[0].": ".$r[1]." (".$r[2].")\n";}}if(in_array('--merchant-audit',$args,true)){echo json_encode(merchant_audit_counts(),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";}if(in_array('--merchant-register',$args,true)){$r=merchant_register();echo $r[0].": ".$r[1]." (".$r[2].")\n";}if(in_array('--typesense-sync',$args,true)){$r=ts_sync();echo $r[0].": ".$r[1]." (".$r[2].")\n";}foreach($args as $a)if(str_starts_with($a,'--translate-seed')){$n=max(1,min(2000,str_contains($a,'=')?(int)substr($a,strpos($a,'=')+1):300));$r=translate_seed($n);echo $r[0].": ".$r[1]." (".$r[2].")\n";}foreach($args as $a)if(preg_match('/^--translate(=\d+)?$/',$a)){$n=max(1,min(500,str_contains($a,'=')?(int)substr($a,strpos($a,'=')+1):96));$r=translate_queue($n);echo $r[0].": ".$r[1]." (".$r[2].")\n";}foreach($args as $a)if(preg_match('/^--fingerprint-warm(=\d+)?$/',$a)){$n=max(1,min(200,str_contains($a,'=')?(int)substr($a,strpos($a,'=')+1):48));$r=fingerprint_warm($n);echo $r[0].": ".$r[1]." (".$r[2].")\n";}if(in_array('--maintenance',$args,true)){echo json_encode(db_maintenance())."\n";}
if(in_array('--all',$args,true))db_maintenance();
if(in_array('--stats',$args,true)||!$args){$pdo=db();echo "offers=".$pdo->query("SELECT COUNT(*) FROM offers")->fetchColumn()." demo=".$pdo->query("SELECT COUNT(*) FROM offers WHERE demo=1")->fetchColumn()." guides=".$pdo->query("SELECT COUNT(*) FROM guides")->fetchColumn()."\n";
 echo "env: AWIN_FEED_URL CJ_FEED_URL EBAY_OAUTH_TOKEN/EBAY_FEED_URL ALIEXPRESS_FEED_URL TRAVELPAYOUTS_FEED_URL\n";}
