<?php
/**
 * v1.12.0 – Erster Beitrag neuer Mitglieder wartet auf Freigabe
 *
 * Die Moderation bekommt eine Benachrichtigung, sobald etwas wartet. Dafuer
 * braucht `notifications.type` einen weiteren Wert.
 *
 * VORGABE: aus. Ein Forum prueft erst dann mehr als bisher, wenn der Betreiber
 * den Haken unter Registrierung setzt.
 */
if (!defined('FORUM_RUNNING')) { http_response_code(403); die('Forbidden'); }

$zeile = function (string $text) { echo '<div class="req-row">' . htmlspecialchars($text) . '</div>'; };

$spalte = db_fetch("SHOW COLUMNS FROM notifications LIKE 'type'");
$typ    = (string) ($spalte['Type'] ?? '');

if (str_contains($typ, "'pending'")) {
    $zeile('notifications.type kannte pending schon.');
} else {
    // Die vorhandenen Werte uebernehmen, statt sie hier zu wiederholen: fehlte
    // einer in der Liste, gingen seine Benachrichtigungen verloren.
    if (!preg_match('/^enum\((.+)\)$/i', $typ, $m)) {
        throw new RuntimeException('notifications.type hat einen unerwarteten Typ: ' . $typ);
    }
    db_execute("ALTER TABLE notifications MODIFY COLUMN `type` ENUM({$m[1]},'pending') NOT NULL");
    $zeile('notifications.type um pending ergaenzt.');
}

db_execute("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('first_post_approval', '0')");
$zeile('Einstellung first_post_approval steht bereit (Vorgabe: aus).');
