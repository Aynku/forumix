<?php
/**
 * Erster Beitrag neuer Mitglieder wartet auf Freigabe (1.12.0).
 *
 * Laeuft als eigener Prozess gegen den Pruefstand, wie thema_anlegen.php.
 */

if (!defined('FORUM_PRUEFLAUF')) { http_response_code(403); die('Forbidden'); }

$wurzel  = dirname(__DIR__, 2);
$instanz = defined('PRUEFSTAND') ? PRUEFSTAND : '';
if (!is_file($instanz . '/config.php')) {
    return ['Erster Beitrag (uebersprungen, kein Pruefstand)' => fn() => null];
}

return [
    'Erster Beitrag wartet, Zaehler bleiben richtig, Link nachtragen wartet erneut' => function () use ($wurzel, $instanz) {
        $abgleich = sprintf(
            'rsync -a --exclude config.php --exclude .git --exclude "cache/*" --exclude "uploads/*" %s/ %s/ 2>&1',
            escapeshellarg($wurzel), escapeshellarg($instanz)
        );
        exec($abgleich, $aus, $rc);
        if ($rc !== 0) throw new RuntimeException('Pruefstand nicht abgleichbar: ' . implode(' ', $aus));

        $lauf = sprintf('%s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/hilfe/erster_beitrag_lauf.php'),
            escapeshellarg($instanz));
        exec($lauf, $zeilen, $rc);
        if ($rc !== 0) throw new RuntimeException(implode(' ', $zeilen));
    },
];
