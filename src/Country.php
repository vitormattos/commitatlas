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

    public static function resolve(?string $location): string
    {
        if ($location === null || trim($location) === '') {
            return 'ZZ';
        }
        static $names = null;
        if ($names === null) {
            $names = [];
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
            foreach ($names[$part] ?? [] as $iso) {
                $found[$iso] = true;
            }
        }
        // Country codes are accepted only in an explicit trailing comma component.
        if (str_contains($s, ',')) {
            $tail = strtoupper(trim(substr($s, strrpos($s, ',') + 1)));
            if (in_array($tail, ['BR','GB','US','DE','FR','JP','AU','NZ','PT','ES','IT','NL','IN'], true)) {
                $found[$tail] = true;
            }
        }
        return count($found) === 1 ? (string) array_key_first($found) : 'ZZ';
    }
}
