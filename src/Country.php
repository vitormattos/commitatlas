<?php
declare(strict_types=1);

namespace CommitAtlas;

final class Country
{
    public static function names(string $locale = 'en'): array
    {
        if (!in_array($locale, ['en','pt','es','fr','de'], true)) {
            throw new \InvalidArgumentException('Unsupported country locale');
        }
        // Read the locked Symfony Intl locale data without requiring ext-intl.
        $data = require dirname(__DIR__).'/vendor/symfony/intl/Resources/data/regions/'.$locale.'.php';
        return $data['Names'] + $data['UserAssignedNames'];
    }

    public static function name(string $iso): string
    {
        return self::names()[$iso] ?? $iso;
    }

    /** Curated exact components, not probabilistic geolocation or citizenship. */
    public static function searchAliases():array
    {
        return [
            'BR'=>['Brasil','Rio de Janeiro','São Paulo','Belo Horizonte','Brasília','Curitiba','Porto Alegre','Recife','Florianópolis','Minas Gerais','Rio Grande do Sul','Santa Catarina','Campinas','Goiânia','São José dos Campos','São Bernardo do Campo','São Caetano do Sul','Guarulhos','Ribeirão Preto','Uberlândia','Juiz de Fora','Joinville','Blumenau','Londrina','Maringá','Foz do Iguaçu','Caxias do Sul','João Pessoa','Teresina','Porto Velho','Rio Branco','Boa Vista, Brasil','Macapá','Palmas, Tocantins','Campo Grande, Mato Grosso do Sul','Cuiabá','Natal, Rio Grande do Norte','Vitória, Espírito Santo','São Luís','Niterói','Duque de Caxias','Nova Iguaçu','Petrópolis','Volta Redonda','Resende, RJ','Bauru','Sorocaba','Piracicaba','São Carlos','Taubaté','Jundiaí','Osasco','Araraquara','Itajaí','Chapecó','Criciúma','Pelotas','Santa Maria, RS','Novo Hamburgo','Passo Fundo'],
            'GB'=>['UK','United Kingdom','Scotland','England','Wales','Glasgow','Edinburgh','Birmingham, UK','London, UK'],
            'PT'=>['Portugal','Lisboa','Porto, Portugal'],
            'DE'=>['Deutschland','Berlin, Germany','München','Hamburg, Germany','Frankfurt am Main'],
            'FR'=>['France','Île-de-France','Marseille, France','Lyon, France'],
            'IN'=>['India','Bengaluru','Bangalore','Hyderabad, India','Mumbai','New Delhi','Chennai','Pune','Karnataka','Tamil Nadu'],
            'JP'=>['Japan','日本','東京','Tokyo','Osaka'],
            'CN'=>['China','中国','北京','上海','Beijing','Shanghai','Shenzhen'],
            'KR'=>['South Korea','대한민국','서울','Seoul'],
            'TW'=>['Taiwan','台灣','臺灣','Taipei'],
            'RU'=>['Россия','Moscow, Russia','Москва'],
            'ES'=>['España','Madrid, Spain','Barcelona, Spain'],
            'IT'=>['Italia','Milano','Roma, Italia'],
            'PL'=>['Polska','Warszawa','Kraków'],
            'UA'=>['Україна','Kyiv','Київ'],
            'TR'=>['Türkiye','İstanbul','Ankara'],
            'NL'=>['Nederland','Amsterdam, Netherlands'],
            'ID'=>['Indonesia','Jakarta','Bandung'],
            'VN'=>['Việt Nam','Hà Nội','Ho Chi Minh City'],
            'MX'=>['México','Ciudad de México','Guadalajara, Mexico'],
            'AR'=>['Argentina','Buenos Aires, Argentina'],
            'AU'=>['Australia','Sydney, Australia','Melbourne, Australia'],
            'CA'=>['Canada','Montréal, Canada','Toronto, Canada','Québec'],
            'US'=>['USA','United States of America','San Francisco, USA','New York, USA'],
            'NZ'=>['New Zealand','Aotearoa'],
            'SG'=>['Singapore','新加坡'],
            'GE'=>['Tbilisi','თბილისი'],
            'BD'=>['Bangladesh','Dhaka','বাংলাদেশ'],
            'PK'=>['Pakistan','Karachi','Islamabad'],
            'EG'=>['Egypt','مصر'],
        ];
    }

