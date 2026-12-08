<?php
// Actual homepage category template, no configuration, sessions, database or mail.
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../includes/svg_icons.php';
define('BASE_URL','');
function e(string $text):string{return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$source=file_get_contents(__DIR__.'/../index.php');$section=strpos($source,'id="services"');
$start=strpos($source,'<?php foreach ($categories as $cat): ?>',$section);
$end=strpos($source,'<?php endforeach; ?>',$start)+strlen('<?php endforeach; ?>');
if($section===false||$start===false||$end<=$start)throw new RuntimeException('Homepage template boundary changed.');
$checks=0;
foreach([null,'','Synthetic <script>alert(1)</script> café']as$description){
    $categories=[['id'=>1,'name'=>'Synthetic category','icon'=>'wrench','description'=>$description]];
    ob_start();try{eval('?>'.substr($source,$start,$end-$start));$html=ob_get_contents();}finally{ob_end_clean();}
    if(!str_contains($html,'Synthetic category')||str_contains($html,'<script>'))throw new RuntimeException('Homepage category rendering/escaping failed.');$checks+=2;
}
echo "PASS: $checks actual homepage nullable-description and escaping checks.\n";
