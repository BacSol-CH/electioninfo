<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /party — ehemalige Fraktionsseite (seit Parteien-Umstellung 6.9. stillgelegt).
 *  Bekannte Fraktionscodes -> 301 auf die Partei-Seite der zugehörigen
 *  Fraktionspartei (dauerhafte Verschiebung, M13-Kategorie); unbekannte Codes
 *  -> ECHTE 404 statt Soft-302 auf /parties (M11: kein Soft-Redirect, der
 *  Google als "weiche 404" zählt und die URL nie fallen lässt). */
$fac = in_array(gget('f'), ['V', 'S', 'M-E', 'RL', 'G', 'GL'], true) ? gget('f') : '';
if ($fac) {
    $row = q1("SELECT kurz FROM party WHERE fraktion=?", [$fac]);
    if ($row) { header('Location: ' . url('partei', ['abbr' => $row['kurz']]), true, 301); exit; }
}
ei_404(); // unbekanntes/fehlendes Kürzel: 404 + noindex (über ei_404) statt Redirect
