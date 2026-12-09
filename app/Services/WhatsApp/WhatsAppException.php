<?php

namespace App\Services\WhatsApp;

use RuntimeException;

/** Eroare raportată de Meta, cu codul ei (ex. 131026 = numărul nu poate primi mesaje WhatsApp). */
class WhatsAppException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode)
    {
        parent::__construct($message);
    }

    /** Explicație în română (și ce e de făcut) pentru codurile frecvente. */
    public static function explain(string $code): ?string
    {
        return match ($code) {
            '131026' => __('Numărul nu poate primi mesaje WhatsApp (nu are WhatsApp sau aplicație veche).'),
            '131050' => __('Persoana a oprit mesajele de marketing de la voi pe WhatsApp.'),
            '131049' => __('Meta nu a livrat mesajul de marketing (limită per persoană). Se poate reîncerca peste cel puțin 24 de ore.'),
            '131047' => __('Au trecut peste 24 de ore de la ultimul mesaj al clientului: răspunsul liber nu mai e permis, folosiți un șablon.'),
            '131063' => __('Marketingul este dezactivat pe Cloud API pentru acest cont: activați „Marketing Messages API” în setări.'),
            '132001' => __('Șablonul nu există în limba cerută sau nu este aprobat.'),
            '132000' => __('Numărul de parametri nu corespunde șablonului.'),
            '190' => __('Token-ul de acces a expirat sau nu este valid.'),
            '100' => __('Parametru greșit (verificați Phone Number ID / WABA ID).'),
            '131056' => __('Prea multe mesaje către același număr într-un timp scurt.'),
            '130429' => __('Limita de trimitere a Meta a fost atinsă; se reîncearcă automat.'),
            default => null,
        };
    }
}
