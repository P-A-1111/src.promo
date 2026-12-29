<?php
/* Country -> language algorithm for palv.org / Merchant (Pietro 2026-12-23).
   A country is kept when at least one of its official/main languages is
   one of the site's 15 LibreTranslate languages, or when it is a proven
   exception that already works (UA AE KZ US). One language covers many
   countries (es -> Spain + Spanish-speaking Latin America, ar -> the
   Arabic-speaking Middle East/North Africa, en/fr/pt likewise), which is
   why 15 languages keep 76 of the 103 configured Merchant countries.
   This decides targeting only: it never invents shipping cost, currency
   or content language. Currency/shipping stay in merchant.php targets,
   which only submit offers whose feed country+currency really match. */

function palv_translated_languages():array{
 return ['en','pt','es','fr','de','it','ja','ko','zh','ar','hi','ru','tr','nl','pl'];
}
function palv_country_exceptions():array{
 /* Already working in Merchant even where the main language is not
    translated (UA uk, KZ kk) or kept as proven markets (AE, US). */
 return ['UA','AE','KZ','US'];
}
/* Official/main languages per country (ISO 639-1), for every country
   configured in Merchant (103) plus neighbours the catalog may add.
   Main language first. Widely spoken but non-official languages are
   left out on purpose (e.g. MY ms only, IL he only) so the decision
   stays explainable. */
function palv_country_languages():array{
 return [
  'AE'=>['ar'],'AO'=>['pt'],'AR'=>['es'],'AT'=>['de'],'AU'=>['en'],
  'BE'=>['nl','fr','de'],'BH'=>['ar'],'BR'=>['pt'],'BY'=>['be','ru'],
  'CA'=>['en','fr'],'CH'=>['de','fr','it'],'CI'=>['fr'],'CL'=>['es'],
  'CM'=>['fr','en'],'CO'=>['es'],'CR'=>['es'],'CY'=>['el','tr'],
  'DE'=>['de'],'DO'=>['es'],'DZ'=>['ar'],'EC'=>['es'],'EG'=>['ar'],
  'ES'=>['es'],'FR'=>['fr'],'GB'=>['en'],'GH'=>['en'],'GT'=>['es'],
  'HK'=>['zh','en'],'IE'=>['en','ga'],'IN'=>['hi','en'],'IT'=>['it'],
  'JO'=>['ar'],'JP'=>['ja'],'KE'=>['en','sw'],'KR'=>['ko'],'KW'=>['ar'],
  'KZ'=>['kk','ru'],'LB'=>['ar'],'LI'=>['de'],'LU'=>['fr','de','lb'],
  'MA'=>['ar'],'MG'=>['mg','fr'],'MT'=>['mt','en'],'MU'=>['en','fr'],
  'MX'=>['es'],'MZ'=>['pt'],'NG'=>['en'],'NI'=>['es'],'NL'=>['nl'],
  'NZ'=>['en','mi'],'OM'=>['ar'],'PA'=>['es'],'PE'=>['es'],
  'PH'=>['en','tl'],'PK'=>['ur','en'],'PL'=>['pl'],'PR'=>['es','en'],
  'PT'=>['pt'],'PY'=>['es','gn'],'RU'=>['ru'],'SA'=>['ar'],
  'SG'=>['en','ms','zh','ta'],'SN'=>['fr'],'SV'=>['es'],'TN'=>['ar'],
  'TR'=>['tr'],'TW'=>['zh'],'TZ'=>['sw','en'],'UA'=>['uk'],
  'UG'=>['en'],'US'=>['en'],'UY'=>['es'],'VE'=>['es'],'ZA'=>['en'],
  'ZM'=>['en'],'ZW'=>['en'],
  /* Removed in Merchant: no official/main language is translated. */
  'BD'=>['bn'],'BG'=>['bg'],'CZ'=>['cs'],'DK'=>['da'],'EE'=>['et'],
  'ET'=>['am'],'FI'=>['fi','sv'],'GE'=>['ka'],'GR'=>['el'],'HR'=>['hr'],
  'HU'=>['hu'],'ID'=>['id'],'IL'=>['he'],'KH'=>['km'],'LK'=>['si','ta'],
  'LT'=>['lt'],'LV'=>['lv'],'MM'=>['my'],'MY'=>['ms'],'NO'=>['no'],
  'NP'=>['ne'],'RO'=>['ro'],'SE'=>['sv'],'SK'=>['sk'],'TH'=>['th'],
  'UZ'=>['uz'],'VN'=>['vi'],
  /* Catalog neighbours, decided by the same rule if ever configured. */
  'BO'=>['es'],'CN'=>['zh'],'QA'=>['ar'],'SI'=>['sl'],'IS'=>['is'],
  'RS'=>['sr'],'BA'=>['bs','hr','sr'],'AL'=>['sq'],'MK'=>['mk'],
  'MD'=>['ro'],'ME'=>['cnr'],'AD'=>['ca'],'MC'=>['fr'],'SM'=>['it'],
  'CV'=>['pt'],'ST'=>['pt'],'GQ'=>['es','fr','pt'],'HN'=>['es'],
  'CU'=>['es'],'JM'=>['en'],'TT'=>['en'],'BZ'=>['en'],'GY'=>['en'],
  'SR'=>['nl'],'AW'=>['nl','pap'],'CW'=>['nl','pap'],'RE'=>['fr'],
  'PF'=>['fr'],'NC'=>['fr'],
 ];
}
/* Countries configured in Merchant before the language cleanup. */
function palv_merchant_configured_countries():array{
 return ['AE','AO','AR','AT','AU','BE','BH','BR','BY','CA','CH','CI','CL','CM','CO','CR','CY','DE','DO','DZ','EC','EG','ES','FR','GB','GH','GT','HK','IE','IN','IT','JO','JP','KE','KR','KW','KZ','LB','LI','LU','MA','MG','MT','MU','MX','MZ','NG','NI','NL','NZ','OM','PA','PE','PH','PK','PL','PR','PT','PY','RU','SA','SG','SN','SV','TN','TR','TW','TZ','UA','UG','US','UY','VE','ZA','ZM','ZW',
 'BD','BG','CZ','DK','EE','ET','FI','GE','GR','HR','HU','ID','IL','KH','LK','LT','LV','MM','MY','NO','NP','RO','SE','SK','TH','UZ','VN'];
}
/* Decide one country. Returns keep bool, matched translated language
   (first official/main language the site translates), all languages
   and a human reason. Unknown country: removed, reason says why. */