    public static function upstream():array
    {
        static $data=null;
        return $data??=json_decode(file_get_contents(dirname(__DIR__).'/config/geo/committers-top.json'),true,512,JSON_THROW_ON_ERROR);
    }

    /** Preserve non-Latin scripts while folding common Latin diacritics. */
    public static function normalize(string $value):string
    {
        $s=mb_strtolower(trim($value),'UTF-8');
        $s=strtr($s,[
            'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','ā'=>'a','ă'=>'a','ą'=>'a',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','ē'=>'e','ė'=>'e','ę'=>'e','ě'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ī'=>'i','ı'=>'i',
            'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o','ō'=>'o','ő'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ū'=>'u','ů'=>'u','ű'=>'u',
            'ç'=>'c','ć'=>'c','č'=>'c','ñ'=>'n','ń'=>'n','ý'=>'y','ÿ'=>'y','ł'=>'l',
            'ř'=>'r','š'=>'s','ś'=>'s','ş'=>'s','ž'=>'z','ź'=>'z','ż'=>'z','ğ'=>'g','đ'=>'d','ß'=>'ss',
        ]);
        $s=preg_replace('/(\\p{Latin})\\p{Mn}+/u','$1',$s)??$s;
        return preg_replace('/\\s+/u',' ',$s)??$s;
    }

    /** All upstream terms are search hints, not unconditional country labels. */
    public static function discoveryTerms():array
    {
        $terms=[];
        $up=self::upstream();
        $aliases=self::searchAliases();
        $localized=array_map([self::class,'names'],['pt','es','fr','de']);
        foreach(self::names() as $code=>$name){
            if(!preg_match('/^[A-Z]{2}$/D',(string)$code)||$code==='ZZ')continue;
            $list=[$name,...($up['countries'][$code]['include']??[]),...($aliases[$code]??[])];
            foreach($localized as $language)if(isset($language[$code]))$list[]=$language[$code];
            $unique=[];
            foreach($list as $term){
                $term=trim(str_replace('+',' ',$term));
                if($term==='')continue;
                $unique[mb_strtolower($term,'UTF-8')]=$term;
                $fold=self::normalize($term);
                if(preg_match('/^[a-z0-9 ,.-]+$/D',$fold))$unique[$fold]??=$fold;
            }
            // Search spelling variants independently, since accent folding by
            // GitHub is not a documented guarantee.
            $terms[$code]=array_values($unique);
        }
        foreach($up['cross_border_regions'] as $key=>$region){
            $terms['region:'.$key]=array_values(array_unique(array_map(static fn($v)=>trim(str_replace('+',' ',$v)),$region['include'])));
        }
        ksort($terms,SORT_STRING);
        return $terms;
    }

