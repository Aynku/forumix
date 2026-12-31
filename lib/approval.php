<?php
// lib/approval.php – Freigabe-System
if (!defined('FORUM_RUNNING')) { http_response_code(403); die('Forbidden'); }

/**
 * Anzahl der Beiträge die auf Freigabe warten
 */
function pending_approval_count(): int {
    try {
        $threads = db_count('SELECT COUNT(*) FROM threads WHERE COALESCE(is_approved, 1) = 0' . sichtbar_sql());
        // Der erste Beitrag eines wartenden Themas steckt schon im Thema.
        $posts   = count(pending_posts());
        return $threads + $posts;
    } catch (Exception $e) { return 0; }
}

/**
 * Alle wartenden Threads mit User-/Board-Daten
 */
function pending_threads(): array {
    try {
        return db_fetchAll('
            SELECT t.thread_id, t.title, t.created_at, t.board_id,
                   u.user_id, u.username, u.avatar,
                   b.title AS board_title,
                   p.post_id, p.content
            FROM threads t
            JOIN users u ON u.user_id = t.user_id
            JOIN boards b ON b.board_id = t.board_id
            LEFT JOIN posts p ON p.post_id = (SELECT MIN(p2.post_id) FROM posts p2 WHERE p2.thread_id = t.thread_id)
            WHERE COALESCE(t.is_approved, 1) = 0' . sichtbar_sql('t') . '
            ORDER BY t.created_at ASC
        ');
    } catch (Exception $e) { return []; }
}

/**
 * Alle wartenden Posts in sichtbaren Themen. Auch der erste Beitrag kann
 * dabei sein: wenn er nach einer Änderung neu wartet, das Thema aber schon
 * Antworten von anderen hat.
 */
function pending_posts(): array {
    try {
        return db_fetchAll('
            SELECT p.post_id, p.content, p.created_at, p.thread_id,
                   t.title AS thread_title, t.board_id,
                   u.user_id, u.username, u.avatar,
                   b.title AS board_title
            FROM posts p
            JOIN threads t ON t.thread_id = p.thread_id
            JOIN boards b ON b.board_id = t.board_id
            JOIN users u ON u.user_id = p.user_id
            WHERE COALESCE(p.is_approved, 1) = 0' . sichtbar_sql('p') . sichtbar_sql('t') . '
              AND COALESCE(t.is_approved, 1) = 1
            ORDER BY p.created_at ASC
        ');
    } catch (Exception $e) { return []; }
}

/**
 * Thread freigeben (samt erstem Post + Counter aktualisieren)
 */
function approve_thread(int $threadId): bool {
    try {
        $t = db_fetch('SELECT * FROM threads WHERE thread_id = ?', [$threadId]);
        if (!$t || !empty($t['is_approved'])) return false;

        $firstPost = db_fetch('SELECT post_id, content FROM posts WHERE thread_id = ? ORDER BY post_id ASC LIMIT 1', [$threadId]);

        DB::get()->beginTransaction();
        db_execute('UPDATE threads SET is_approved = 1 WHERE thread_id = ?', [$threadId]);
        if ($firstPost) {
            db_execute('UPDATE posts SET is_approved = 1 WHERE post_id = ?', [$firstPost['post_id']]);
        }

        thema_zaehler_neu($threadId);
        board_zaehler_neu((int) $t['board_id']);
        db_execute('UPDATE users SET post_count = post_count + 1 WHERE user_id = ?', [$t['user_id']]);

        DB::get()->commit();

        // Mentions + Achievements nachträglich
        if ($firstPost) {
            try { process_mentions($firstPost['content'], $threadId, (int) $firstPost['post_id'], (int) $t['user_id']); } catch (Exception $e) {}
        }
        try { update_user_rank((int) $t['user_id']); } catch (Exception $e) {}
        try { check_achievements((int) $t['user_id']); } catch (Exception $e) {}

        // Autor benachrichtigen
        try {
            create_notification((int) $t['user_id'], 'approved', [
                'thread_id' => $threadId,
                'type'      => 'thread',
            ]);
        } catch (Exception $e) {}

        return true;
    } catch (Exception $e) {
        if (DB::get()->inTransaction()) DB::get()->rollBack();
        return false;
    }
}

/**
 * Einzelnen Post freigeben (Antwort)
 */
function approve_post(int $postId): bool {
    try {
        $p = db_fetch('SELECT p.*, t.board_id FROM posts p JOIN threads t ON t.thread_id = p.thread_id WHERE p.post_id = ?', [$postId]);
        if (!$p || !empty($p['is_approved'])) return false;

        DB::get()->beginTransaction();
        db_execute('UPDATE posts SET is_approved = 1 WHERE post_id = ?', [$postId]);
        // Nachzaehlen statt hochzaehlen: ein erneut wartender Beitrag ist nicht
        // der neueste im Thema, sobald danach jemand geantwortet hat.
        thema_zaehler_neu((int) $p['thread_id']);
        board_zaehler_neu((int) $p['board_id']);
        db_execute('UPDATE users SET post_count = post_count + 1 WHERE user_id = ?', [$p['user_id']]);
        DB::get()->commit();

        // Mentions + Subscriber benachrichtigen
        try { process_mentions($p['content'], (int) $p['thread_id'], $postId, (int) $p['user_id']); } catch (Exception $e) {}
        // Wartet ein Beitrag nach einer Aenderung zum zweiten Mal, haben die
        // Abonnenten ihre Nachricht samt Mail schon bekommen.
        try {
            if (db_count("SELECT COUNT(*) FROM notifications WHERE post_id = ? AND type = 'reply'", [$postId]) === 0) {
                notify_thread_subscribers((int) $p['thread_id'], $postId, (int) $p['user_id']);
            }
        } catch (Exception $e) {}
        try { update_user_rank((int) $p['user_id']); } catch (Exception $e) {}
        try { check_achievements((int) $p['user_id']); } catch (Exception $e) {}

        // Autor benachrichtigen
        try {
            create_notification((int) $p['user_id'], 'approved', [
                'thread_id' => (int) $p['thread_id'],
                'post_id'   => $postId,
                'type'      => 'post',
            ]);
        } catch (Exception $e) {}

        return true;
    } catch (Exception $e) {
        if (DB::get()->inTransaction()) DB::get()->rollBack();
        return false;
    }
}

/**
 * Beitrag ablehnen (löschen + Notification)
 */
function reject_post(int $postId, string $reason = ''): bool {
    try {
        $p = db_fetch('SELECT * FROM posts WHERE post_id = ?', [$postId]);
        // Ablehnen loescht endgueltig. Hat ein anderer Moderator den Beitrag
        // inzwischen freigegeben, darf ein alter Klick ihn nicht mitnehmen.
        if (!$p || (int) ($p['is_approved'] ?? 1) === 1) return false;

        // Autor benachrichtigen vor dem Löschen
        try {
            create_notification((int) $p['user_id'], 'rejected', [
                'thread_id' => (int) $p['thread_id'],
                'reason'    => $reason,
                'type'      => 'post',
            ]);
        } catch (Exception $e) {}

        delete_attachments_for_posts([$postId]);
        db_execute('DELETE FROM posts WHERE post_id = ?', [$postId]);
        return true;
    } catch (Exception $e) { return false; }
}

function reject_thread(int $threadId, string $reason = ''): bool {
    try {
        $t = db_fetch('SELECT * FROM threads WHERE thread_id = ?', [$threadId]);
        if (!$t || (int) ($t['is_approved'] ?? 1) === 1) return false;

        try {
            create_notification((int) $t['user_id'], 'rejected', [
                'thread_id' => $threadId,
                'reason'    => $reason,
                'type'      => 'thread',
            ]);
        } catch (Exception $e) {}

        // Erst zugehörige Posts löschen, dann den Thread
        delete_attachments_for_thread($threadId);
        db_execute('DELETE FROM posts WHERE thread_id = ?', [$threadId]);
        db_execute('DELETE FROM threads WHERE thread_id = ?', [$threadId]);
        return true;
    } catch (Exception $e) { return false; }
}

// ═══════════════════════════════════════════════════════════════════════
// ERSTER BEITRAG NEUER MITGLIEDER (v1.12.0)
// Werbekonten melden sich an, bestaetigen ihre Mail und schreiben sofort.
// Wer noch keinen freigegebenen Beitrag hat, wartet deshalb in jedem Forum,
// unabhaengig von der Freigabe des einzelnen Forums.
// ═══════════════════════════════════════════════════════════════════════

/** Wartet ein Beitrag dieses Mitglieds, weil es noch neu ist? */
function erster_beitrag_wartet(array $user, int $boardId, int $ohnePost = 0): bool
{
    if ((string) get_setting('first_post_approval', '0') !== '1') return false;
    if (is_mod_for_board((int) $user['user_id'], $boardId) || !empty($user['is_owner'])) return false;

    // Gezaehlt wird, was freigegeben UND noch da ist. Geloeschte Werbung macht
    // aus einem neuen Konto kein altes.
    return db_count('SELECT COUNT(*) FROM posts
                      WHERE user_id = ? AND post_id <> ? AND COALESCE(is_approved, 1) = 1' . sichtbar_sql(),
                    [(int) $user['user_id'], $ohnePost]) === 0;
}

/** Adressen in einem Beitrag, ohne die des eigenen Forums. */
function beitrag_adressen(string $text): array
{
    preg_match_all('~(?:https?://|www\.)[^\s\[\]"\'<>]+~iu', $text, $frei);
    preg_match_all('~\[(?:url|img)(?:=([^\]]+)\]|\]([^\[]+))~iu', $text, $marken);

    $alle = array_merge($frei[0], array_filter($marken[1]), array_filter($marken[2]));
    $alle = array_map(fn($a) => rtrim(mb_strtolower(trim($a, " \t\r\n\"'")), '.,;:!?)'), $alle);

    $eigen = mb_strtolower(rtrim(FORUM_URL, '/'));
    return array_values(array_unique(array_filter($alle,
        fn($a) => $a !== '' && $a !== $eigen && !str_starts_with($a, $eigen . '/'))));
}

/** Steht im neuen Text eine Adresse, die im alten nicht stand? */
function neue_adresse_im_text(string $alt, string $neu): bool
{
    return array_diff(beitrag_adressen($neu), beitrag_adressen($alt)) !== [];
}

/**
 * Freigegebenen Beitrag zurueck in die Warteschlange legen.
 *
 * Steht im Thema sonst nichts Sichtbares, wartet das ganze Thema. Haben andere
 * schon geantwortet, bleibt es stehen und nur der eine Beitrag verschwindet.
 */
function beitrag_erneut_wartend(int $postId): bool
{
    $p = db_fetch('SELECT p.post_id, p.thread_id, p.user_id, p.is_approved, t.board_id
                     FROM posts p JOIN threads t ON t.thread_id = p.thread_id
                    WHERE p.post_id = ?', [$postId]);
    if (!$p || (int) $p['is_approved'] === 0) return false;

    $uebrige = db_count('SELECT COUNT(*) FROM posts
                          WHERE thread_id = ? AND post_id <> ? AND COALESCE(is_approved, 1) = 1' . sichtbar_sql(),
                        [$p['thread_id'], $postId]);

    DB::get()->beginTransaction();
    try {
        db_execute('UPDATE posts SET is_approved = 0 WHERE post_id = ?', [$postId]);
        if ($uebrige === 0) {
            db_execute('UPDATE threads SET is_approved = 0 WHERE thread_id = ?', [$p['thread_id']]);
        }
        db_execute('UPDATE users SET post_count = GREATEST(CAST(post_count AS SIGNED) - 1, 0) WHERE user_id = ?',
                   [$p['user_id']]);
        thema_zaehler_neu((int) $p['thread_id']);
        board_zaehler_neu((int) $p['board_id']);
        DB::get()->commit();
    } catch (Throwable $e) {
        if (DB::get()->inTransaction()) DB::get()->rollBack();
        throw $e;
    }
    return true;
}

/**
 * Sagt der Moderation, dass etwas wartet.
 *
 * Je Verfasser hoechstens eine ungelesene Nachricht: ein Werbekonto, das
 * zwanzigmal schreibt, soll nicht zwanzigmal klingeln.
 */
function moderation_ueber_wartendes(int $boardId, int $threadId, int $postId, int $userId): void
{
    try {
        $mods = db_fetchAll(
            'SELECT u.user_id FROM users u
              WHERE u.is_banned = 0 AND u.user_id <> ?
                AND (u.is_mod = 1 OR u.is_admin = 1 OR COALESCE(u.is_owner, 0) = 1
                     OR EXISTS (SELECT 1 FROM board_moderators bm
                                 WHERE bm.user_id = u.user_id AND bm.board_id = ?))
                AND NOT EXISTS (SELECT 1 FROM notifications n
                                 WHERE n.user_id = u.user_id AND n.type = \'pending\'
                                   AND n.from_user_id = ? AND n.is_read = 0)',
            [$userId, $boardId, $userId]);
        foreach ($mods as $m) {
            create_notification((int) $m['user_id'], 'pending', [
                'from_user_id' => $userId, 'thread_id' => $threadId, 'post_id' => $postId,
            ]);
        }
    } catch (Exception $e) {
        error_log('moderation_ueber_wartendes: ' . $e->getMessage());
    }
}

// ═══════════════════════════════════════════════════════════════════════
// USER-APPROVAL (v0.18.24) – Admin-Freigabe für Registrierungen
// Getrennt vom Post/Thread-Approval-System oben
// ═══════════════════════════════════════════════════════════════════════

/**
 * Ist die Admin-Approval-Pflicht für Neuregistrierungen aktiv?
 */
function user_approval_required(): bool {
    try {
        return (string) get_setting('registration_approval_required') === '1';
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Anzahl Benutzer die auf Freigabe warten
 */
function pending_user_approvals_count(): int {
    try {
        return (int) db_count(
            'SELECT COUNT(*) FROM users WHERE COALESCE(is_approved, 1) = 0 AND COALESCE(is_deleted, 0) = 0'
        );
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Liste der Benutzer die auf Freigabe warten
 */
function pending_user_approvals(): array {
    try {
        return db_fetchAll(
            'SELECT user_id, username, email, registered_at, registration_ip, email_verified
             FROM users
             WHERE COALESCE(is_approved, 1) = 0 AND COALESCE(is_deleted, 0) = 0
             ORDER BY registered_at ASC'
        );
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Einen User freigeben (is_approved = 1) und Bestätigungs-Mail senden.
 */
function approve_user(int $userId, int $adminId): bool {
    try {
        $user = db_fetch('SELECT * FROM users WHERE user_id = ?', [$userId]);
        if (!$user) return false;
        if ((int) ($user['is_approved'] ?? 1) === 1) return true;  // bereits freigegeben

        db_execute(
            'UPDATE users SET is_approved = 1, approval_note = NULL WHERE user_id = ?',
            [$userId]
        );

        // Mod-Log
        try {
            db_execute(
                'INSERT INTO mod_log (mod_id, action, target_type, target_id, reason)
                 VALUES (?, ?, ?, ?, ?)',
                [$adminId, 'approve_user', 'user', $userId, t('sys_registrierung_freigegeben')]
            );
        } catch (Exception $e) {}

        // User benachrichtigen
        send_user_approved_email($user);

        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Einen User ablehnen: zuerst E-Mail mit Begründung, dann Account löschen.
 */
function reject_user(int $userId, int $adminId, string $reason): bool {
    try {
        $user = db_fetch('SELECT * FROM users WHERE user_id = ?', [$userId]);
        if (!$user) return false;
        if ((int) ($user['is_approved'] ?? 1) === 1) return false;  // schon freigegeben – kein Reject mehr
        if (!empty($user['is_owner']) || !empty($user['is_admin'])) return false; // Schutz

        // Erst Mail senden (User hat sonst nie eine Chance es zu erfahren)
        send_user_rejected_email($user, $reason);

        // Mod-Log
        try {
            db_execute(
                'INSERT INTO mod_log (mod_id, action, target_type, target_id, reason)
                 VALUES (?, ?, ?, ?, ?)',
                [$adminId, 'reject_user', 'user', $userId, 'Abgelehnt: ' . mb_substr($reason, 0, 200)]
            );
        } catch (Exception $e) {}

        // Account vollständig löschen (Username/E-Mail werden wieder frei)
        try { db_execute('DELETE FROM email_verifications WHERE user_id = ?', [$userId]); } catch (Exception $e) {}
        try { db_execute('DELETE FROM user_ip_log WHERE user_id = ?', [$userId]); } catch (Exception $e) {}
        db_execute('DELETE FROM users WHERE user_id = ?', [$userId]);

        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Sendet allen Admins eine Mail über eine neue Registrierung
 */
function send_admin_new_registration_email(array $newUser): void {
    if (!function_exists('send_email')) return;
    try {
        $admins = db_fetchAll(
            "SELECT email, username FROM users
             WHERE (is_admin = 1 OR is_owner = 1)
               AND is_banned = 0 AND COALESCE(is_deleted, 0) = 0
               AND email IS NOT NULL AND email <> ''"
        );
    } catch (Exception $e) {
        return;
    }
    if (empty($admins)) return;

    $forum    = forum_name();
    $url      = FORUM_URL . '/admin/?action=approvals_users';
    $username = $newUser['username'] ?? '?';
    $email    = $newUser['email'] ?? '?';
    $ip       = $newUser['registration_ip'] ?? '?';
    $when     = date('d.m.Y H:i', strtotime($newUser['registered_at'] ?? 'now'));

    $body = email_template('🆕 Neue Registrierung wartet auf Freigabe',
        '<p>Hallo Admin-Team,</p>'
      . '<p>Ein neuer Account hat sich registriert und wartet auf deine Freigabe:</p>'
      . '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse;margin:14px 0">'
      . '<tr><td style="color:#888;padding-right:20px">Benutzername:</td><td><strong>' . e($username) . '</strong></td></tr>'
      . '<tr><td style="color:#888;padding-right:20px">E-Mail:</td><td>' . e($email) . '</td></tr>'
      . '<tr><td style="color:#888;padding-right:20px">IP-Adresse:</td><td>' . e($ip) . '</td></tr>'
      . '<tr><td style="color:#888;padding-right:20px">Registriert:</td><td>' . e($when) . '</td></tr>'
      . '</table>'
      . '<p><a href="' . e($url) . '" style="display:inline-block;background:#1a1a1a;color:#fff;padding:10px 20px;text-decoration:none;border-radius:6px">'
      . '→ Zur Freigabe-Übersicht</a></p>'
    );

    foreach ($admins as $admin) {
        @send_email($admin['email'], "[{$forum}] Neue Registrierung: {$username}", $body);
    }
}

/**
 * Sendet dem User die "Konto freigeschaltet"-Mail
 */
function send_user_approved_email(array $user): void {
    if (!function_exists('send_email')) return;
    if (empty($user['email'])) return;

    $forum = forum_name();
    $url   = FORUM_URL . '/login.php';

    $body = email_template('✅ Dein Konto wurde freigeschaltet',
        '<p>Hallo <strong>' . e($user['username']) . '</strong>,</p>'
      . '<p>Dein Account auf <strong>' . e($forum) . '</strong> wurde gerade '
      . 'vom Admin-Team freigeschaltet. Du kannst dich jetzt einloggen!</p>'
      . '<p><a href="' . e($url) . '" style="display:inline-block;background:#1a1a1a;color:#fff;padding:10px 20px;text-decoration:none;border-radius:6px">'
      . '→ Jetzt einloggen</a></p>'
      . '<p>Willkommen in der Community! 🎉</p>'
    );

    @send_email($user['email'], "[{$forum}] Konto freigeschaltet", $body);
}

/**
 * Sendet dem abgelehnten User die Begründungs-Mail
 */
function send_user_rejected_email(array $user, string $reason): void {
    if (!function_exists('send_email')) return;
    if (empty($user['email'])) return;

    $forum = forum_name();

    $body = email_template('❌ Deine Registrierung wurde abgelehnt',
        '<p>Hallo <strong>' . e($user['username']) . '</strong>,</p>'
      . '<p>Leider wurde deine Registrierung auf <strong>' . e($forum) . '</strong> '
      . 'vom Admin-Team abgelehnt.</p>'
      . '<p><strong>Begründung:</strong></p>'
      . '<div style="background:#f5f5f5;padding:14px;border-left:3px solid #888;margin:10px 0;color:#444">'
      . nl2br(e($reason))
      . '</div>'
      . '<p style="font-size:12px;color:#888;margin-top:20px">'
      . 'Falls du Fragen dazu hast, kontaktiere bitte das Forum-Team.</p>'
    );

    @send_email($user['email'], "[{$forum}] Registrierung abgelehnt", $body);
}
