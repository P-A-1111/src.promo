<?php
chdir('/opt/src-src');require '/opt/src-src/lib.php';require '/opt/src-src/travel.php';require '/opt/src-src/features.php';require '/opt/src-src/typesense.php';require '/opt/src-src/merchant.php';
$want=array_flip(explode(',',strtoupper($argv[1]??'')));
$limit=max(1,(int)($argv[2]??1000));
foreach(merchant_shipping_countries() as $t){
 if(!isset($want[$t['country']]))continue;
 for($try=0;$try<3;$try++){
  try{$r=merchant_fetch_shipping($t['country'],$t['currency'],$t['language'],$limit);echo $r[0].": ".$r[1]." (".$r[2].")\n";break;}
  catch(Throwable $e){echo $t['country']." error try$try ".$e->getMessage()."\n";sleep(5);}
 }
 flush();
}
echo "DONE\n";
