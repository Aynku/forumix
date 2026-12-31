<?php
/**
 * Laeuft als eigener Prozess (siehe tools/pruefungen/erster_beitrag.php).
 *
 *   php hilfe/erster_beitrag_lauf.php <pfad-zum-pruefstand>
 */
declare(strict_types=1);

$instanz = $argv[1] ?? '';
if ($instanz === '' || !is_file($instanz . '/bootstrap.php')) {
    fwrite(STDERR, "Kein Pruefstand unter '$instanz'.\n");
    exit(2);
}

define('FORUM_RUNNING', true);
require $instanz . '/bootstrap.php';

$pdo = DB::get();
$fehler = [];
$soll = function (bool $stimmt, string $was) use (&$fehler) { if (!$stimmt) $fehler[] = $was; };

// Die Migration muss sich wiederholen lassen und den Wert danach kennen.
foreach ([1, 2] as $_) {
    ob_start();
    require $instanz . '/install/migrations/migrate_v33.php';
    ob_end_clean();
}
$typ = (string) db_fetch("SHOW COLUMNS FROM notifications LIKE 'type'")['Type'];
$soll(substr_count($typ, "'pending'") === 1, 'Migration: pending fehlt oder steht doppelt');
$soll(str_contains($typ, "'mod_edit'") && str_contains($typ, "'reply'"), 'Migration: alte Werte verloren');

$vorher = get_setting('first_post_approval', '0');

