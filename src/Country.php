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
            'BR'=>['Brasil','Rio de Janeiro','São Paulo','Belo Horizonte','Brasília','Curitiba','Porto Alegre','Recife','Florianópolis','Minas Gerais','Rio Grande do Sul','Santa Catarina'],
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

    public static function resolve(?string $location): string
    {
        if ($location === null || trim($location) === '') {
            return 'ZZ';
        }
        static $names = null;
        if ($names === null) {
            $names = [];
            foreach(self::searchAliases() as $iso=>$aliases){
                foreach($aliases as $alias){
                    if(str_contains($alias,','))continue;
                    $key=mb_strtolower($alias);
                    // Never overwrite a conflicting country name or alias.
                    $names[$key]=array_values(array_unique(array_merge($names[$key]??[],[$iso])));
                }
            }
            foreach (['en', 'pt', 'es', 'fr', 'de'] as $locale) {
                foreach (self::names($locale) as $iso => $name) {
                    if ($iso !== 'ZZ') {
                        $names[mb_strtolower($name)][] = $iso;
                    }
                }
            }
            foreach ([
                'brasil'=>'BR','brazil'=>'BR','rio de janeiro'=>'BR','são paulo'=>'BR','sao paulo'=>'BR',
                'united states of america'=>'US','usa'=>'US','u.s.a.'=>'US','u.s.'=>'US',
                'united kingdom'=>'GB','uk'=>'GB','u.k.'=>'GB','scotland'=>'GB','england'=>'GB','wales'=>'GB',
                'south korea'=>'KR','north korea'=>'KP','russia'=>'RU','taiwan'=>'TW','vietnam'=>'VN',
                'czech republic'=>'CZ','turkey'=>'TR','uae'=>'AE','the netherlands'=>'NL',
            ] as $name => $iso) {
                $names[$name] = [$iso];
            }
        }
        $s = mb_strtolower(trim($location));
        // Require an exact component, not an arbitrary substring. Conflicting declarations remain unknown.
        $found = [];
        foreach (preg_split('~[,;/|()]+|\s+[-\x{2013}\x{2014}]\s+~u', $s) ?: [] as $part) {
            $part = trim($part);
            // Georgia alone can refer to the US state; do not decide from
            // that ambiguous component without an independent country hint.
            if($part==='georgia')continue;
            foreach ($names[$part] ?? [] as $iso) {
                $found[$iso] = true;
            }
        }
        // Country codes are accepted only in an explicit trailing comma component.
        if (str_contains($s, ',')) {
            $tail = strtoupper(trim(substr($s, strrpos($s, ',') + 1)));
            if (in_array($tail, ['BR','GB','US','FR','JP','AU','NZ','PT','ES','NL','GE'], true)) {
                $found[$tail] = true;
            }
        }
        return count($found) === 1 ? (string) array_key_first($found) : 'ZZ';
    }
}