    public static function resolve(?string $location): string
    {
        if ($location===null||trim($location)==='')return 'ZZ';
        static $names=null,$ambiguous=null,$explicit=null,$exclusions=null;
        if($names===null){
            $names=[];$explicit=[];$exclusions=[];
            foreach(self::upstream()['countries'] as $code=>$preset)
                foreach($preset['exclude'] as $term)$exclusions[$code][]=self::normalize(trim(str_replace('+',' ',$term),', '));
            $add=static function(string $name,string $code,bool $strong=false)use(&$names,&$explicit):void{
                $key=self::normalize($name);
                if($key==='')return;
                $names[$key][$code]=true;
                if($strong)$explicit[$key][$code]=true;
            };
            foreach(['en','pt','es','fr','de'] as $locale)
                foreach(self::names($locale) as $code=>$name)
                    if(preg_match('/^[A-Z]{2}$/D',(string)$code)&&$code!=='ZZ')$add($name,$code,true);
            foreach([
                'brasil'=>'BR','brazil'=>'BR','united states of america'=>'US','usa'=>'US','u.s.a.'=>'US','u.s.'=>'US',
                'united kingdom'=>'GB','uk'=>'GB','u.k.'=>'GB','scotland'=>'GB','england'=>'GB','wales'=>'GB','northern ireland'=>'GB',
                'south korea'=>'KR','north korea'=>'KP','russia'=>'RU','taiwan'=>'TW','vietnam'=>'VN','viet nam'=>'VN',
                'czech republic'=>'CZ','turkey'=>'TR','turkiye'=>'TR','uae'=>'AE','the netherlands'=>'NL','ivory coast'=>'CI','ksa'=>'SA',
                'republic of korea'=>'KR','democratic republic of the congo'=>'CD','republic of the congo'=>'CG',
            ] as $name=>$code)$add($name,$code,true);
            foreach(self::discoveryTerms() as $code=>$list){
                if(strlen($code)!==2)continue;
                foreach($list as $name){
                    // Short free-text abbreviations and qualified phrases
                    // must not become unconditional city matches.
                    if(str_contains($name,',')||preg_match('/^[a-z0-9.]{1,3}$/D',self::normalize($name)))continue;
                    $add($name,$code);
                }
            }
            // Global names with known homonyms or ordinary-word meanings.
            // Upstream collisions are detected automatically as well.
            $ambiguous=array_fill_keys(array_map([self::class,'normalize'],[
                'Georgia','Jerusalem','Korea','Congo','Macedonia','Paris','London','Berlin','Birmingham','Manchester',
                'Cambridge','Newcastle','Portland','Hamilton','Victoria','Alexandria','Cairo','Brest','San Jose','San Juan',
                'Santa Cruz','Valencia','Cordoba','Merida','Nice','Tours','Split','Mobile','Orange','Reading','Home','Remote',
                'World','Earth','Unknown','Springfield','Washington','San Salvador','Kurdistan','Basque Country',
                'Amazonas','Distrito Federal','Santa Maria','Boa Vista','Palmas','Natal','Vitoria','Santiago','Lima','Porto',
            ]),true);
        }
        $s=self::normalize($location);
        // Country codes are recognized only in explicit positions; avoid
        // interpreting US/Brazilian state abbreviations as other countries.
        $parts=preg_split('~[,;/|()]+|\\s*[-\\x{2013}\\x{2014}]\\s+|\\s+[-\\x{2013}\\x{2014}]\\s*~u',$s)?:[];
        $strong=[];$weak=[];$components=[];
        foreach($parts as $part){
            $part=trim($part);$components[$part]=true;
            if(isset($ambiguous[$part]))continue;
            foreach($explicit[$part]??[] as $code=>$_)$strong[$code]=true;
            $matches=$names[$part]??[];
            if(count($matches)===1)foreach($matches as $code=>$_)$weak[$code]=true;
        }
        if(str_contains($s,',')&&$s!=='vitoria, es'){
            $tail=strtoupper(trim(substr($s,strrpos($s,',')+1)));
            if(in_array($tail,['BR','GB','US','FR','JP','AU','NZ','PT','GE'],true))$strong[$tail]=true;
            if(in_array($tail,['ES','NL'],true)){
                foreach(array_keys($components) as $part)if(isset($names[$part][$tail]))$strong[$tail]=true;
            }
        }
        // A Brazilian city/state pair disambiguates common city names,
        // without globally assigning the state abbreviation to Brazil.
        $brazilPairs=['natal, rn','boa vista, rr','vitoria, es','palmas, to','campo grande, ms','santa maria, rs','rio branco, ac','sao jose, sc','sao luis, ma','vila velha, es','serra, es','cariacica, es'];
        if(in_array($s,$brazilPairs,true))$strong['BR']=true;
        if($s==='br')$strong['BR']=true;
        foreach($weak as $code=>$_){
            if(isset($strong[$code]))continue;
            foreach($exclusions[$code]??[] as $exclude)if(isset($components[$exclude]))unset($weak[$code]);
        }
        $found=$strong+$weak;
        return count($found)===1?(string)array_key_first($found):'ZZ';
    }
}