$pdo->exec("INSERT INTO categories (title, position) VALUES ('Prueflauf Erster', 95)");
$cat = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO boards (cat_id, title, position) VALUES ($cat, 'Prueflauf Erster', 1)");
$brett = (int) $pdo->lastInsertId();
$ids = [];
foreach (['neu' => 0, 'alt' => 0, 'mod' => 1, 'brettmod' => 0] as $n => $istMod) {
    $pdo->exec("INSERT INTO users (username, password, email, is_mod)
                VALUES ('pruef_eb_$n', 'x', 'eb_$n@example.invalid', $istMod)");
    $ids[$n] = (int) $pdo->lastInsertId();
}
add_board_moderator($brett, $ids['brettmod'], $ids['mod']);
$user    = fn(string $n) => db_fetch('SELECT * FROM users WHERE user_id = ?', [$ids[$n]]);
$brettZ  = fn() => array_map('intval', db_fetch("SELECT thread_count, post_count, COALESCE(last_post_id, 0) AS l FROM boards WHERE board_id = $brett"));
$themaZ  = fn(int $t) => array_map('intval', db_fetch("SELECT is_approved, reply_count, COALESCE(last_post_id, 0) AS l FROM threads WHERE thread_id = $t"));
$zahl    = fn(string $n) => (int) $user($n)['post_count'];
$antwort = function (int $t, string $n, string $text, int $frei) use ($ids): int {
    return (int) db_execute('INSERT INTO posts (thread_id, user_id, content, is_approved) VALUES (?, ?, ?, ?)', [$t, $ids[$n], $text, $frei]);
};
$kein = ['ip' => '', 'abo' => false];

try {
    set_setting('first_post_approval', '0');
    $soll(!erster_beitrag_wartet($user('neu'), $brett), 'ausgeschaltet wartet trotzdem');

    set_setting('first_post_approval', '1');
    $soll(erster_beitrag_wartet($user('neu'), $brett), 'neues Mitglied wartet nicht');
    $soll(!erster_beitrag_wartet($user('mod'), $brett), 'Moderator wartet');
    $soll(!erster_beitrag_wartet($user('brettmod'), $brett), 'Forum-Moderator wartet im eigenen Forum');

    // Zwei Themen auf einmal: beide warten, die Warteschlange zaehlt zwei und nicht vier.
    $vorOffen = pending_approval_count();
    $a = thread_erstellen($brett, $ids['neu'], 'Eins', 'Hallo', $kein + ['freigegeben' => false]);
    $antwort($a['thread_id'], 'neu', 'Nachtrag', 0);
    $b = thread_erstellen($brett, $ids['neu'], 'Zwei', 'Hallo', $kein + ['freigegeben' => false]);
    $soll(erster_beitrag_wartet($user('neu'), $brett), 'wartender Beitrag macht zum alten Mitglied');
    $soll(pending_approval_count() - $vorOffen === 2, 'wartende Themen doppelt gezaehlt');
    $liste = array_filter(pending_threads(), fn($t) => (int) $t['thread_id'] === $a['thread_id']);
    $soll(count($liste) === 1, 'Thema steht mehrfach in der Warteschlange');

    // Benachrichtigung: beide Moderatoren einmal, auch bei zwei Themen.
    moderation_ueber_wartendes($brett, $a['thread_id'], $a['post_id'], $ids['neu']);
    moderation_ueber_wartendes($brett, $b['thread_id'], $b['post_id'], $ids['neu']);
    foreach (['mod' => 1, 'brettmod' => 1, 'alt' => 0, 'neu' => 0] as $n => $wieviel) {
        $soll(db_count("SELECT COUNT(*) FROM notifications WHERE type = 'pending' AND user_id = ?", [$ids[$n]]) === $wieviel,
              "Benachrichtigung $n");
    }

    // Ein wartendes Thema in den Papierkorb und zurueck: nichts zaehlt mit.
    thema_in_papierkorb($b['thread_id'], $ids['mod']);
    $soll($brettZ() === ['thread_count' => 0, 'post_count' => 0, 'l' => 0], 'Papierkorb zaehlt Wartendes ab');
    thema_zurueckholen($b['thread_id']);
    $soll($brettZ() === ['thread_count' => 0, 'post_count' => 0, 'l' => 0], 'Zurueckholen zaehlt Wartendes mit');
    $soll($zahl('neu') === 0, 'Papierkorb aendert die Beitragszahl');

    // Freigeben
    $soll(approve_thread($a['thread_id']), 'Freigabe scheitert');
    $soll($brettZ() === ['thread_count' => 1, 'post_count' => 1, 'l' => $a['post_id']], 'Forum nach Freigabe');
    $soll($themaZ($a['thread_id']) === ['is_approved' => 1, 'reply_count' => 0, 'l' => $a['post_id']], 'Thema nach Freigabe');
    $soll($zahl('neu') === 1, 'Beitragszahl nach Freigabe');
    $soll(!erster_beitrag_wartet($user('neu'), $brett), 'wartet nach der Freigabe weiter');
    $soll(erster_beitrag_wartet($user('neu'), $brett, $a['post_id']), 'einziger Beitrag nicht erkannt');
    $soll(!reject_thread($a['thread_id']), 'Ablehnen loescht ein freigegebenes Thema');

    // Adressen
    foreach ([
        ['Hallo', 'Hallo Welt', false],
        ['Hallo', 'Hallo https://werbung.example/x', true],
        ['Hallo', '[url=werbung.example]hier[/url]', true],
        ['Hallo', '[img]bild.example/a.png[/img]', true],
        ['Hallo', 'schau WWW.Werbung.example', true],
        ['Siehe https://a.example.', 'Siehe https://a.example und mehr', false],
        ['[url=https://a.example]x[/url]', '[url=https://b.example]x[/url]', true],
        ['Hallo', 'Hallo ' . FORUM_URL . '/thread.php?id=1', false],
    ] as [$alt, $neu, $erwartet]) {
        $soll(neue_adresse_im_text($alt, $neu) === $erwartet, "Adresse: $neu");
    }

    // Allein im Thema: das ganze Thema wartet wieder.
    $soll(beitrag_erneut_wartend($a['post_id']), 'erneutes Warten scheitert');
    $soll($themaZ($a['thread_id'])['is_approved'] === 0, 'Thema bleibt offen stehen');
    $soll($brettZ() === ['thread_count' => 0, 'post_count' => 0, 'l' => 0], 'Forum nach erneutem Warten');
    $soll($zahl('neu') === 0, 'Beitragszahl nach erneutem Warten');
    $soll(!beitrag_erneut_wartend($a['post_id']), 'zweimal zurueckgelegt');
    approve_thread($a['thread_id']);

    // Mit fremder Antwort: das Thema bleibt, nur der eine Beitrag wartet.
    $r = $antwort($a['thread_id'], 'alt', 'Willkommen', 0);
    $soll(approve_post($r), 'Antwort freigeben');
    $soll($themaZ($a['thread_id']) === ['is_approved' => 1, 'reply_count' => 1, 'l' => $r], 'Thema mit Antwort');
    beitrag_erneut_wartend($a['post_id']);
    $soll($themaZ($a['thread_id']) === ['is_approved' => 1, 'reply_count' => 1, 'l' => $r], 'Antwort anderer verschwindet mit');
    $soll($brettZ() === ['thread_count' => 1, 'post_count' => 1, 'l' => $r], 'Forum mit verborgenem ersten Beitrag');
    foreach ([pending_posts(), pending_posts_filtered([$brett])] as $w) {
        $soll(in_array($a['post_id'], array_map('intval', array_column($w, 'post_id')), true), 'erster Beitrag fehlt in der Warteschlange');
    }
    approve_post($a['post_id']);
    $soll($themaZ($a['thread_id']) === ['is_approved' => 1, 'reply_count' => 1, 'l' => $r], 'alter Beitrag gilt als neuester');
    $soll($brettZ() === ['thread_count' => 1, 'post_count' => 2, 'l' => $r], 'Forum nach zweiter Freigabe');

    // Geloeschte Werbung macht aus einem neuen Konto kein altes.
    thema_in_papierkorb($a['thread_id'], $ids['mod']);
    $soll(erster_beitrag_wartet($user('neu'), $brett), 'nach dem Loeschen gilt das Konto als alt');

    $soll(reject_thread($b['thread_id']), 'Ablehnen scheitert');
} finally {
    set_setting('first_post_approval', $vorher);
    $u = implode(',', $ids);
    $pdo->exec("DELETE FROM notifications WHERE user_id IN ($u) OR from_user_id IN ($u)");
    $pdo->exec("DELETE p FROM posts p JOIN threads t ON t.thread_id = p.thread_id WHERE t.board_id = $brett");
    $pdo->exec("DELETE FROM threads WHERE board_id = $brett");
    $pdo->exec("DELETE FROM board_moderators WHERE board_id = $brett");
    $pdo->exec("DELETE FROM user_achievements WHERE user_id IN ($u)");
    $pdo->exec("DELETE FROM users WHERE user_id IN ($u)");
    $pdo->exec("DELETE FROM boards WHERE board_id = $brett");
    $pdo->exec("DELETE FROM categories WHERE cat_id = $cat");
}

if ($fehler) {
    fwrite(STDERR, implode(', ', $fehler) . "\n");
    exit(1);
}
echo "ok\n";