function palv_country_decision(string $cc):array{
 $cc=strtoupper(trim($cc));
 $langs=palv_country_languages()[$cc]??null;
 if($langs===null)return ['country'=>$cc,'keep'=>false,'language'=>null,'languages'=>[],
   'reason'=>'unknown country, no language mapping'];
 $translated=palv_translated_languages();
 $matched=null;
 foreach($langs as $l){if(in_array($l,$translated,true)){$matched=$l;break;}}
 if(in_array($cc,palv_country_exceptions(),true))
  return ['country'=>$cc,'keep'=>true,'language'=>$matched,'languages'=>$langs,
   'reason'=>'proven exception already working in Merchant'.
     ($matched?' (also translated: '.$matched.')':' (main language '.implode('/',$langs).' not translated)')];
 if($matched!==null)
  return ['country'=>$cc,'keep'=>true,'language'=>$matched,'languages'=>$langs,
   'reason'=>'official/main language '.$matched.' is one of the 15 translated languages'];
 return ['country'=>$cc,'keep'=>false,'language'=>null,'languages'=>$langs,
  'reason'=>'official/main language '.implode('/',$langs).' is not among the 15 translated languages'];
}
/* Reconciled decision list for a configured set (default: Merchant 103). */
function palv_country_decisions(?array $configured=null):array{
 $configured=$configured??palv_merchant_configured_countries();
 $out=['configured'=>count($configured),'kept'=>[],'removed'=>[],'decisions'=>[]];
 foreach($configured as $cc){
  $d=palv_country_decision($cc);
  $out['decisions'][$d['country']]=$d;
  if($d['keep'])$out['kept'][]=$d['country'];else $out['removed'][]=$d['country'];
 }
 sort($out['kept']);sort($out['removed']);
 return $out;
}
function palv_kept_countries(?array $configured=null):array{
 return palv_country_decisions($configured)['kept'];
}
