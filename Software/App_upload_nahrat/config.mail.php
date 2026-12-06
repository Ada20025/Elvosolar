<?php
/**
 * config.mail.php — odosielanie e-mailov cez WebSupport.
 *
 * Funguje aj bez vyplnenia — appka potom posiela cez mail() hostingu
 * s odosielateľom app@elvosolar.sk.
 *
 * Ak chceš SMTP, doplň údaje z panela WebSupport:
 *   Emaily → Prihlasovacie údaje
 *
 * mail_from MUSÍ byť existujúca schránka na doméne — WebSupport ticho
 * zahodí správu s vymyslenou adresou (napr. no-reply@).
 */
return [
    'mail_from'       => 'app@elvosolar.sk',
    'smtp_host'       => 'mail.elvosolar.sk',
    'smtp_port'       => 587,
    'smtp_encryption' => 'tls',                    // 'ssl' pre 465, 'tls' pre 587
    'smtp_user'       => 'app@elvosolar.sk',                       // voliteľné: celá e-mailová adresa schránky
    'smtp_pass'       => 's2F/*!q^lh{pj.bIzfnN',                       // voliteľné: heslo schránky
];
