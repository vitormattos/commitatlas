<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use CommitAtlas\Country;

$dir=$argv[1]??dirname(__DIR__).'/build_production';
$base=rtrim(getenv('PAGES_BASE_URL')?:'','/');
if(!preg_match('~^(?:/[a-zA-Z0-9_.-]+)*$~D',$base))throw new RuntimeException('Invalid base URL');
$html=file_get_contents($dir.'/index.html');
if($html===false)throw new RuntimeException('Build the site first');
$escape=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$regions=array_filter(Country::names(),static fn($code)=>preg_match('/^[A-Z]{2}$/D',(string)$code)===1,ARRAY_FILTER_USE_KEY);
$regions['ZZ']='Unknown / unresolved location';
asort($regions,SORT_NATURAL|SORT_FLAG_CASE);
$links=[];
foreach($regions as $code=>$name){
    $slug=strtolower($code);
    $path=$dir.'/country/'.$slug;
    if(!is_dir($path)&&!mkdir($path,0775,true))throw new RuntimeException('Cannot create country page');
    $title=$escape($name.' · CommitAtlas');
    $description=$escape('Explore GitHub activity rankings for '.$name.'. Public observed events and verified GitHub contribution samples.');
    $page=str_replace('<title>CommitAtlas</title>',"<title>$title</title>\n    <meta name=\"atlas-country\" content=\"$code\">",$html);
    $page=preg_replace('~<meta name="description" content="[^"]*">~','<meta name="description" content="'.$description.'">',$page,1);
    $page=str_replace('<h1>Every contribution counts.</h1>','<h1>'.$escape($name).' — GitHub activity rankings</h1>',$page);
    if(file_put_contents($path.'/index.html',$page)!==strlen($page))throw new RuntimeException('Cannot write country page');
    $links[]='<li><a href="'.$escape($base.'/country/'.$slug.'/').'">'.$escape($name).' ('.$code.')</a></li>';
}
$list=preg_replace('~<main class="shell">.*?</main>~s','<main class="shell"><h1>Country and territory rankings</h1><p>Browse every supported location. Countries without discovered accounts have an empty ranking.</p><ul>'.implode("\n",$links).'</ul></main>',$html,1);
$list=str_replace('<title>CommitAtlas</title>','<title>Countries and territories · CommitAtlas</title>',$list);
file_put_contents($dir.'/country/index.html',$list);
echo 'Generated '.count($regions)." country/territory URLs.\n";
