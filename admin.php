<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – MIT-Lizenz, siehe LICENSE – RevStand 20270102-v10.8 */
const ADMIN_VERSION = '20270102-v10.8';
require __DIR__ . '/lib.php';
if (!COOKIES_OK) need_cookies();
$p = (string)($_GET['p'] ?? 'events');
if ($p === 'logout') { session_destroy(); go('admin.php'); }

// ---- Passwort vergessen / zurücksetzen (ohne Login) -------------------------
function pw_user_by_token(string $t): ?array {
    if (!preg_match('/^[0-9a-f]{64}$/', $t)) return null;
    return q("SELECT u.* FROM reg_pwreset r JOIN reg_users u ON u.id=r.user_id WHERE r.token=? AND r.expires>?", [hash('sha256', $t), time()])->fetch() ?: null;
}
if (!uid() && in_array($p, ['forgot', 'reset'], true)) {
    db()->exec("CREATE TABLE IF NOT EXISTS reg_pwreset (token CHAR(64) PRIMARY KEY, user_id INT NOT NULL, expires INT NOT NULL, KEY u (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    q("DELETE FROM reg_pwreset WHERE expires < ?", [time()]);
    $tok = (string)($_POST['t'] ?? $_GET['t'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        post_guard();
        if ($p === 'forgot') {
            if (!rate_limit('pwforgot', 5, 3600)) { flash(t('Zu viele Anfragen – bitte später erneut versuchen.'), 'err'); go('admin.php?p=forgot'); }
            $ident = trim((string)($_POST['u'] ?? ''));
            if ($ident !== '') {
                $base = (!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname((string)$_SERVER['SCRIPT_NAME']), '/');
                foreach (q("SELECT * FROM reg_users WHERE username=? OR (email<>'' AND lower(email)=lower(?)) LIMIT 3", [$ident, $ident])->fetchAll() as $u) {
                    if (!filter_var($u['email'], FILTER_VALIDATE_EMAIL)) continue;
                    $raw = bin2hex(random_bytes(32));
                    q("DELETE FROM reg_pwreset WHERE user_id=?", [$u['id']]);
                    q("INSERT INTO reg_pwreset (token,user_id,expires) VALUES (?,?,?)", [hash('sha256', $raw), $u['id'], time() + 3600]);
                    $body = t('Hallo %s,', $u['fullname'] !== '' ? $u['fullname'] : $u['username']) . "\n\n"
                          . t('für dein Konto „%s“ wurde ein neues Passwort angefordert. Dieser Link ist eine Stunde gültig:', $u['username']) . "\n\n"
                          . $base . '/admin.php?p=reset&t=' . $raw . "\n\n"
                          . t('Wenn du das nicht warst, ignoriere diese E-Mail – dein Passwort bleibt unverändert.');
                    $err = send_mail($u['email'], t('Passwort zurücksetzen'), $body);
                    if ($err !== null) error_log('[anmeldung] Passwort-Reset-Mail: ' . $err);
                }
            }
            flash(t('Falls ein passendes Konto mit hinterlegter E-Mail-Adresse existiert, wurde ein Link zum Zurücksetzen gesendet.'));
            go('admin.php');
        }
        // p === 'reset'
        $u = pw_user_by_token($tok);
        if (!$u) { flash(t('Der Link ist ungültig oder abgelaufen.'), 'err'); go('admin.php?p=forgot'); }
        $pw = (string)($_POST['p1'] ?? '');
        if (strlen($pw) < 6 || $pw !== (string)($_POST['p2'] ?? '')) {
            flash(t('Passwort muss mindestens 6 Zeichen haben und identisch wiederholt werden.'), 'err');
            go('admin.php?p=reset&t=' . rawurlencode($tok));
        }
        q("UPDATE reg_users SET pw=? WHERE id=?", [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
        q("DELETE FROM reg_pwreset WHERE user_id=?", [$u['id']]);
        flash(t('Passwort geändert. Bitte anmelden.'));
        go('admin.php');
    }
    page_head(t('Passwort vergessen'));
    if ($p === 'forgot') { ?>
    <h2><?= t('Passwort vergessen') ?></h2>
    <form method="post" class="stack"><?= tf() ?>
      <label><?= t('Benutzername oder E-Mail-Adresse') ?><input name="u" required autofocus autocomplete="username"></label>
      <button><?= t('Link zum Zurücksetzen senden') ?></button></form>
    <p><a href="admin.php"><?= t('Zurück zum Login') ?></a></p>
    <?php } elseif (!pw_user_by_token($tok)) { ?>
    <h2><?= t('Passwort zurücksetzen') ?></h2>
    <p class="msg err"><?= t('Der Link ist ungültig oder abgelaufen.') ?></p>
    <p><a href="admin.php?p=forgot"><?= t('Passwort vergessen') ?></a></p>
    <?php } else { ?>
    <h2><?= t('Passwort zurücksetzen') ?></h2>
    <form method="post" class="stack"><?= tf() ?><input type="hidden" name="t" value="<?= e($tok) ?>">
      <label><?= t('Neues Passwort (min. 6 Zeichen)') ?><input type="password" name="p1" minlength="6" required autofocus autocomplete="new-password"></label>
      <label><?= t('Passwort wiederholen') ?><input type="password" name="p2" minlength="6" required autocomplete="new-password"></label>
      <button class="go"><?= t('Speichern') ?></button></form>
    <?php }
    page_foot(); exit;
}
// ---- Login ----------------------------------------------------------------
if (!uid()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        post_guard();
        $u = q("SELECT * FROM reg_users WHERE username=?", [trim($_POST['u'] ?? '')])->fetch();
        if ($u && password_verify($_POST['p'] ?? '', $u['pw'])) { session_regenerate_id(true); $_SESSION['uid'] = (int)$u['id']; $_SESSION['un'] = $u['username']; $_SESSION['role'] = $u['role']; go('admin.php'); }
        sleep(1); flash(t('Benutzername oder Passwort falsch.'), 'err');
    }
    page_head('Login'); ?>
    <h2><?= t('Backend-Login') ?></h2>
    <form method="post" class="stack"><?= tf() ?>
      <label><?= t('Benutzername') ?><input name="u" required autofocus></label>
      <label><?= t('Passwort') ?><input name="p" type="password" required></label>
      <button><?= t('Anmelden') ?></button></form>
    <p><a href="admin.php?p=forgot"><?= t('Passwort vergessen?') ?></a></p>
    <?php page_foot(); exit;
}
if (role() === '') { session_destroy(); go('admin.php'); }
register_shutdown_function(function () {            // fatale PHP-Fehler für Administratoren sichtbar machen
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) && ($_SESSION['role'] ?? '') === 'admin')
        echo ('<div class="msg err"><strong>' . t('PHP-Fehler:') . '</strong> ') . htmlspecialchars($e['message']) . ' (' . htmlspecialchars(basename($e['file'])) . ':' . (int)$e['line'] . ')</div>';
});

// Organisationsleitung setzen: Administration, oder die Auswertung bei selbst angelegten Turnieren
function can_set_owner(array $ev): bool {
    return is_admin() || (role() === 'auswerter' && (int)($ev['created_by'] ?? $ev['owner_id']) === uid());
}
function get_event(int $id): array { return q("SELECT * FROM reg_events WHERE id=?", [$id])->fetch() ?: exit(t('Turnier nicht gefunden')); }
function statuses(int $eid): array {
    $st = [];
    foreach (q("SELECT id FROM reg_sessions WHERE event_id=?", [$eid]) as $s) { [$a, $b] = lists((int)$s['id']); foreach ($a as $r) $st[$r['id']] = 'Starter'; foreach ($b as $r) $st[$r['id']] = 'Warteliste'; }
    return $st;
}
// Protokoll: Filter und Zugriff (Administrator: alles; sonst nur die eigenen Turniere)
// Log: filter and access (administrator: everything; others only their own tournaments)
function log_scope(): array {
    $sqlE = "SELECT id,title FROM reg_events";
    if (role() === 'orga') $evs = q("$sqlE WHERE owner_id=? ORDER BY id DESC", [uid()])->fetchAll();
    elseif (role() === 'turnierorga') $evs = q("$sqlE WHERE id IN (SELECT event_id FROM reg_event_orga WHERE user_id=?) ORDER BY id DESC", [uid()])->fetchAll();
    elseif (role() === 'auswerter') $evs = q("$sqlE WHERE owner_id=? OR id IN (SELECT event_id FROM reg_event_scorers WHERE user_id=?) ORDER BY id DESC", [uid(), uid()])->fetchAll();
    elseif (role() === 'kassier') $evs = q("$sqlE WHERE id IN (SELECT event_id FROM reg_event_users WHERE user_id=?) ORDER BY id DESC", [uid()])->fetchAll();
    else $evs = q("$sqlE ORDER BY id DESC")->fetchAll();
    $ids = array_map('intval', array_column($evs, 'id'));
    $fe = (int)($_GET['id'] ?? 0); if ($fe && !in_array($fe, $ids, true)) deny();
    $fa = (string)($_GET['act'] ?? ''); if (!isset(LOG_ACTIONS[$fa])) $fa = '';
    $fq = trim((string)($_GET['q'] ?? ''));
    $w = []; $par = [];
    if ($fe) { $w[] = 'l.event_id=?'; $par[] = $fe; } elseif (!is_admin()) $w[] = $ids ? 'l.event_id IN (' . implode(',', $ids) . ')' : '1=0';
    if ($fa !== '') { $w[] = 'l.action=?'; $par[] = $fa; }
    if ($fq !== '') { $w[] = '(l.details LIKE ? OR l.actor LIKE ?)'; $par[] = "%$fq%"; $par[] = "%$fq%"; }
    return [$evs, $fe, $fa, $fq, $w ? 'WHERE ' . implode(' AND ', $w) : '', $par];
}
function dob_val($d): string { return ($d === null || $d === '0000-00-00') ? '' : (string)$d; }

// Zurück zur Anmeldeliste mit dem bisherigen Filter ("ret" wird geprüft und neu aufgebaut)
// Back to the registrations list with the previous filter ("ret" is validated and rebuilt)
function back_entries(array $ev): string {
    parse_str((string)($_POST['ret'] ?? ''), $query);
    $qs = entry_filter_query(entry_filter_params(is_array($query) ? $query : []));
    $url = 'admin.php?p=entries&id=' . (int)$ev['id'];
    return $qs !== '' ? $url . '&' . $qs : $url;
}
// Filterleiste: Suche, Durchgang, Bogenklasse, Altersklasse, Zahlung, Status. $page = 'entries' oder 'mail'
// Filter bar: search, session, division, age class, payment, status. $page = 'entries' or 'mail'
function filter_form(array $ev, string $page, array $all, array $f, string $btn): string {
    $opt = ianseo_opts((int)$ev['to_id']);
    $select = function (string $name, string $label, array $items, string $cur): string {
        $h = '<label>' . $label . '<select name="' . $name . ('"><option value="">' . t('alle') . '</option>');
        foreach ($items as $k => $v) {
            $sel = (string)$k === $cur ? ' selected' : '';
            $h .= '<option value="' . e($k) . '"' . $sel . '>' . e($v) . '</option>';
        }
        return $h . '</select></label>';
    };
    $sessions = [];
    $rows = q("SELECT * FROM reg_sessions WHERE event_id=? ORDER BY no", [$ev['id']])->fetchAll();
    foreach ($rows as $x) {
        $sessions[$x['id']] = $x['no'] . ($x['name'] !== '' ? ' – ' . $x['name'] : '');
    }
    $divs = [];
    foreach (stat_keys(array_column($all, 'division'), $opt['div']) as $k) $divs[$k] = stat_label($k, $opt['div']);
    $classes = [];
    foreach (stat_keys(array_column($all, 'class'), $opt['cls']) as $k) $classes[$k] = stat_label($k, $opt['cls']);
    $id = (int)$ev['id'];
    $h = '<form method="get" class="box filt">';
    $h .= '<input type="hidden" name="p" value="' . e($page) . '"><input type="hidden" name="id" value="' . $id . '">';
    $h .= ('<label class="grow">' . t('Suche') . '<input type="search" name="q" value="') . e($f['q']) . ('" placeholder="' . e(t('Name, Verein, Lizenz, E-Mail, Referenz …')) . '"></label>');
    $h .= $select('ses', t('Durchgang'), $sessions, (string)$f['ses']);
    $h .= $select('div', t('Bogenklasse'), $divs, (string)$f['div']);
    $h .= $select('cls', t('Altersklasse'), $classes, (string)$f['cls']);
    $h .= $select('z', t('Zahlung'), ['1' => t('bezahlt'), '0' => t('nicht bezahlt')], (string)$f['z']);
    $h .= $select('st', t('Status'), ['Starter' => t('Starter'), 'Warteliste' => t('Warteliste')], (string)$f['st']);
    $h .= $select('lc', t('Lizenz'), lic_filter_options(), (string)$f['lc']);
    if ($ev['kind'] === 'oem') {
        $h .= $select('nw', t('Nachweis'), ['1' => t('verifiziert'), '0' => t('nicht verifiziert')], (string)$f['nw']);
    }
    $h .= '<button class="sm">' . e($btn) . '</button>';
    if (entry_filter_query($f) !== '') $h .= ' <a href="?p=' . e($page) . '&id=' . $id . ('">' . t('Zurücksetzen') . '</a>');
    return $h . '</form>';
}
// Daten für Statistik und Statistik-CSV: [Zähler, ianseo-Klassennamen, Durchgänge, gefilterte Anmeldungen]
// Data for the statistics page and its CSV: [counters, ianseo class names, sessions, filtered registrations]
function stats_data(array $ev, array $f): array {
    $rows = filter_entries($ev, event_entries($ev), $f);
    $stats = event_stats($rows, statuses((int)$ev['id']));
    $sessions = q("SELECT * FROM reg_sessions WHERE event_id=? ORDER BY no", [$ev['id']])->fetchAll();
    return [$stats, ianseo_opts((int)$ev['to_id']), $sessions, $rows];
}

// Zuweisung (Auswertung oder Turnierorganisation) speichern, höchstens 3 Personen je Turnier
// Save an assignment (evaluation or tournament organisation), at most 3 people per tournament
// Sonderangaben je Feld und Wert zählen, Beträge summieren / count extra fields, sum amounts
function extra_stats(array $ev, array $rows): array {
    $fields = []; $sum = ['all' => 0.0, 'paid' => 0.0, 'open' => 0.0];
    foreach (extra_defs($ev) as [$label, $opts]) $fields[$label] = array_fill_keys($opts, ['n' => 0, 'paid' => 0]);
    foreach ($rows as $r) {
        $a = entry_amount($ev, $r); $sum['all'] += $a; $sum[$r['paid'] ? 'paid' : 'open'] += $a;
        if (!extra_counts($r)) continue;
        $vals = extra_vals($r);
        foreach (array_keys($fields) as $label) {
            $v = (string)($vals[$label] ?? ''); if ($v === '') $v = '–';
            $fields[$label][$v] ??= ['n' => 0, 'paid' => 0];
            $fields[$label][$v]['n']++; if ($r['paid']) $fields[$label][$v]['paid']++;
        }
    }
    return [$fields, $sum];
}

function save_assignment(int $eventId, string $table, string $role, string $field, string $label): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST[$field] ?? [])))));
    if (count($ids) > 3) {
        flash(t('Höchstens 3 Personen der %s je Turnier – es wurden nur die ersten 3 übernommen.', $label), 'err');
        $ids = array_slice($ids, 0, 3);
    }
    q("DELETE FROM $table WHERE event_id=?", [$eventId]);
    foreach ($ids as $userId) {
        $isUser = q("SELECT 1 FROM reg_users WHERE id=? AND (role=? OR role=?)", [$userId, $role, $role === 'turnierorga' ? 'admin' : $role])->fetch();
        if ($isUser) q("INSERT IGNORE INTO $table (event_id,user_id) VALUES (?,?)", [$eventId, $userId]);
    }
}

// Je Platz ein Dropdown / one dropdown per slot
function user_selects(array $users, array $assigned, string $field, int $max): string {
    $assigned = array_values(array_filter(array_map('intval', $assigned), fn($i) => in_array($i, array_map('intval', array_column($users, 'id')), true)));
    $h = '<div class="grid">';
    for ($i = 0; $i < $max; $i++) {
        $h .= '<label>' . ($i + 1) . '. ' . e(t('Person')) . '<select name="' . $field . '[]"><option value="0">–</option>';
        foreach ($users as $u) $h .= '<option value="' . (int)$u['id'] . '"' . (($assigned[$i] ?? 0) === (int)$u['id'] ? ' selected' : '') . '>' . e($u['fullname'] ?: $u['username']) . '</option>';
        $h .= '</select></label>';
    }
    return $h . '</div>';
}

// Auswahl der zugewiesenen Personen (höchstens 3)
// Selection of the assigned people (checkboxes, at most 3)
function assignment_box(array $ev, string $title, string $info, string $role, string $table, string $field, string $css): string {
    $users = q("SELECT id,username,fullname FROM reg_users WHERE role=? OR role=? ORDER BY fullname", [$role, $role === 'turnierorga' ? 'admin' : $role])->fetchAll();
    $assigned = array_map('intval', q("SELECT user_id FROM $table WHERE event_id=?", [$ev['id']])->fetchAll(PDO::FETCH_COLUMN));
    $h = '<div class="wide"><strong>' . e($title) . (' ' . t('(höchstens 3)') . '</strong><p class="info">') . e($info) . '</p>';
    if (!$users) $h .= ('<span class="empty">' . t('Noch keine Benutzer mit dieser Rolle angelegt (Benutzer → Neuen Benutzer anlegen).') . '</span>');
    else $h .= user_selects($users, $assigned, $field, 3);
    return $h . '</div>';
}

// Nachweis als HTML: selbst eingegebene Angaben fett, aus den Teilnahmen erkannte normal
// Evidence as HTML: manually entered values bold, values found in the results list normal
function qual_html(array $r): string {
    $type = (int)($r['qtype'] ?? 0);
    if ($type < 1) return '';
    $rows = (string)$r['license'] !== '' ? q("SELECT tname,tdate FROM reg_results WHERE license=?", [trim((string)$r['license'])])->fetchAll() : [];
    $norm = fn($v) => mb_strtolower(trim((string)$v));
    $bold = fn(string $v, bool $auto) => $auto ? '<span style="font-weight:400;color:#1f7a4d">' . e($v) . '</span>' : '<strong style="font-weight:700;color:#000">' . e($v) . '</strong>';
    if ($type === 1) {
        $known = [];
        foreach ($rows as $x) $known[$norm(mb_substr($x['tname'], 0, 135) . ' (' . fmt_date($x['tdate']) . ')')] = true;
        $out = [];
        foreach ([$r['q1'], $r['q2'], $r['q3']] as $v) if ((string)$v !== '') $out[] = $bold((string)$v, isset($known[$norm($v)]));
        return '3 Turniere: ' . implode('; ', $out);
    }
    if ($type === 2) {
        $auto = false;
        foreach ($rows as $x) if (substr((string)$x['tdate'], 0, 4) === (string)$r['qy'] && $norm(mb_substr($x['tname'], 0, 150)) === $norm($r['qe'])) $auto = true;
        return $bold('ÖM/ÖSTM ' . $r['qy'] . ': ' . $r['qe'], $auto);
    }
    return (string)$r['qe'] !== '' ? 'Ausnahme/Sonderregelung: ' . $bold((string)$r['qe'], false) : e(qual_text($r));
}

// ---- Aktionen ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard();
    $a = (string)($_POST['a'] ?? ''); $id = (int)($_POST['id'] ?? 0);
    $report = function (array $m) { foreach ($m as $x) flash('ianseo: ' . $x, 'err'); };
    $entry = function (int $i): array { $en = q("SELECT * FROM reg_entries WHERE id=?", [$i])->fetch(); if (!$en) { flash(t('Anmeldung nicht gefunden.'), 'err'); go('admin.php'); } return $en; };
    switch ($a) {
        case 'add_event':
            if (!can_create_event()) deny();
            $t = iq("SELECT ToId,ToName FROM Tournament WHERE ToId=?", [(int)($_POST['to_id'] ?? 0)])->fetch();
            if ($t) {
                q("INSERT INTO reg_events (to_id,title,kind,owner_id,created_by) VALUES (?,?,?,?,?)", [$t['ToId'], $t['ToName'], norm_kind($_POST['kind'] ?? ''), uid(), uid()]);
                go('admin.php?p=event&id=' . db()->lastInsertId());
            }
            go('admin.php');
        case 'save_event':
            $ev = get_event($id); if (!can_event($ev)) deny();
            $owner = $ev['owner_id'];
            if (can_set_owner($ev) && isset($_POST['owner_id'])) $owner = (int)$_POST['owner_id'] > 0 ? (int)$_POST['owner_id'] : null;   // „–“ = keine
            $tpl = [];                                                              // E-Mail-Texte je Turnier
            foreach (['reg', 'ok'] as $k) foreach (['de', 'en'] as $l) {
                $ts = trim((string)($_POST['tpl'][$k][$l]['s'] ?? '')); $tb = trim((string)($_POST['tpl'][$k][$l]['b'] ?? ''));
                if ($ts !== '' || $tb !== '') $tpl[$k][$l] = ['s' => mb_substr($ts, 0, 200), 'b' => mb_substr($tb, 0, 5000)];
            }
            $tpl = $tpl ? json_encode($tpl, JSON_UNESCAPED_UNICODE) : null;
            $doc = $ev['doc']; $logo = $ev['logo'];
            try {
                if (!empty($_POST['rm_doc'])) { delete_upload($doc); $doc = ''; }
                if (($_FILES['doc']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { $new = save_upload($_FILES['doc'], 'pdf'); delete_upload($doc); $doc = $new; }
                if (!empty($_POST['rm_logo'])) { delete_upload($logo); $logo = ''; }
                if (($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { $new = save_upload($_FILES['logo'], 'logo'); delete_upload($logo); $logo = $new; }
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            $url = trim((string)($_POST['doc_url'] ?? ''));
            if ($url !== '' && !preg_match('#^https?://#i', $url)) { flash(t('Link zur Ausschreibung muss mit http:// oder https:// beginnen.'), 'err'); $url = ''; }
            // Anmeldestart prüfen / validate the registration start date
            $start = trim((string)($_POST['reg_start'] ?? ''));
            $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) ? $start : null;
            $deadline = trim((string)($_POST['deadline'] ?? ''));
            if ($start && $deadline !== '' && $start > $deadline) {
                flash(t('Der Anmeldestart liegt nach dem Anmeldeschluss und wurde nicht gespeichert.'), 'err');
                $start = null;
            }
            // Automatisch öffnen: nur mit Anmeldestart ab heute und wenn "offen" nicht gesetzt ist
            // Auto open: only with a start date from today and if "open" is not checked
            $autoOpen = (isset($_POST['auto_open']) && !isset($_POST['is_open'])) ? 1 : 0;
            // Turnierart: Mannschaft = nur Mannschaftsanmeldung, sonst nur Einzelanmeldung. Ein Wechsel ist nur möglich, solange es keine Anmeldungen der anderen Art gibt.
            // Kind: team = team registration only, otherwise individual registration only. Switching is only possible while there are no registrations of the other type.
            $kind = norm_kind($_POST['kind'] ?? $ev['kind']);
            if ($kind !== $ev['kind'] && ($kind === 'team') !== ($ev['kind'] === 'team')) {
                $conflict = (int)q($kind === 'team' ? "SELECT COUNT(*) FROM reg_entries WHERE event_id=? AND team_id IS NULL" : "SELECT COUNT(*) FROM reg_entries WHERE event_id=? AND team_id IS NOT NULL", [$id])->fetchColumn();
                if ($conflict > 0) {
                    flash($kind === 'team' ? t('Die Turnierart wurde nicht geändert: Es gibt bereits Einzelanmeldungen. Mannschaftsturniere nehmen nur Mannschaftsanmeldungen an.') : t('Die Turnierart wurde nicht geändert: Es gibt bereits Mannschaftsanmeldungen. Bitte zuerst die Mannschaften löschen.'), 'err');
                    $kind = $ev['kind'];
                }
            }
            if ($autoOpen && (!$start || $start < date('Y-m-d'))) {
                if (isset($_POST['auto_open'])) flash(t('Automatisches Öffnen braucht einen Anmeldestart (heute oder später) und wurde nicht aktiviert.'), 'err');
                $autoOpen = 0;
            }
            q("UPDATE reg_events SET title=?,info=?,pay_info=?,ref_text=?,is_open=?,published=?,deadline=?,kind=?,owner_id=?,doc=?,doc_url=?,logo=?,allow_nolic=?,allow_foreign=?,paypal_me=?,fee=?,mail_tpl=?,reg_start=?,auto_open=? WHERE id=?",
              [trim((string)$_POST['title']), trim((string)$_POST['info']), trim((string)$_POST['pay_info']), trim((string)$_POST['ref_text']), isset($_POST['is_open']) ? 1 : 0, isset($_POST['published']) ? 1 : 0,
               ($_POST['deadline'] ?? '') ?: null, $kind, $owner, $doc, $url, $logo, isset($_POST['allow_nolic']) ? 1 : 0, isset($_POST['allow_foreign']) ? 1 : 0, mb_substr((string)preg_replace('~[^A-Za-z0-9._/:-]~', '', trim((string)($_POST['paypal_me'] ?? ''))), 0, 80), mb_substr((string)preg_replace('/[^0-9.,]/', '', (string)($_POST['fee'] ?? '')), 0, 12), $tpl, $start, $autoOpen, $id]);
            $disc = (string)($_POST['qual_disc'] ?? '');
            q("UPDATE reg_events SET qual_disc=? WHERE id=?", [in_array($disc, QUAL_DISCS, true) ? $disc : '', $id]);
            $xl = [];
            foreach (array_slice((array)($_POST['xf'] ?? []), 0, 10) as $x) {
                $label = trim(str_replace([':', "\r", "\n"], ' ', (string)($x['l'] ?? '')));
                if ($label === '') continue;
                $x['o'] = preg_replace('/(=\s*\d+),(\d{1,2})(?!\d)/', '$1.$2', (string)($x['o'] ?? ''));   // Dezimalkomma im Preis
                $opts = array_filter(array_map('trim', explode(',', str_replace(['|', "\r", "\n"], ' ', (string)($x['o'] ?? '')))), fn($o) => $o !== '');
                $fp = fee_num($x['f'] ?? '');
                $xl[] = (!empty($x['d']) && $xl ? '>' : '') . ltrim($label, '> ') . ($opts ? ': ' . implode(' | ', $opts) : ($fp !== null ? ': =' . number_format($fp, 2, '.', '') : '')) . (!empty($x['p']) ? ' *' : '');
            }
            q("UPDATE reg_events SET extra_fields=? WHERE id=?", [implode("\n", $xl), $id]);
            $fc = [];
            foreach ((array)($_POST['fee_cls'] ?? []) as $k => $v) if (($n = fee_num($v)) !== null) $fc[$k] = $n;
            q("UPDATE reg_events SET fee_class=? WHERE id=?", [$fc ? json_encode($fc) : null, $id]);
            // Weitere Dokumente (bis 4, mit Namen) / further documents (up to 4, with names)
            $oldDocs = extra_docs($ev); $newDocs = [];
            for ($i = 1; $i <= 4; $i++) {
                $cur = $oldDocs[$i] ?? null;
                $nm = mb_substr(trim((string)($_POST['xdoc_name'][$i] ?? '')), 0, 80);
                $f = [];
                foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $k) $f[$k] = $_FILES['xdoc'][$k][$i] ?? ($k === 'error' ? UPLOAD_ERR_NO_FILE : '');
                try {
                    if ($cur && !empty($_POST['xdoc_rm'][$i])) { delete_upload($cur['f']); $cur = null; }
                    if ((int)$f['error'] !== UPLOAD_ERR_NO_FILE) {
                        $nf = save_upload($f, 'pdf');
                        if ($cur) delete_upload($cur['f']);
                        if ($nm === '') $nm = mb_substr((string)preg_replace('/\.pdf$/i', '', (string)$f['name']), 0, 80);
                        $cur = ['n' => $nm, 'f' => $nf];
                    } elseif ($cur && $nm !== '') $cur['n'] = $nm;
                } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
                if ($cur) $newDocs[$i] = $cur;
            }
            q("UPDATE reg_events SET docs=? WHERE id=?", [$newDocs ? json_encode($newDocs, JSON_UNESCAPED_UNICODE) : null, $id]);
            // Kassier:innen freigeben, höchstens 2 / release treasurers, at most 2
            $kz = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['kassier'] ?? [])))));
            if (count($kz) > 2) { flash(t('Höchstens 2 Kassier:innen je Turnier – es wurden nur die ersten 2 übernommen.'), 'err'); $kz = array_slice($kz, 0, 2); }
            q("DELETE FROM reg_event_users WHERE event_id=?", [$id]);
            foreach ($kz as $k)
                if (q("SELECT 1 FROM reg_users WHERE id=? AND role IN ('kassier','admin')", [$k])->fetch()) q("INSERT IGNORE INTO reg_event_users (event_id,user_id) VALUES (?,?)", [$id, $k]);
            // Auswertung und Turnierorganisation zuweisen / assign evaluation and tournament organisation staff
            if (can_event($ev)) {
                if (role() === 'auswerter' && (int)$owner !== uid()) $_POST['auswerter'] = array_merge([uid()], (array)($_POST['auswerter'] ?? []));
                save_assignment($id, 'reg_event_scorers', 'auswerter', 'auswerter', t('Auswertung'));
                save_assignment($id, 'reg_event_orga', 'turnierorga', 'turnierorga', t('Turnierorganisation'));
            }
            $o = ianseo_opts((int)$ev['to_id']);
            foreach (range(1, 10) as $n) {
                $row = $_POST['s'][$n] ?? [];
                $ex = q("SELECT id FROM reg_sessions WHERE event_id=? AND no=?", [$id, $n])->fetchColumn();
                if (!empty($row['on'])) {
                    $divs = implode(',', array_filter((array)($row['div'] ?? []), fn($d) => isset($o['div'][$d])));
                    $nm = trim((string)($row['name'] ?? '')); $cap = max(0, (int)($row['cap'] ?? 0));
                    $cl = !empty($row['closed']) ? 1 : 0; $sd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($row['dl'] ?? '')) ? $row['dl'] : null;
                    if ($ex) q("UPDATE reg_sessions SET name=?,capacity=?,divisions=?,closed=?,deadline=? WHERE id=?", [$nm, $cap, $divs, $cl, $sd, $ex]);
                    else q("INSERT INTO reg_sessions (event_id,no,name,capacity,divisions,closed,deadline) VALUES (?,?,?,?,?,?,?)", [$id, $n, $nm, $cap, $divs, $cl, $sd]);
                } elseif ($ex) {
                    if (q("SELECT COUNT(*) FROM reg_entries WHERE session_id=?", [$ex])->fetchColumn() > 0) flash(t('Durchgang %d hat Anmeldungen und bleibt bestehen.', $n), 'err');
                    else q("DELETE FROM reg_sessions WHERE id=?", [$ex]);
                }
            }
            $report(sync_event($id)); flash(t('Gespeichert.')); go('admin.php?p=event&id=' . $id);
        case 'del_event':          // entfernt nur Turnier, Durchgänge und Anmeldungen aus der Plattform – ianseo bleibt unberührt
            $ev = get_event($id); if (!can_event($ev)) deny();
            log_event('turnier_geloescht', null, null, $ev['title']);
            delete_upload($ev['doc']); delete_upload($ev['logo']);
            q("DELETE FROM reg_settings WHERE k=?", ['mail_event_' . $id]);
            foreach (extra_docs($ev) as $xd) delete_upload($xd['f']);
            q("DELETE FROM reg_entries WHERE event_id=?", [$id]); q("DELETE FROM reg_sessions WHERE event_id=?", [$id]);
            q("DELETE FROM reg_event_users WHERE event_id=?", [$id]); q("DELETE FROM reg_event_scorers WHERE event_id=?", [$id]); q("DELETE FROM reg_event_orga WHERE event_id=?", [$id]); q("DELETE FROM reg_events WHERE id=?", [$id]);
            flash(t('Turnier aus der Anmeldung entfernt. Die Daten in ianseo wurden nicht verändert.')); go('admin.php');
        case 'paid':
            $en = $entry($id); $ev = get_event((int)$en['event_id']); if (!can_cash($ev)) deny();
            $paid = (int)($_POST['v'] ?? 0) ? 1 : 0;
            q("UPDATE reg_entries SET paid=?, paid_at=? WHERE id=?", [$paid, $paid ? date('Y-m-d H:i:s') : null, $id]);
            log_event($paid ? 'bezahlt' : 'zurueck', (int)$ev['id'], $id, $en['lastname'] . ' ' . $en['firstname']);
            $report(sync_event((int)$ev['id'])); go(back_entries($ev));
        case 'qual_ok':
            // ÖM/ÖSTM: Nachweis bestätigen oder zurücknehmen (nur Auswertung und Administrator)
            // Austrian championships: confirm or revoke the evidence (evaluation and administrator only)
            $en = $entry($id);
            $ev = get_event((int)$en['event_id']);
            if (!can_verify($ev) || $ev['kind'] !== 'oem') deny();
            $ok = (int)($_POST['v'] ?? 0) ? 1 : 0;
            if ($ok && (int)$en['qtype'] === 3 && (string)$en['qe'] === '') deny();
            $who = $ok ? mb_substr((string)($_SESSION['un'] ?? ''), 0, 80) : QUAL_REVOKED;
            q("UPDATE reg_entries SET qual_ok=?, qual_ok_at=?, qual_ok_by=? WHERE id=?", [$ok, $ok ? date('Y-m-d H:i:s') : null, $who, $id]);
            $text = $en['lastname'] . ' ' . $en['firstname'] . ' – ' . qual_text($en);
            log_event($ok ? 'nachweis_ok' : 'nachweis_zurueck', (int)$ev['id'], $id, $text);
            $report(sync_event((int)$ev['id']));
            go(back_entries($ev));
        case 'lic_ok':
            // Lizenz bestätigen bzw. zurückhalten / confirm or hold back the licence
            $en = $entry($id); $ev = get_event((int)$en['event_id']); if (!can_cash($ev)) deny();
            $ok = (int)($_POST['v'] ?? 0) ? 1 : 0;
            q("UPDATE reg_entries SET lic_ok=?, lic_ok_at=?, lic_ok_by=? WHERE id=?",
              [$ok, $ok ? date('Y-m-d H:i:s') : null, $ok ? mb_substr((string)($_SESSION['un'] ?? ''), 0, 80) : LIC_REVOKED, $id]);
            log_event($ok ? 'lizenz_ok' : 'lizenz_zurueck', (int)$ev['id'], $id, $en['lastname'] . ' ' . $en['firstname'] . ' – ' . $en['license'] . ' (' . $en['lic_check'] . ')');
            // ÖM/ÖSTM: automatisch gefundenen Nachweis gleich mitbestätigen (händische Eingaben bleiben zu prüfen)
            if ($ok && $ev['kind'] === 'oem' && can_verify($ev) && !$en['qual_ok'] && $en['qual_ok_by'] !== QUAL_REVOKED && $en['license'] !== '') {
                $r = qual_lookup((string)$en['license'], $ev, (string)$en['division']);
                if ($r['ok']) {
                    $d = $r['data'];
                    q("UPDATE reg_entries SET qtype=?,q1=?,q2=?,q3=?,qy=?,qe=?,qual_ok=1,qual_ok_at=?,qual_ok_by=? WHERE id=?",
                      [$d['qtype'], $d['q1'], $d['q2'], $d['q3'], $d['qy'], $d['qe'], date('Y-m-d H:i:s'), QUAL_AUTO_BY, $id]);
                    log_event('nachweis_ok', (int)$ev['id'], $id, $en['lastname'] . ' ' . $en['firstname'] . ' – ' . qual_text($d), QUAL_AUTO_BY);
                }
            }
            $report(sync_event((int)$ev['id'])); go(back_entries($ev));
        case 'qual_auto':
            // Offene Nachweise erneut gegen die Teilnahmen prüfen / re-check open evidence against the results list
            $ev = get_event($id);
            if (!can_verify($ev) || $ev['kind'] !== 'oem') deny();
            $n = qual_recheck($ev);
            $report(sync_event($id));
            flash(t('%d Nachweis(e) automatisch bestätigt.', $n));
            go('admin.php?p=entries&id=' . $id);
        case 'import_results':
            if (!is_admin()) deny();
            try {
                $up = $_FILES['csv'] ?? [];
                if (($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) throw new RuntimeException(t('Bitte eine CSV-Datei auswählen.'));
                [$n, $skip] = import_results($up['tmp_name'], ($_POST['mode'] ?? '') === 'replace');
                flash(t('%d Teilnahmen importiert, %d Zeilen übersprungen.', $n, $skip));
                [$qn, $qm] = qual_refresh();
                if ($qn) flash(t('%d Nachweis(e) automatisch bestätigt.', $qn));
                $report($qm);
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            go('admin.php?p=master');
        case 'del_entry':
            $en = $entry($id); $ev = get_event((int)$en['event_id']); if (!can_cash($ev)) deny();
            try {
                if ($en['en_id']) ianseo_remove((int)$ev['to_id'], (int)$en['en_id']);
                q("DELETE FROM reg_entries WHERE id=?", [$id]); log_event('geloescht', (int)$ev['id'], $id, $en['lastname'] . ' ' . $en['firstname'] . ' (' . ref_code((int)$ev['id'], $id) . ')'); $report(sync_event((int)$ev['id'])); flash(t('Gelöscht, Nachrücker abgeglichen.'));
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            go(back_entries($ev));
        case 'move':
            $en = $entry($id); $ev = get_event((int)$en['event_id']); if (!can_cash($ev)) deny();
            $to = q("SELECT * FROM reg_sessions WHERE id=? AND event_id=?", [(int)($_POST['sid'] ?? 0), $ev['id']])->fetch();
            if ($to && $to['id'] != $en['session_id']) {
                try {
                    if ($to['divisions'] !== '' && !in_array($en['division'], explode(',', $to['divisions']), true)) throw new RuntimeException(t('Diese Bogenklasse ist im Ziel-Durchgang nicht zugelassen.'));
                    if ($en['en_id']) {
                        $sc = iq("SELECT QuScore FROM Qualifications WHERE QuId=?", [$en['en_id']])->fetchColumn();
                        if ($sc !== false && (int)$sc > 0) throw new RuntimeException(t('Hat bereits Ergebnisse in ianseo – nicht verschoben.'));
                        iq("UPDATE Qualifications SET QuSession=? WHERE QuId=?", [$to['no'], $en['en_id']]);
                    }
                    $before = entry_snapshot($ev, $id);
                    q("UPDATE reg_entries SET session_id=? WHERE id=?", [$to['id'], $id]);
                    if ($err = notify_change($ev, $id, $before)) flash($err, 'err');
                    log_event('verschoben', (int)$ev['id'], $id, $en['lastname'] . ' ' . $en['firstname'] . ': Durchgang ' . (int)q("SELECT no FROM reg_sessions WHERE id=?", [$en['session_id']])->fetchColumn() . ' → ' . $to['no']);
                    $report(sync_event((int)$ev['id'])); flash(t('Verschoben.'));
                } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            }
            go(back_entries($ev));
        case 'save_entry':
            $en = $entry($id); $ev = get_event((int)$en['event_id']); if (!can_cash($ev)) deny();
            $n = fn($k) => trim((string)($_POST[$k] ?? ''));
            $before = entry_snapshot($ev, $id);
            $o = ianseo_opts((int)$ev['to_id']);
            $dob = $n('dob'); $d = DateTime::createFromFormat('Y-m-d', $dob);
            $bad = $n('firstname') === '' || $n('lastname') === '' || !filter_var($n('email'), FILTER_VALIDATE_EMAIL) || !in_array((int)$n('sex'), [0, 1], true)
                || ($dob !== '' && (!$d || $d->format('Y-m-d') !== $dob))
                || ($o['div'] && !isset($o['div'][$n('division')]) && $n('division') !== $en['division'])
                || ($o['cls'] && !isset($o['cls'][$n('class')]) && $n('class') !== $en['class']);
            if ($bad) { flash(t('Eingaben ungültig (Name, E-Mail, Geschlecht, Datum, Bogenklasse oder Altersklasse prüfen).'), 'err'); go('admin.php?p=edit&id=' . $id . '&ret=' . rawurlencode((string)($_POST['ret'] ?? ''))); }
            $csex = (int)($o['clsex'][$n('class')] ?? -1);
            if (($n('class') !== (string)$en['class'] || (int)$n('sex') !== (int)$en['sex']) && $csex >= 0 && $csex !== (int)$n('sex')) {
                flash(t('Diese Altersklasse passt nicht zum gewählten Geschlecht.'), 'err'); go('admin.php?p=edit&id=' . $id . '&ret=' . rawurlencode((string)($_POST['ret'] ?? '')));
            }
            $moved = false;
            foreach (['license', 'firstname', 'lastname', 'division', 'class', 'dob'] as $k) if ($n($k) !== (string)($en[$k] ?? '')) $moved = true;
            if ($moved && entry_duplicate((int)$ev['id'], $n('license'), $n('firstname'), $n('lastname'), $dob !== '' ? $dob : null, $n('division'), $n('class'), $id)) { flash(duplicate_message($o, $n('class')), 'err'); go('admin.php?p=edit&id=' . $id . '&ret=' . rawurlencode((string)($_POST['ret'] ?? ''))); }
            $ccode = club_code_by_name($n('club')); $lchk = lic_status($n('license'), $n('lastname'), $n('firstname'));
            $country = strtoupper($n('country'));
            if ($country !== '' && !preg_match('/^[A-Z]{3}$/', $country)) { flash(t('Land: bitte 3-Buchstaben-IOC-Code (z. B. GER) oder leer lassen.'), 'err'); go('admin.php?p=edit&id=' . $id . '&ret=' . rawurlencode((string)($_POST['ret'] ?? ''))); }
            if ($country !== '' && $lchk !== 'frei') $lchk = 'ausland';
            if ($lchk === 'ok') {                  // zusätzlich Geschlecht, Verein und Altersklasse prüfen (nur Hinweis)
                $chk = ['license' => $n('license'), 'lastname' => $n('lastname'), 'firstname' => $n('firstname'), 'sex' => (int)$n('sex'), 'club' => $n('club'), 'club_code' => $ccode, 'class' => $n('class')];
                if ($msg = athlete_check($chk)) flash($msg, 'err');
                $lchk = $chk['lic_check'];
            }
            $chg = [];
            $wheel = !empty($_POST['wheelchair']) ? 1 : 0;                              // Rollstuhlfahrer:in – 2 Startplätze, Häkchen in ianseo
            if ((string)(int)($en['wheelchair'] ?? 0) !== (string)$wheel) $chg[] = 'wheelchair: ' . (int)($en['wheelchair'] ?? 0) . ' → ' . $wheel;
            foreach (['firstname' => $n('firstname'), 'lastname' => $n('lastname'), 'sex' => (string)(int)$n('sex'), 'dob' => $dob, 'club' => $n('club'), 'license' => $n('license'), 'email' => $n('email'), 'division' => $n('division'), 'class' => $n('class')] as $k => $nv) {
                $ov = (string)($en[$k] ?? ''); if ($k === 'dob' && $ov === '0000-00-00') $ov = '';
                if ($ov !== (string)$nv) $chg[] = "$k: $ov → $nv";
            }
            $qt = $ev['kind'] === 'oem' ? (in_array((int)$n('qtype'), [1, 2, 3], true) ? (int)$n('qtype') : null) : null;
            $qchg = $ev['kind'] === 'oem' && ((int)($en['qtype'] ?? 0) !== (int)($qt ?? 0) || $n('q1') !== (string)$en['q1'] || $n('q2') !== (string)$en['q2'] || $n('q3') !== (string)$en['q3'] || $n('qy') !== (string)$en['qy'] || $n('qe') !== (string)$en['qe']);
            // Wurde der Nachweis geändert, muss er neu verifiziert werden / if the evidence changed it must be verified again
            $qres = ($qchg || ((string)$en['qual_ok_by'] === QUAL_AUTO_BY && $n('license') !== (string)$en['license'])) && !empty($en['qual_ok']);
            if ($qres) flash(t('Der Nachweis wurde geändert und muss neu verifiziert werden.'), 'err');
            if ($en['team_id'] && $n('team_name') !== '') {
                q("UPDATE reg_teams SET name=? WHERE id=?", [mb_substr($n('team_name'), 0, 60), $en['team_id']]);
            }
            q("UPDATE reg_entries SET firstname=?,lastname=?,sex=?,dob=?,club=?,license=?,email=?,division=?,class=?,qtype=?,q1=?,q2=?,q3=?,qy=?,qe=?,club_code=?,lic_check=?,country=?,qual_ok=?,qual_ok_at=?,qual_ok_by=?,wheelchair=? WHERE id=?",
              [$n('firstname'), $n('lastname'), (int)$n('sex'), $dob !== '' ? $dob : null, $n('club'), $n('license'), $n('email'), $n('division'), $n('class'),
               $qt, $n('q1'), $n('q2'), $n('q3'), $n('qy'), $n('qe'), $ccode, $lchk, $country, $qres ? 0 : (int)$en['qual_ok'], $qres ? null : $en['qual_ok_at'], $qres ? '' : (string)$en['qual_ok_by'], $wheel, $id]);
            if ($n('license') !== (string)$en['license']) q("UPDATE reg_entries SET lic_ok=0, lic_ok_at=NULL, lic_ok_by='' WHERE id=?", [$id]);
            $skip = [];
            if (extra_defs($ev)) extra_save($id, array_merge(extra_vals($en), extra_read($ev, $_POST['extra'] ?? [], $skip)));
            $now = q("SELECT * FROM reg_entries WHERE id=?", [$id])->fetch();
            if ($now['class'] !== $en['class'] || extra_vals($now) != extra_vals($en))      // Betrag nur bei Änderung neu berechnen
                amount_save($id, calc_amount($ev, $now['class'], extra_counts($now) ? extra_vals($now) : []));
            foreach (['qtype' => 'Nachweis-Option', 'q1' => 'Turnier 1', 'q2' => 'Turnier 2', 'q3' => 'Turnier 3', 'qy' => 'ÖM/ÖSTM Jahr', 'qe' => 'ÖM/ÖSTM Turnier/Ausnahme', 'country' => 'Land'] as $k => $l) {
                if ((string)($en[$k] ?? '') !== (string)($now[$k] ?? '') && !($k === 'qtype' && (int)$en[$k] === (int)$now[$k])) $chg[] = "$l: " . ($en[$k] ?: '–') . ' → ' . ($now[$k] ?: '–');
            }
            if (extra_text($en) !== extra_text($now)) $chg[] = 'Sonderangaben: ' . (extra_text($en) ?: '–') . ' → ' . (extra_text($now) ?: '–');
            log_event('bearbeitet', (int)$ev['id'], $id, $en['lastname'] . ' ' . $en['firstname'] . ($chg ? ' – ' . implode('; ', $chg) : ' – keine Änderung'));
            if ($err = notify_change($ev, $id, $before)) flash($err, 'err');
            if ($en['en_id']) {
                try { ianseo_update((int)$ev['to_id'], q("SELECT * FROM reg_entries WHERE id=?", [$id])->fetch()); flash(t('Gespeichert und in ianseo aktualisiert. Falls schon gewertet wurde: Ranglisten in ianseo neu berechnen.')); }
                catch (Throwable $x) { flash((t('Gespeichert, aber ianseo-Update fehlgeschlagen:') . ' ') . $x->getMessage(), 'err'); }
            } else flash(t('Gespeichert.'));
            [$qn, $qm] = qual_refresh($ev);
            if ($qn) flash(t('%d Nachweis(e) automatisch bestätigt.', $qn));
            $report($qm);
            go(back_entries($ev));
        case 'send_mass':
            // Rundmail an die ausgewählten Anmeldungen / bulk mail to the selected registrations
            $ev = get_event($id);
            if (!can_cash($ev)) deny();
            $f = entry_filter_params($_POST);
            $fq = entry_filter_query($f);
            $back = 'admin.php?p=mail&id=' . $id . ($fq !== '' ? '&' . $fq : '');
            $post = fn(string $k) => trim((string)($_POST[$k] ?? ''));
            $tpl = [
                'de' => ['s' => $post('s_de'), 'b' => $post('b_de')],
                'en' => ['s' => $post('s_en'), 'b' => $post('b_en')],
            ];
            // Entwurf merken, falls etwas schiefgeht / keep the draft in case something fails
            $_SESSION['mass_draft'][$id] = ['tpl' => $tpl, 'dedupe' => !empty($_POST['dedupe']), 'copy' => !empty($_POST['copy'])];
            if ($tpl['de']['s'] === '' || $tpl['de']['b'] === '') {
                flash(t('Betreff und Text (Deutsch) sind nötig.'), 'err');
                go($back);
            }
            if (($tpl['en']['s'] === '') !== ($tpl['en']['b'] === '')) {
                flash(t('Englische Fassung: Betreff UND Text ausfüllen oder beides leer lassen.'), 'err');
                go($back);
            }
            if (empty(mail_cfg()['enabled'])) {
                flash(t('E-Mail-Versand ist nicht aktiviert (Einstellungen → Mailserver).'), 'err');
                go($back);
            }
            $ids = array_flip(array_map('intval', (array)($_POST['sel'] ?? [])));
            $chosen = [];
            foreach (event_entries($ev) as $r) {
                if (isset($ids[(int)$r['id']])) $chosen[] = $r;
            }
            if (!$chosen) {
                flash(t('Keine Empfänger ausgewählt.'), 'err');
                go($back);
            }
            if (count($chosen) > 500) {
                flash(t('Höchstens 500 Anmeldungen pro Rundmail – bitte nach Durchgang oder Bogenklasse aufteilen.'), 'err');
                go($back);
            }
            // Antworten gehen an die eigene Adresse, sonst an die Organisationsleitung
            // Replies go to your own address, otherwise to the organiser
            $me = q("SELECT email FROM reg_users WHERE id=?", [uid()])->fetch();
            $own = ($me && filter_var($me['email'], FILTER_VALIDATE_EMAIL)) ? (string)$me['email'] : null;
            $owner = owner_of($ev);
            $ownerMail = ($owner && filter_var($owner['email'], FILTER_VALIDATE_EMAIL)) ? (string)$owner['email'] : null;
            $reply = $own ?? $ownerMail;
            // Test- und Kopiemail: gleicher Text mit Präfix, Daten des ersten Empfängers
            // Test and copy mail: same text with a prefix, data of the first recipient
            $withPrefix = function (string $prefix) use ($tpl) {
                $enSubject = $tpl['en']['s'] !== '' ? $prefix . $tpl['en']['s'] : '';
                return [
                    'de' => ['s' => $prefix . $tpl['de']['s'], 'b' => $tpl['de']['b']],
                    'en' => ['s' => $enSubject, 'b' => $tpl['en']['b']],
                ];
            };
            $first = $chosen[0];
            $first['email'] = (string)$own;
            if (!empty($_POST['test'])) {
                if (!$own) {
                    flash(t('In deinem Konto ist keine gültige E-Mail-Adresse hinterlegt (Mein Konto).'), 'err');
                    go($back);
                }
                [$n, $er] = send_mass($ev, [$first], $withPrefix('[Test] '), null, false);
                $who = $first['firstname'] . ' ' . $first['lastname'];
                if ($n) flash(t('Testmail an %s gesendet (Platzhalter mit den Daten von %s).', $own, $who));
                else flash((t('Testmail fehlgeschlagen:') . ' ') . implode(' ', $er), 'err');
                go($back);
            }
            [$n, $er] = send_mass($ev, $chosen, $tpl, $reply, !empty($_POST['dedupe']));
            if ($n > 0 && !empty($_POST['copy']) && $own) {
                send_mass($ev, [$first], $withPrefix('[Kopie] '), null, false);
            }
            $details = '„' . mb_substr($tpl['de']['s'], 0, 80) . '“ an ' . $n . ' Empfänger';
            if ($fq !== '') $details .= ' (Filter: ' . urldecode($fq) . ')';
            if ($er) $details .= ', ' . count($er) . (' ' . t('Fehler'));
            log_event('rundmail', (int)$ev['id'], null, $details);
            $msg = (t('Rundmail:') . ' ') . $n . ($n === 1 ? (' ' . t('E-Mail')) : (' ' . t('E-Mails'))) . (' ' . t('gesendet'));
            if ($er) $msg .= ', ' . count($er) . (' ' . t('fehlgeschlagen'));
            flash($msg . '.', $er ? 'err' : 'ok');
            foreach (array_slice($er, 0, 5) as $x) flash($x, 'err');
            if (!$er) unset($_SESSION['mass_draft'][$id]);
            go($back);
        case 'sync':
            $ev = get_event($id); if (!can_view($ev)) deny();
            $report(sync_event($id)); flash(t('Abgleich mit ianseo durchgeführt.')); go('admin.php?p=entries&id=' . $id);
        case 'add_user':
            if (!is_admin()) deny();
            $u = trim((string)($_POST['u'] ?? '')); $fn = trim((string)($_POST['fullname'] ?? '')); $m = trim((string)($_POST['email'] ?? '')); $r = (string)($_POST['role'] ?? '');
            if ($u === '' || $fn === '' || strlen((string)($_POST['pw'] ?? '')) < 6 || !isset(ROLES[$r]) || !filter_var($m, FILTER_VALIDATE_EMAIL)) flash(t('Bitte alle Felder ausfüllen (Passwort min. 6 Zeichen, gültige E-Mail).'), 'err');
            else try { q("INSERT INTO reg_users (username,pw,role,fullname,email) VALUES (?,?,?,?,?)", [$u, password_hash($_POST['pw'], PASSWORD_DEFAULT), $r, $fn, $m]); flash(t('Benutzer angelegt.')); }
            catch (Throwable $x) { flash(t('Benutzername existiert bereits.'), 'err'); }
            go('admin.php?p=users');
        case 'save_user':
            $target = is_admin() ? $id : uid();
            $u = q("SELECT * FROM reg_users WHERE id=?", [$target])->fetch(); if (!$u) go('admin.php');
            $fn = trim((string)($_POST['fullname'] ?? '')); $m = trim((string)($_POST['email'] ?? '')); $pw = (string)($_POST['pw'] ?? '');
            $r = $u['role']; if (is_admin() && $target !== uid() && isset(ROLES[$_POST['role'] ?? ''])) $r = (string)$_POST['role'];
            if ($fn === '' || !filter_var($m, FILTER_VALIDATE_EMAIL) || ($pw !== '' && strlen($pw) < 6)) { flash(t('Klarname, gültige E-Mail und (falls gesetzt) Passwort mit min. 6 Zeichen nötig.'), 'err'); go('admin.php?p=user&id=' . $target); }
            q("UPDATE reg_users SET fullname=?,email=?,role=? WHERE id=?", [$fn, $m, $r, $target]);
            if ($pw !== '') q("UPDATE reg_users SET pw=? WHERE id=?", [password_hash($pw, PASSWORD_DEFAULT), $target]);
            flash(t('Gespeichert.')); go(is_admin() ? 'admin.php?p=users' : 'admin.php');
        case 'del_user':
            if (!is_admin()) deny();
            if ($id === uid()) flash(t('Du kannst dich nicht selbst löschen.'), 'err');
            else { q("UPDATE reg_events SET owner_id=NULL WHERE owner_id=?", [$id]); q("DELETE FROM reg_event_users WHERE user_id=?", [$id]); q("DELETE FROM reg_event_scorers WHERE user_id=?", [$id]); q("DELETE FROM reg_event_orga WHERE user_id=?", [$id]); q("DELETE FROM reg_users WHERE id=?", [$id]); }
            go('admin.php?p=users');
        case 'import_logos':
            if (!is_admin()) deny();
            try {
                $up = $_FILES['zip'] ?? [];
                if (($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) throw new RuntimeException(t('Bitte eine ZIP-Datei auswählen.'));
                flash(t('%d Logos importiert.', import_club_logos($up['tmp_name'])));
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            go('admin.php?p=master');
        case 'import_clubs':
            if (!is_admin()) deny();
            try {
                $up = $_FILES['csv'] ?? [];
                if (($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) throw new RuntimeException(t('Bitte eine CSV-Datei auswählen.'));
                flash(t('%d Vereine importiert.', import_clubs($up['tmp_name'])));
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            go('admin.php?p=master');
        case 'import_master':
            if (!is_admin()) deny();
            try {
                $up = $_FILES['csv'] ?? [];
                if (($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) throw new RuntimeException(t('Bitte eine CSV-Datei auswählen (Upload-Fehler %s, ggf. Limit upload_max_filesize).', $up['error'] ?? '?'));
                $rep = ($_POST['mode'] ?? '') === 'replace';
                [$na, $nc] = import_master($up['tmp_name'], $rep);
                flash(t('%d Schützen importiert, %d Vereinsnummern fehlen in der Vereinsliste', $na, $nc) . ($rep ? (' ' . t('(Schützenliste ersetzt).')) : (' ' . t('(ergänzt/aktualisiert).'))));
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            go('admin.php?p=master');
        case 'import_entries':
            $ev = get_event($id); if (!can_event($ev)) deny();
            if (is_team_event($ev)) { flash(t('Der CSV-Import legt Einzelanmeldungen an und ist bei Mannschaftsturnieren nicht möglich.'), 'err'); go('admin.php?p=entries&id=' . $id); }
            try {
                $up = $_FILES['csv'] ?? [];
                if (($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) throw new RuntimeException(t('Bitte eine CSV-Datei auswählen.'));
                [$ok, $dup, $errs] = import_entries($ev, $up['tmp_name']);
                log_event('import', $id, null, "$ok importiert, $dup Duplikate, " . count($errs) . ' Hinweise/Fehler');
                flash(t('%d Anmeldungen importiert, %d Duplikate übersprungen', $ok, $dup) . ($errs ? ', ' . count($errs) . (' ' . t('Hinweise/Fehler.')) : '.'), $errs ? 'err' : 'ok');
                foreach (array_slice($errs, 0, 8) as $m) flash($m, 'err');
                if (count($errs) > 8) flash((t('… und') . ' ') . (count($errs) - 8) . (' ' . t('weitere.')), 'err');
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            go('admin.php?p=entries&id=' . $id);
        case 'clubs_to_ianseo':      // fehlende Vereine aus der CSV-Liste als Countries im ianseo-Turnier anlegen
            $ev = get_event($id); if (!can_event($ev)) deny();
            $n = 0;
            foreach (q("SELECT * FROM reg_clubs")->fetchAll() as $c) {
                if (iq("SELECT 1 FROM Countries WHERE CoTournament=? AND CoCode=?", [$ev['to_id'], substr($c['code'], 0, 10)])->fetch()) continue;
                $full = club_label($c);
                ins('Countries', ['CoTournament' => $ev['to_id'], 'CoCode' => substr($c['code'], 0, 10), 'CoName' => mb_substr($full, 0, 30), 'CoNameComplete' => mb_substr($full, 0, 80)]); $n++;
            }
            flash($n . (' ' . t('fehlende Vereine in ianseo angelegt.'))); go('admin.php?p=event&id=' . $id);
        case 'take_club':
            // Verein aus der Schützenliste übernehmen / take over the club from the athlete list
            $en = $entry($id);
            $ev = get_event((int)$en['event_id']);
            if (!can_cash($ev)) deny();
            if (entry_take_club($en)) flash(t('Verein aus der Schützenliste übernommen') . ($en['en_id'] ? (' ' . t('und in ianseo aktualisiert.')) : '.'));
            else flash(t('Kein abweichender Verein in der Schützenliste gefunden.'));
            go(back_entries($ev));
        case 'take_clubs_all':
            // Alle Anmeldungen mit "Verein weicht ab" / all registrations flagged "club differs"
            $ev = get_event($id);
            if (!can_cash($ev)) deny();
            $n = 0;
            foreach (q("SELECT * FROM reg_entries WHERE event_id=? AND lic_check='verein'", [$id])->fetchAll() as $r) {
                if (entry_take_club($r)) $n++;
            }
            flash($n . (' ' . t('Verein(e) aus der Schützenliste übernommen.')));
            go('admin.php?p=entries&id=' . $id);
        case 'clubs_refresh_ianseo':
            // Vereinsnamen und Bundesländer in ianseo aktualisieren, übertragene Starter neu zuordnen
            // Update club names and states in ianseo and reassign the transferred archers
            $ev = get_event($id);
            if (!can_event($ev)) deny();
            $to = (int)$ev['to_id'];
            $new = $renamed = $updated = 0;
            $errs = [];
            foreach (q("SELECT * FROM reg_clubs")->fetchAll() as $c) {
                $code = substr($c['code'], 0, 10);
                $full = club_label($c);
                $short = mb_substr($full, 0, 30);
                $long = mb_substr($full, 0, 80);
                $co = iq("SELECT CoId,CoName,CoNameComplete FROM Countries WHERE CoTournament=? AND CoCode=? LIMIT 1", [$to, $code])->fetch();
                if (!$co) {
                    ins('Countries', ['CoTournament' => $to, 'CoCode' => $code, 'CoName' => $short, 'CoNameComplete' => $long]);
                    $new++;
                } elseif ($co['CoName'] !== $short || $co['CoNameComplete'] !== $long) {
                    iq("UPDATE Countries SET CoName=?,CoNameComplete=? WHERE CoId=? AND CoTournament=?", [$short, $long, $co['CoId'], $to]);
                    $renamed++;
                }
            }
            // Mannschaftsnamen in ianseo nachziehen / update team names in ianseo
            foreach (q("SELECT * FROM reg_teams WHERE event_id=? AND seq IS NOT NULL", [$id])->fetchAll() as $tm) {
                $label = team_label($tm, (int)$tm['seq']);
                $co = iq("SELECT CoId,CoName,CoNameComplete FROM Countries WHERE CoTournament=? AND CoCode=? LIMIT 1", [$to, team_code((int)$tm['seq'])])->fetch();
                if ($co && ($co['CoName'] !== mb_substr($label, 0, 30) || $co['CoNameComplete'] !== mb_substr($label, 0, 80))) {
                    iq("UPDATE Countries SET CoName=?,CoNameComplete=? WHERE CoId=? AND CoTournament=?", [mb_substr($label, 0, 30), mb_substr($label, 0, 80), $co['CoId'], $to]);
                    $renamed++;
                }
            }
            foreach (q("SELECT * FROM reg_entries WHERE event_id=? AND en_id IS NOT NULL", [$id])->fetchAll() as $e) {
                try {
                    ianseo_update($to, $e);
                    $updated++;
                } catch (Throwable $x) {
                    $errs[] = $e['lastname'] . ' ' . $e['firstname'] . ': ' . $x->getMessage();
                }
            }
            $m = t('ianseo aktualisiert: %d Vereine neu angelegt, %d umbenannt, %d Starter neu zugeordnet (Verein und Bundesland).', $new, $renamed, $updated);
            log_event('abgleich', $id, null, $m . ($errs ? ' Fehler: ' . count($errs) : ''));
            $note = $errs ? ' ' . t('Fehler bei %d Starter(n).', count($errs)) : '';
            flash($m . $note . (' ' . t('Falls schon gewertet wurde: Ranglisten in ianseo neu berechnen.')), $errs ? 'err' : 'ok');
            foreach (array_slice($errs, 0, 5) as $x) flash($x, 'err');
            go('admin.php?p=event&id=' . $id);
        case 'athlete_sync':
            $ev = get_event($id); if (!can_cash($ev)) deny();
            $msg = athlete_sync_event($id); log_event('abgleich', $id, null, $msg); flash($msg);
            [$gone, $gm] = remove_unlisted($ev);
            if ($gone) flash(t('%d Starter nicht mehr in der Schützenliste: aus ianseo entfernt.', $gone));
            $report($gm);
            [$qn, $qm] = qual_refresh($ev);
            if ($qn) flash(t('%d Nachweis(e) automatisch bestätigt.', $qn));
            $report($qm); go('admin.php?p=entries&id=' . $id);
        case 'toggle_event':
            $ev = get_event($id);
            if (!can_event($ev)) deny();
            // Wartet der Anmeldestart noch, heißt "öffnen" jetzt öffnen und den Anmeldestart entfernen
            // If the start date is still ahead, "open" means open now and remove the start date
            $waiting = event_starts_later($ev);
            $open = ($ev['is_open'] && !$waiting) ? 0 : 1;
            $sql = "UPDATE reg_events SET is_open=?, auto_open=0" . ($open && $waiting ? ", reg_start=NULL" : "") . " WHERE id=?";
            q($sql, [$open, $id]);
            log_event($open ? 'turnier_auf' : 'turnier_zu', $id, null, $ev['title']);
            if (!$open) $msg = t('Anmeldung für das Turnier geschlossen.');
            else $msg = t('Anmeldung für das Turnier geöffnet.') . ($waiting ? ' ' . t('Der Anmeldestart (%s) wurde entfernt.', fmt_date($ev['reg_start'])) : '');
            flash($msg);
            go(($_POST['back'] ?? '') === 'entries' ? 'admin.php?p=entries&id=' . $id : 'admin.php');
        case 'toggle_session':
            $sx = q("SELECT * FROM reg_sessions WHERE id=?", [$id])->fetch(); if (!$sx) go('admin.php');
            $ev = get_event((int)$sx['event_id']); if (!can_event($ev)) deny();
            q("UPDATE reg_sessions SET closed=? WHERE id=?", [$sx['closed'] ? 0 : 1, $id]); log_event($sx['closed'] ? 'durchgang_auf' : 'durchgang_zu', (int)$ev['id'], null, 'Durchgang ' . $sx['no'] . ($sx['name'] ? ' – ' . $sx['name'] : ''));
            flash($sx['closed'] ? t('Durchgang %d: Anmeldung geöffnet.', $sx['no']) : t('Durchgang %d: Anmeldung geschlossen.', $sx['no'])); go('admin.php?p=entries&id=' . $ev['id']);
        case 'save_athlete':
            if (!is_admin()) deny();
            $orig = trim((string)($_POST['orig'] ?? '')); $lic = trim((string)($_POST['license'] ?? '')); $ln = trim((string)($_POST['lastname'] ?? '')); $fn = trim((string)($_POST['firstname'] ?? '')); $cc = trim((string)($_POST['club_code'] ?? ''));
            $back = 'admin.php?p=athlete' . ($orig !== '' ? '&l=' . rawurlencode($orig) : '');
            if ($lic === '' || $ln === '' || $fn === '') { flash(t('Lizenznummer, Vorname und Nachname sind Pflicht.'), 'err'); go($back); }
            if (($orig === '' || $lic !== $orig) && athlete_by_license($lic)) { flash(t('Diese Lizenznummer existiert bereits.'), 'err'); go($back); }
            if ($cc !== '' && !club_by_code($cc)) { flash(t('Verein unbekannt – bitte aus der Liste wählen.'), 'err'); go($back); }
            $sxv = ($_POST['sex'] ?? '') === '' ? null : ((int)$_POST['sex'] ? 1 : 0);
            $cls = mb_substr(implode(',', split_classes((string)($_POST['classes'] ?? ''))), 0, 100);
            if ($orig === '') q("INSERT INTO reg_athletes (license,lastname,firstname,club_code,sex) VALUES (?,?,?,?,?)", [mb_substr($lic, 0, 25), mb_substr($ln, 0, 60), mb_substr($fn, 0, 60), $cc, $sxv]);
            else q("UPDATE reg_athletes SET license=?,lastname=?,firstname=?,club_code=?,sex=? WHERE license=?", [mb_substr($lic, 0, 25), mb_substr($ln, 0, 60), mb_substr($fn, 0, 60), $cc, $sxv, $orig]);
            q("UPDATE reg_athletes SET classes=? WHERE license=?", [$cls, mb_substr($lic, 0, 25)]);
            flash(t('Schütze gespeichert.')); go('admin.php?p=master&q=' . rawurlencode($lic));
        case 'del_athlete':
            if (!is_admin()) deny();
            q("DELETE FROM reg_athletes WHERE license=?", [trim((string)($_POST['orig'] ?? ''))]); flash(t('Schütze gelöscht.')); go('admin.php?p=master');
        case 'set_api':
            if (!is_admin()) deny();
            $old = api_cfg(); $g = fn(string $k) => trim((string)($_POST[$k] ?? ''));
            foreach (['a_base', 'a_token'] as $u) if ($g($u) !== '' && !preg_match('~^https://~i', $g($u))) { flash(t('Die Adressen der Schnittstelle müssen mit https:// beginnen.'), 'err'); go('admin.php?p=settings&open=api'); }
            $cfg = ['enabled' => isset($_POST['a_on']), 'base' => rtrim($g('a_base'), '/'), 'token_url' => $g('a_token'), 'auth' => $g('a_auth') === 'basic' ? 'basic' : 'form', 'client_id' => $g('a_id'),
                'secret' => enc($g('a_secret') !== '' ? (string)$_POST['a_secret'] : (string)$old['secret']), 'path' => $g('a_path'), 'method' => $g('a_method') === 'POST' ? 'POST' : 'GET', 'param' => $g('a_param'),
                'found_key' => $g('a_found'), 'first_key' => $g('a_first'), 'last_key' => $g('a_last'), 'club_code_key' => $g('a_cc'), 'club_name_key' => $g('a_cn'), 'sex_key' => $g('a_sex'), 'classes_key' => $g('a_kl'), 'check_club' => isset($_POST['a_club'])];
            set_setting('api_config', json_encode($cfg, JSON_UNESCAPED_UNICODE)); set_setting('api_token', ''); set_setting('api_token_exp', '0');
            q("DELETE FROM reg_api_cache"); flash(t('Einstellungen der Lizenz-Schnittstelle gespeichert. Mit dem Test prüfen.')); go('admin.php?p=settings&open=api');
        case 'api_test':
            if (!is_admin()) deny();
            $lic = trim((string)($_POST['lic'] ?? '')); $c = api_cfg(); $res = ['token' => '', 'status' => 0, 'error' => '', 'map' => null, 'raw' => ''];
            if (!api_enabled()) $res['token'] = t('Schnittstelle nicht aktiv oder unvollständig (Basis-URL mit https, Client-ID und Geheimnis nötig).');
            else {
                $t = api_token(true); $res['token'] = $t['token'] ? t('OK (Token erhalten)') : $t['error'];
                if ($t['token'] && $lic !== '') {
                    $r = api_call($c['path'], [$c['param'] => $lic]);
                    $pretty = is_array($r['json']) ? json_encode($r['json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $r['raw'];
                    $res = array_merge($res, ['status' => $r['status'], 'error' => $r['error'], 'raw' => mb_substr((string)$pretty, 0, 4000), 'map' => is_array($r['json']) ? api_map($r['json'], $c) : null]);
                }
            }
            $_SESSION['api_test'] = $res; go('admin.php?p=settings&open=api');
        case 'mail_tpl_test':
            $ev = get_event($id); if (!can_event($ev)) deny();
            $me = q("SELECT email FROM reg_users WHERE id=?", [uid()])->fetch();
            if (!$me || $me['email'] === '') { flash(t('In deinem Konto ist keine E-Mail-Adresse hinterlegt (Mein Konto).'), 'err'); go('admin.php?p=event&id=' . $id); }
            $lang = ($_POST['lang'] ?? 'de') === 'en' ? 'en' : 'de'; $kind = ($_POST['kind'] ?? 'reg') === 'ok' ? 'ok' : 'reg';
            $e = ['firstname' => 'Max', 'lastname' => 'Mustermann', 'club' => t('BC Beispiel'), 'license' => '12345', 'division' => 'R', 'class' => 'M'];
            $sx = q("SELECT * FROM reg_sessions WHERE event_id=? ORDER BY no LIMIT 1", [$id])->fetch() ?: ['name' => '', 'no' => 1];
            [$ms, $mb] = mail_render($ev, $kind, $lang, mail_vars($ev, $e, $sx, ref_code((int)$id, 1), $lang));
            $err = send_mail($me['email'], '[Test] ' . $ms, $mb, null, (int)$id);
            flash($err ?? t('Testmail an %s gesendet.', $me['email']), $err === null ? 'ok' : 'err'); go('admin.php?p=event&id=' . $id);
        case 'event_mail':
            $ev = get_event($id); if (!can_event($ev)) deny();
            $back = 'admin.php?p=event&id=' . $id;
            if (isset($_POST['remove'])) { q("DELETE FROM reg_settings WHERE k=?", ['mail_event_' . $id]); flash(t('Eigener Mailserver entfernt. Es gilt wieder der zentrale Server.')); go($back); }
            $g = fn(string $k) => str_replace(["\r", "\n"], '', trim((string)($_POST[$k] ?? '')));
            $old = event_mail_cfg($id);
            $cfg = ['host' => $g('s_host'), 'port' => (int)($g('s_port') ?: 587), 'secure' => $g('s_secure') === 'ssl' ? 'ssl' : 'tls', 'user' => $g('s_user'), 'from' => $g('m_from'), 'from_name' => mb_substr($g('m_from_name'), 0, 100)];
            $pass = (string)($_POST['s_pass'] ?? '');
            // Gespeichertes Passwort nie an einen anderen Server oder Benutzer weiterverwenden
            if ($pass === '' && $old && $old['host'] === $cfg['host'] && $old['user'] === $cfg['user']) $pass = $old['pass'];
            if (!preg_match('/^[A-Za-z0-9.-]+$/', $cfg['host']) || !in_array($cfg['port'], [25, 465, 587, 2525], true) || !filter_var($cfg['from'], FILTER_VALIDATE_EMAIL)) {
                flash(t('Bitte Server, Port (25, 465, 587 oder 2525) und eine gültige Absender-Adresse eintragen.'), 'err'); go($back);
            }
            if ($cfg['user'] !== '' && $pass === '') { flash(t('Bitte das Passwort eingeben (nötig bei neuem Server oder Benutzer).'), 'err'); go($back); }
            if (!function_exists('openssl_encrypt')) { flash(t('Ohne die PHP-Erweiterung openssl kann das Passwort nicht verschlüsselt werden.'), 'err'); go($back); }
            set_setting('mail_event_' . $id, json_encode(['pass' => enc($pass)] + $cfg, JSON_UNESCAPED_UNICODE));
            if (!isset($_POST['test'])) { flash(t('Mailserver für dieses Turnier gespeichert.')); go($back); }
            $me = q("SELECT email FROM reg_users WHERE id=?", [uid()])->fetch();
            if (!$me || !filter_var($me['email'], FILTER_VALIDATE_EMAIL)) { flash(t('In deinem Konto ist keine E-Mail-Adresse hinterlegt (Mein Konto).'), 'err'); go($back); }
            try { event_smtp_send(['pass' => $pass] + $cfg, $me['email'], t('Testmail Anmeldeplattform'), t('Dies ist eine Testmail der Anmeldeplattform.')); flash(t('Gespeichert. Testmail an %s gesendet.', $me['email'])); }
            catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            go($back);
        case 'set_sql':
            if (!is_admin()) deny();
            $old = sql_cfg(); $g = fn(string $k) => trim((string)($_POST[$k] ?? ''));
            foreach (['s_table', 's_lic', 's_first', 's_last', 's_cc', 's_cn', 's_sex', 's_kl', 's_valid'] as $k)
                if ($g($k) !== '' && !sql_ident_ok($g($k))) { flash(t('Tabellen- und Spaltennamen dürfen nur Buchstaben, Ziffern und _ enthalten (optional Schema.Tabelle).'), 'err'); go('admin.php?p=settings&open=sql'); }
            $cfg = ['enabled' => isset($_POST['s_on']), 'driver' => in_array($g('s_driver'), sql_drivers(), true) ? $g('s_driver') : ($old['driver'] ?: 'mysql'), 'host' => $g('s_host'), 'port' => preg_replace('/\D/', '', $g('s_port')), 'db' => $g('s_db'), 'user' => $g('s_user'),
                'pass' => enc($g('s_pass') !== '' ? (string)$_POST['s_pass'] : (string)$old['pass']), 'table' => $g('s_table'), 'license_col' => $g('s_lic'), 'first_col' => $g('s_first'), 'last_col' => $g('s_last'),
                'club_code_col' => $g('s_cc'), 'club_name_col' => $g('s_cn'), 'sex_col' => $g('s_sex'), 'classes_col' => $g('s_kl'), 'valid_col' => $g('s_valid'), 'check_club' => isset($_POST['s_club'])];
            set_setting('sql_config', json_encode($cfg, JSON_UNESCAPED_UNICODE)); flash(t('Einstellungen der SQL-Abfrage gespeichert. Mit dem Test prüfen.')); go('admin.php?p=settings&open=sql');
        case 'sql_test':
            if (!is_admin()) deny();
            $lic = trim((string)($_POST['lic'] ?? '')); $res = ['conn' => '', 'result' => null];
            if (!sql_enabled()) $res['conn'] = t('SQL-Abfrage nicht aktiv oder unvollständig (Typ, Server, Datenbank, Benutzer, Tabelle und Lizenz-Spalte nötig).');
            else try {
                sql_pdo(sql_cfg())->query('SELECT 1'); $res['conn'] = t('Verbindung OK');
                if ($lic !== '') $res['result'] = sql_licence_lookup($lic);
            } catch (Throwable $x) { $res['conn'] = (t('Verbindung fehlgeschlagen:') . ' ') . $x->getMessage(); }
            $_SESSION['sql_test'] = $res; go('admin.php?p=settings&open=sql');
        case 'backup':
            if (!is_admin()) deny();
            @set_time_limit(300);
            $name = 'backup-anmeldung-' . date('Ymd-His');
            $sql = tempnam(sys_get_temp_dir(), 'bak');
            backup_sql($sql);
            $out = $sql; $ext = 'sql'; $type = 'application/sql';
            if (class_exists('ZipArchive')) {                    // ZIP: Datenbank + hochgeladene Logos und PDF
                $out = tempnam(sys_get_temp_dir(), 'zip'); $ext = 'zip'; $type = 'application/zip';
                $zip = new ZipArchive(); $zip->open($out, ZipArchive::OVERWRITE);
                $zip->addFile($sql, 'datenbank.sql');
                foreach (glob(__DIR__ . '/uploads/*') ?: [] as $u) if (is_file($u)) $zip->addFile($u, 'uploads/' . basename($u));
                $zip->close();
            }
            log_event('backup', null, null, $name . '.' . $ext);
            header('Content-Type: ' . $type);
            header('Content-Disposition: attachment; filename="' . $name . '.' . $ext . '"');
            header('Content-Length: ' . filesize($out));
            header('Cache-Control: no-store');
            readfile($out);
            @unlink($sql); if ($out !== $sql) @unlink($out);
            exit;
        case 'restore':
            if (!is_admin()) deny();
            @set_time_limit(300);
            try {
                if (empty($_POST['confirm'])) throw new RuntimeException(t('Bitte bestätigen, dass die vorhandenen Daten ersetzt werden sollen.'));
                $up = $_FILES['backup'] ?? [];
                if (($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) throw new RuntimeException(t('Bitte eine Backup-Datei auswählen (Upload-Fehler %s, ggf. Limit upload_max_filesize).', $up['error'] ?? '?'));
                $r = restore_backup($up['tmp_name']);
                log_event('restore', null, null, (string)($up['name'] ?? ''));
                $_SESSION = [];                                         // Benutzer können sich geändert haben: neu anmelden
                flash(t('Backup eingespielt: %d Datensätze, %d Dateien. ianseo: %d Verknüpfungen gelöst, %d neu hergestellt. Bitte neu anmelden, die Anmeldungen prüfen und dann je Turnier „Mit ianseo abgleichen“.', $r['rows'], $r['files'], $r['unlinked'], $r['linked']));
                go('admin.php');
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); go('admin.php?p=settings&open=backup'); }
        case 'set_source':
            if (!is_admin()) deny();
            $u = trim((string)($_POST['source_url'] ?? ''));
            if ($u !== '' && !preg_match('#^https?://#i', $u)) flash(t('Quellcode-Link muss mit http:// oder https:// beginnen.'), 'err'); else { set_setting('source_url', $u); flash(t('Gespeichert.')); }
            go('admin.php?p=settings&open=source');
        case 'set_general':
            if (!is_admin()) deny();
            // Seitentitel ist optional, leer = nur das Logo in der Kopfzeile / page title is optional, empty = only the logo in the header
            $title = trim((string)($_POST['site_title'] ?? ''));
            set_setting('site_title', mb_substr($title, 0, 100));
            set_setting('site_title_hide', $title === '' ? '1' : '0');
            flash(t('Gespeichert.')); go('admin.php?p=settings&open=general');
        case 'set_features':
            if (!is_admin()) deny();
            if (in_array($_POST['lic_source'] ?? '', ['local', 'sql', 'api'], true)) set_setting('lic_source', $_POST['lic_source']);
            set_setting('autofill', isset($_POST['autofill']) ? '1' : '0'); set_setting('media_required', isset($_POST['media_required']) ? '1' : '0');
            flash(t('Gespeichert.')); go('admin.php?p=settings&open=features');
        case 'set_legal':
            if (!is_admin()) deny();
            foreach (['impressum' => 20000, 'privacy_text' => 30000] as $k => $max) set_setting($k, mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max));
            flash(t('Gespeichert.')); go('admin.php?p=settings&open=legal');
        case 'set_mail':
            if (!is_admin()) deny();
            $old = mail_cfg(); $g = fn(string $k) => trim((string)($_POST[$k] ?? ''));
            $sec = fn(string $v, string $d) => in_array($v, ['tls', 'ssl', 'none'], true) ? ($v === 'none' ? '' : $v) : $d;
            $cfg = ['enabled' => isset($_POST['m_on']), 'driver' => $g('m_driver') === 'mail' ? 'mail' : 'smtp', 'from' => $g('m_from'), 'from_name' => $g('m_from_name'), 'fallback_mail' => isset($_POST['m_fallback']),
                'smtp' => ['host' => $g('s_host'), 'port' => (int)($g('s_port') ?: 587), 'secure' => $sec($g('s_secure'), 'tls'), 'user' => $g('s_user'), 'pass' => enc($g('s_pass') !== '' ? (string)$_POST['s_pass'] : (string)($old['smtp']['pass'] ?? ''))],
                'imap' => ['enabled' => isset($_POST['i_on']), 'host' => $g('i_host'), 'port' => (int)($g('i_port') ?: 993), 'secure' => $sec($g('i_secure'), 'ssl'), 'user' => $g('i_user'), 'pass' => enc($g('i_pass') !== '' ? (string)$_POST['i_pass'] : (string)($old['imap']['pass'] ?? '')), 'folder' => $g('i_folder') ?: 'Sent']];
            if ($cfg['enabled'] && !filter_var($cfg['from'], FILTER_VALIDATE_EMAIL)) { flash(t('Bitte eine gültige Absender-Adresse eintragen.'), 'err'); go('admin.php?p=settings&open=mail'); }
            if ($cfg['enabled'] && $cfg['driver'] === 'smtp' && $cfg['smtp']['host'] === '') { flash(t('Bitte den SMTP-Server eintragen (oder PHP mail() wählen).'), 'err'); go('admin.php?p=settings&open=mail'); }
            set_setting('mail_config', json_encode($cfg, JSON_UNESCAPED_UNICODE)); flash(t('Mail-Einstellungen gespeichert. Mit der Testmail prüfen.')); go('admin.php?p=settings&open=mail');
        case 'set_logo':
            if (!is_admin()) deny();
            try {
                if (!empty($_POST['rm_logo'])) { delete_upload(setting('logo')); set_setting('logo', ''); flash(t('Logo entfernt.')); }
                elseif (($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { $new = save_upload($_FILES['logo'], 'logo'); delete_upload(setting('logo')); set_setting('logo', $new); flash(t('Logo gespeichert.')); }
            } catch (Throwable $x) { flash($x->getMessage(), 'err'); }
            go('admin.php?p=settings&open=general');
        case 'mailtest':
            if (!is_admin()) deny();
            $err = send_mail(trim((string)($_POST['to'] ?? '')), t('Testmail Anmeldeplattform'), t('Dies ist eine Testmail der Anmeldeplattform.'));
            flash($err ?? t('Testmail wurde versendet.'), $err === null ? 'ok' : 'err'); go('admin.php?p=settings&open=mail');
    }
    go('admin.php');
}

// ---- CSV-Export ---------------------------------------------------------------
if ($p === 'csv') {
    $ev = get_event((int)($_GET['id'] ?? 0)); if (!can_view($ev)) deny();
    $status = statuses((int)$ev['id']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="anmeldungen-turnier' . $ev['id'] . '-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    $cell = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : $v;      // CSV-Injection vermeiden
    fputcsv($o, array_merge(['Referenz', 'Status', 'Durchgang', 'Nachname', 'Vorname', 'Geschlecht', 'Geburtsdatum', 'Verein', 'Vereinsnummer', 'Land', 'Lizenz', 'E-Mail', 'Bogenklasse', 'Altersklasse', 'Bezahlt', 'Bezahlt am', 'Nachweis-Typ', 'Turnier 1', 'Turnier 2', 'Turnier 3', 'ÖM-Jahr', 'ÖM-Turnier', 'Angemeldet am', 'Zustimmung Datenschutz am', 'Zustimmung Foto/Film', 'Rollstuhl', 'Betrag'], is_team_event($ev) ? ['Mannschaft'] : [], array_column(extra_defs($ev), 0)), ';', '"', '');
    $csvTeams = is_team_event($ev) ? array_column(q("SELECT * FROM reg_teams WHERE event_id=?", [$ev['id']])->fetchAll(), null, 'id') : [];
    foreach (filter_entries($ev, event_entries($ev), entry_filter_params($_GET)) as $r)
        fputcsv($o, array_map($cell, array_merge([ref_code((int)$ev['id'], (int)$r['id']), $status[$r['id']] ?? '', $r['no'], $r['lastname'], $r['firstname'], $r['sex'] ? 'W' : 'M', dob_val($r['dob']), $r['club'], $r['club_code'], $r['country'], $r['license'], $r['email'],
            $r['division'], $r['class'], $r['paid'] ? 'ja' : 'nein', $r['paid_at'], $r['qtype'], $r['q1'], $r['q2'], $r['q3'], $r['qy'], $r['qe'], $r['created'], $r['consent_at'], $r['consent_media'] ? 'ja' : 'nein', $r['wheelchair'] ? 'ja' : 'nein', number_format(entry_amount($ev, $r), 2, ',', '')], is_team_event($ev) ? [$csvTeams[$r['team_id']]['name'] ?? ''] : [], array_map(fn($d) => extra_vals($r)[$d[0]] ?? '', extra_defs($ev)))), ';', '"', '');
    exit;
}
// ---- Ergebnisliste als ODS / result list as ODS ----
if ($p === 'resods') {
    $ev = get_event((int)($_GET['id'] ?? 0));
    if (!can_event($ev)) deny();
    if (!class_exists('ZipArchive')) { flash('Für den ODS-Export wird die PHP-Erweiterung zip benötigt.', 'err'); go('admin.php?p=entries&id=' . $ev['id']); }
    require __DIR__ . '/ods.php';
    try { $file = ods_build(res_meta($ev), res_sheets((int)$ev['to_id'])); }
    catch (Throwable $x) { error_log('[anmeldung] ' . $x); flash('Die Ergebnisse konnten nicht aus ianseo gelesen werden.', 'err'); go('admin.php?p=entries&id=' . $ev['id']); }
    header('Content-Type: application/vnd.oasis.opendocument.spreadsheet');
    header('Content-Disposition: attachment; filename="ergebnisliste-turnier' . $ev['id'] . '-' . date('Ymd') . '.ods"');
    header('Content-Length: ' . strlen($file));
    echo $file;
    exit;
}
// ---- Statistik als CSV / statistics as CSV ----
if ($p === 'statscsv') {
    $ev = get_event((int)($_GET['id'] ?? 0));
    if (!can_view($ev)) deny();
    [$st, $opt, $sessions, $srows] = stats_data($ev, entry_filter_params($_GET));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="statistik-turnier' . $ev['id'] . '-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    // Zellen mit = + - @ am Anfang entschärfen (CSV-Injection) / defuse cells starting with = + - @ (CSV injection)
    $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : $v;
    $put = function (array $cells) use ($out, $safe) {
        fputcsv($out, array_map($safe, $cells), ';', '"', '');
    };
    $line = fn(string $what, string $session, string $div, string $cls, array $c) =>
        $put([$what, $session, $div, $cls, $c['n'], $c['paid'], $c['open'], $c['starter'], $c['wait']]);
    $put([t('Auswertung'), t('Durchgang'), t('Bogenklasse'), t('Altersklasse'), t('Anmeldungen'), t('Bezahlt'), t('Nicht bezahlt'), 'Starter', 'Warteliste']);
    $line(t('Gesamt'), '', '', '', $st['total']);
    foreach ($sessions as $x) {
        if (!isset($st['ses'][$x['id']])) continue;
        $line(t('Durchgang'), $x['no'] . ($x['name'] !== '' ? ' – ' . $x['name'] : ''), '', '', $st['ses'][$x['id']]);
    }
    $divKeys = stat_keys(array_keys($st['div']), $opt['div']);
    $clsKeys = stat_keys(array_keys($st['cls']), $opt['cls']);
    foreach ($divKeys as $d) $line(t('Bogenklasse'), '', stat_label($d, $opt['div']), '', $st['div'][$d]);
    foreach ($clsKeys as $c) $line(t('Altersklasse'), '', '', stat_label($c, $opt['cls']), $st['cls'][$c]);
    foreach ($divKeys as $d) {
        foreach (stat_keys(array_keys($st['combo'][$d]), $opt['cls']) as $c) {
            $line(t('Kombination'), '', stat_label($d, $opt['div']), stat_label($c, $opt['cls']), $st['combo'][$d][$c]);
        }
    }
    [$xf, $sum] = extra_stats($ev, $srows);
    if ($xf) {
        $put([]); $put([t('Sonderangaben'), t('Auswahl'), t('Anzahl'), t('Bezahlt'), t('Nicht bezahlt')]);
        foreach ($xf as $label => $vals) foreach ($vals as $v => $c) $put([$label, (string)$v, $c['n'], $c['paid'], $c['n'] - $c['paid']]);
    }
    if (fees_used($ev)) {
        $put([]); $put([t('Beträge'), t('Gesamt'), t('Bezahlt'), t('Offen')]);
        $put(['EUR', number_format($sum['all'], 2, ',', ''), number_format($sum['paid'], 2, ',', ''), number_format($sum['open'], 2, ',', '')]);
    }
    exit;
}
$nav = ('<a href="admin.php">' . t('Turniere') . '</a><a href="admin.php?p=log">' . t('Protokoll') . '</a>') . (is_admin() ? ('<a href="admin.php?p=users">' . t('Benutzer') . '</a><a href="admin.php?p=master">' . t('Stammdaten') . '</a><a href="admin.php?p=settings">' . t('Einstellungen') . '</a><a href="admin.php?p=check">' . t('Schema-Check') . '</a><a href="diag.php">' . t('Diagnose') . '</a>') : '')
     . '<a href="admin.php?p=user&id=' . uid() . ('">' . t('Mein Konto') . '</a><a href="index.php">' . t('Öffentliche Seite') . '</a><a href="admin.php?p=logout">' . t('Logout (')) . e($_SESSION['un']) . ', ' . e(t(ROLES[role()] ?? '')) . ')</a>';
if ($p === 'logcsv') {
    [$evs, $fe, $fa, $fq, $w, $par] = log_scope();
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="protokoll-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Zeit', 'Turnier', 'Aktion', 'Wer', 'Details'], ';', '"', '');
    foreach (q("SELECT l.*, e.title FROM reg_log l LEFT JOIN reg_events e ON e.id=l.event_id $w ORDER BY l.id DESC LIMIT 5000", $par) as $r)
        fputcsv($o, array_map(fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : $v, [$r['ts'], $r['title'] ?? '', (isset(LOG_ACTIONS[$r['action']]) ? t(LOG_ACTIONS[$r['action']]) : $r['action']), $r['actor'], $r['details']]), ';', '"', '');
    exit;
}
$navKey = in_array($p, ['events', 'event', 'entries', 'edit', 'stats', 'mail'], true) ? '' : ($p === 'athlete' ? 'master' : $p);               // aktuelle Seite im Menü hervorheben
$nav = $navKey === '' ? preg_replace('~<a href="admin\.php">~', '<a class="on" href="admin.php">', $nav, 1)
     : preg_replace('~<a href="admin\.php\?p=' . preg_quote($navKey, '~') . '([&"])~', '<a class="on" href="admin.php?p=' . $navKey . '$1', $nav, 1);
page_head(t('Backend'), $nav);
try {

// Button oben auf allen Turnierseiten / back button on top of all tournament pages
if (in_array($p, ['event', 'entries', 'edit', 'stats', 'mail', 'log'], true) && ($bid = (int)($_GET['id'] ?? 0))) {
    $to = 'admin.php';                                                   // Einstellungen und Anmeldungen -> Turnierliste
    if ($p === 'edit') {
        $bid = (int)q("SELECT event_id FROM reg_entries WHERE id=?", [$bid])->fetchColumn();
        $bq = entry_filter_query(entry_filter_params((function () { parse_str((string)($_GET['ret'] ?? ''), $a); return $a; })()));
        $to = 'admin.php?p=entries&id=' . $bid . ($bq !== '' ? '&' . $bq : '');
    } elseif (in_array($p, ['stats', 'mail', 'log'], true)) $to = 'admin.php?p=entries&id=' . $bid;
    echo '<p><a class="btn ghost" href="' . e($to) . '">' . t('Zurück zur Übersicht') . '</a></p>';
}

// ---- Turnierliste -----------------------------------------------------------
if ($p === 'events') {
    $sql = "SELECT v.*,u.username,u.fullname FROM reg_events v LEFT JOIN reg_users u ON u.id=v.owner_id";
    if (role() === 'orga') $rows = q("$sql WHERE v.owner_id=? ORDER BY v.id DESC", [uid()])->fetchAll();
    elseif (role() === 'turnierorga') $rows = q("$sql WHERE v.id IN (SELECT event_id FROM reg_event_orga WHERE user_id=?) ORDER BY v.id DESC", [uid()])->fetchAll();
    elseif (role() === 'auswerter') $rows = q("$sql WHERE v.owner_id=? OR v.id IN (SELECT event_id FROM reg_event_scorers WHERE user_id=?) ORDER BY v.id DESC", [uid(), uid()])->fetchAll();
    elseif (role() === 'kassier') $rows = q("$sql WHERE v.id IN (SELECT event_id FROM reg_event_users WHERE user_id=?) ORDER BY v.id DESC", [uid()])->fetchAll();
    else $rows = q("$sql ORDER BY v.id DESC")->fetchAll();
    $rows = sort_events_by_date($rows);
    echo ('<h2>' . t('Turniere') . '</h2><div class="box scroll"><table><thead><tr><th>' . t('Code') . '</th><th>' . t('Titel') . '</th><th>' . t('Status') . '</th><th>' . t('Organisationsleitung') . '</th><th></th></tr></thead><tbody>');
    if (!$rows) echo ('<tr><td colspan="5" class="empty">' . t('Keine Turniere')) . (in_array(role(), ['kassier', 'auswerter', 'turnierorga'], true) ? (' ' . t('zugewiesen')) : '') . '.</td></tr>';
    foreach ($rows as $r) {
        $code = (string)iq("SELECT ToCode FROM Tournament WHERE ToId=?", [$r['to_id']])->fetchColumn();
        echo '<tr><td>' . e($code !== '' ? $code : '–') . '</td><td>' . e($r['title']) . kind_tag($r) . '</td><td><span class="tag">' . ($r['published'] ? t('öffentlich') : t('unveröffentlicht')) . '</span> <span class="tag ' . (event_is_open($r) ? 'paid' : 'open') . '">' . (event_is_open($r) ? t('Anmeldung offen') : event_state($r)) . '</span></td>'
           . '<td>' . e($r['fullname'] ?: $r['username'] ?: '–') . '</td><td><div class="acts">'
           . (can_event($r) ? '<a class="btn sm ghost" href="?p=event&id=' . $r['id'] . ('">' . t('Einstellungen') . '</a>') : '') . '<a class="btn sm ghost" href="?p=entries&id=' . $r['id'] . ('">' . t('Anmeldungen') . '</a><a class="btn sm ghost" href="?p=stats&id=') . $r['id'] . ('">' . t('Statistik') . '</a><a class="btn sm ghost" href="?p=csv&id=') . $r['id'] . ('">' . t('CSV') . '</a>') . (can_cash($r) ? '<a class="btn sm ghost" href="?p=mail&id=' . $r['id'] . ('">' . t('Rundmail') . '</a>') : '')
           . (can_event($r) ? '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="toggle_event"><input type="hidden" name="id" value="' . $r['id'] . '"><button class="sm ghost">' . (event_starts_later($r) ? t('Jetzt öffnen') : ($r['is_open'] ? t('Anmeldung schließen') : t('Anmeldung öffnen'))) . '</button></form>' : '')
           . (can_event($r) ? '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="del_event"><input type="hidden" name="id" value="' . $r['id'] . ('"><button class="sm dng" onclick="return confirm(' . jsq('Turnier samt allen Anmeldungen aus der Anmeldung entfernen? Daten in ianseo bleiben unverändert. Vorher CSV exportieren!') . ')">' . t('Entfernen') . '</button></form>') : '')
           . '</div></td></tr>';
    }
    echo '</tbody></table></div>';
    if (can_create_event()) {
        echo ('<h3>' . t('Turnieranmeldung anlegen') . '</h3><form method="post" class="stack">') . tf() . ('<input type="hidden" name="a" value="add_event"><label>' . t('ianseo-Turnier') . '<select name="to_id" required>');
        $used = array_map('intval', q("SELECT to_id FROM reg_events")->fetchAll(PDO::FETCH_COLUMN));   // getrennte Datenbanken: nicht in einer Abfrage
        foreach (iq("SELECT ToId,ToCode,ToName,ToWhenFrom FROM Tournament ORDER BY ToWhenFrom DESC") as $t)
            if (!in_array((int)$t['ToId'], $used, true)) echo '<option value="' . $t['ToId'] . '">' . e($t['ToName'] . ' (' . $t['ToCode'] . ', ' . $t['ToWhenFrom'] . ')') . '</option>';
        echo ('</select></label><label>' . t('Art') . '<select name="kind">') . implode('', array_map(fn($k) => '<option value="' . $k . '">' . e(kind_label($k)) . '</option>', EVENT_KINDS)) . ('</select></label><button class="go">' . t('Anlegen') . '</button></form>');
    }
}

// ---- Turnier-Einstellungen ---------------------------------------------------
if ($p === 'event') {
    $ev = get_event((int)($_GET['id'] ?? 0)); if (!can_event($ev)) deny();
    $o = ianseo_opts((int)$ev['to_id']);
    $ses = []; foreach (q("SELECT * FROM reg_sessions WHERE event_id=?", [$ev['id']]) as $s) $ses[$s['no']] = $s;
    $assigned = q("SELECT user_id FROM reg_event_users WHERE event_id=?", [$ev['id']])->fetchAll(PDO::FETCH_COLUMN);
    event_head($ev); ?>
    <form method="post" enctype="multipart/form-data"><?= tf() ?><input type="hidden" name="a" value="save_event"><input type="hidden" name="id" value="<?= $ev['id'] ?>">
    <h3><?= t('Grunddaten') ?></h3>
    <div class="box grid">
      <label class="wide"><?= t('Titel') ?><input name="title" value="<?= e($ev['title']) ?>" required></label>
      <label><?= t('Art') ?><select name="kind"><?php foreach (EVENT_KINDS as $k) echo '<option value="' . $k . '"' . ($ev['kind'] === $k ? ' selected' : '') . '>' . e(kind_label($k)) . '</option>'; ?></select><small class="hint"><?= t('Mannschaftsturnier: nur Mannschaftsanmeldung (Mannschaftsname + 3 Schützen mit Lizenzabgleich). Alle anderen Arten: nur Einzelanmeldung.') ?></small></label>
      <label><?= t('Disziplin (für den ÖM/ÖSTM-Nachweis)') ?><select name="qual_disc"><option value=""><?= t('automatisch erkennen') ?></option><?php foreach (QUAL_DISCS as $d) echo '<option value="' . $d . '"' . (($ev['qual_disc'] ?? '') === $d ? ' selected' : '') . '>' . $d . '</option>'; ?></select></label>
      <label><?= t('Anmeldestart (optional)') ?><input type="date" name="reg_start" value="<?= e($ev['reg_start'] ?? '') ?>"><small class="hint"><?= t('Vor diesem Tag ist keine Anmeldung möglich.') ?></small></label>
      <label><?= t('Anmeldeschluss') ?><input type="date" name="deadline" value="<?= e($ev['deadline']) ?>"><small class="hint"><?= t('Anmeldung möglich bis einschließlich 23:59 Uhr dieses Tages.') ?></small></label>
      <div class="wide checks col">
        <label class="chk"><input type="checkbox" name="is_open" <?= $ev['is_open'] ? 'checked' : '' ?>> <?= t('Anmeldung offen') ?></label>
        <label class="chk"><input type="checkbox" name="auto_open" <?= !empty($ev['auto_open']) ? 'checked' : '' ?>> <?= t('Zum Anmeldestart automatisch auf „Anmeldung offen“ schalten') ?></label>
        <label class="chk"><input type="checkbox" name="published" <?= $ev['published'] ? 'checked' : '' ?>> <?= t('Öffentlich sichtbar') ?></label>
        <label class="chk"><input type="checkbox" name="allow_nolic" <?= $ev['allow_nolic'] ? 'checked' : '' ?>> <?= t('Lizenzfreie Teilnahme möglich') ?></label>
        <label class="chk"><input type="checkbox" name="allow_foreign" <?= $ev['allow_foreign'] ? 'checked' : '' ?>> <?= t('Ausländische Schützen zulassen') ?></label>
      </div>
      <p class="info wide"><?= t('Mit Anmeldestart ist die Anmeldung erst ab diesem Tag möglich. „Automatisch auf offen schalten“ setzt „Anmeldung offen“ am Anmeldestart selbst (einmalig, ein späteres manuelles Schließen bleibt bestehen); die Option gilt, solange „Anmeldung offen“ nicht angehakt ist. Lizenzfreie Teilnahme: Haken „Keine Lizenz“ im Formular, Nummern LL1, LL2 …') ?></p>
    </div>
    <h3><?= t('Ausschreibung und Logo') ?></h3>
    <div class="box grid">
      <label><?= t('Ausschreibung hochladen (PDF, max. 10 MB)') ?><input type="file" name="doc" accept="application/pdf"></label>
      <label><?= t('Oder Link zur Ausschreibung') ?><input type="url" name="doc_url" maxlength="300" value="<?= e($ev['doc_url']) ?>" placeholder="https://…"></label>
      <?php if ($ev['doc']) { ?><label class="chk"><input type="checkbox" name="rm_doc"> <?= t('Hochgeladene Ausschreibung entfernen (') ?><a href="uploads/<?= e($ev['doc']) ?>" target="_blank" rel="noopener"><?= t('ansehen') ?></a>)</label><?php } ?>
      <p class="info wide"><?= t('Weitere Dokumente (bis zu 4, nur PDF, max. 10 MB je Datei): Der Name erscheint als Linktext auf der Turnierseite.') ?></p>
      <?php $xdocs = extra_docs($ev); for ($i = 1; $i <= 4; $i++) { $x = $xdocs[$i] ?? null; ?>
      <div class="wide xdoc">
        <label><?= t('Weiteres Dokument %d – Name', $i) ?><input name="xdoc_name[<?= $i ?>]" maxlength="80" value="<?= e($x['n'] ?? '') ?>" placeholder="<?= e(t('z. B. Startliste')) ?>"></label>
        <label><?= t('Weiteres Dokument %d – PDF', $i) ?><input type="file" name="xdoc[<?= $i ?>]" accept="application/pdf"></label>
        <?php if ($x) { ?><label class="chk"><input type="checkbox" name="xdoc_rm[<?= $i ?>]"> <?= t('Dokument entfernen (') ?><a href="uploads/<?= e($x['f']) ?>" target="_blank" rel="noopener"><?= t('ansehen') ?></a>)</label><?php } ?>
      </div>
      <?php } ?>
      <label><?= t('Turnierlogo (PNG/JPG/WebP, max. 2 MB) – erscheint neben den Turnierdaten') ?><input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
      <?php if ($ev['logo']) { ?><label class="chk"><input type="checkbox" name="rm_logo"> <?= t('Turnier-Logo entfernen') ?></label><?php } ?>
    </div>
    <h3><?= t('Verantwortliche') ?></h3>
    <div class="box grid">
      <?php if (can_set_owner($ev)) { ?><label><?= t('Organisationsleitung') ?><select name="owner_id"><option value="0">–</option>
        <?php foreach (q("SELECT id,username,fullname FROM reg_users WHERE role IN ('admin','orga') OR id=? ORDER BY fullname", [(int)$ev['owner_id']]) as $u) echo '<option value="' . $u['id'] . '"' . ($u['id'] == $ev['owner_id'] ? ' selected' : '') . '>' . e($u['fullname'] ?: $u['username']) . '</option>'; ?>
      </select></label><?php } ?>
      <div class="wide"><strong><?= t('Kassier:innen für dieses Turnier freigeben (höchstens 2)') ?></strong>
        <?php $ks = q("SELECT id,username,fullname FROM reg_users WHERE role IN ('kassier','admin') ORDER BY fullname")->fetchAll();
        if (!$ks) echo ('<span class="empty">' . t('Noch keine Benutzer mit der Rolle Kassier:in angelegt.') . '</span>');
        else echo user_selects($ks, $assigned, 'kassier', 2); ?>
      </div>
      <?php if (can_event($ev)) {
          echo assignment_box($ev, t('Turnierorganisation für dieses Turnier'),
              t('Gleiche Rechte wie die Organisationsleitung für dieses Turnier (ohne neue Turniere anzulegen). Auf der öffentlichen Seite wird nur die Organisationsleitung genannt, die Turnierorganisation nie.'),
              'turnierorga', 'reg_event_orga', 'turnierorga', 'toc');
          echo assignment_box($ev, t('Auswertung für dieses Turnier'),
              t('Gleiche Rechte wie die Organisationsleitung für dieses Turnier. Die Auswertung wird auf der öffentlichen Seite nicht angezeigt.'),
              'auswerter', 'reg_event_scorers', 'auswerter', 'awc');
      } ?>
    </div>
    <h3><?= t('Texte') ?></h3>
    <div class="box grid">
      <label class="wide"><?= t('Infotext (öffentlich)') ?><textarea name="info" rows="3"><?= e($ev['info']) ?></textarea></label>
      <label class="wide"><?= t('Verwendungszweck') ?><input name="ref_text" maxlength="200" value="<?= e($ev['ref_text']) ?>" placeholder="<?= e(t('z. B. Krampusturnier 2026 {nachname} {vorname}')) ?>"><small class="hint"><?= t('Freitext mit den Platzhaltern {ref} {vorname} {nachname}. Leer = Referenznummer.') ?></small></label>
      <label class="wide"><?= t('Zahlungsinfo') ?><textarea name="pay_info" rows="3"><?= e($ev['pay_info']) ?></textarea><small class="hint"><?= t('IBAN, Betrag … – wird nach der Anmeldung gezeigt.') ?></small></label>
      <label><?= t('Nenngeld in EUR') ?><input name="fee" maxlength="12" inputmode="decimal" value="<?= e($ev['fee']) ?>" placeholder="z. B. 25,00"><small class="hint"><?= t('Optional. Für den PayPal-Link und die Mail-Variable {nenngeld}.') ?></small></label>
      <label><?= t('PayPal.Me-Name') ?><input name="paypal_me" maxlength="80" value="<?= e($ev['paypal_me']) ?>" placeholder="<?= e(t('z. B. paypal.me/meinverein')) ?>"><small class="hint"><?= t('Optional, alternative Zahlung.') ?></small></label>
    </div>
    <h3><?= t('Nenngeld je Altersklasse (optional)') ?></h3>
    <div class="box">
      <p class="info"><?= t('Leer = allgemeines Nenngeld. 0 = kostenlos.') ?></p>
      <div class="grid"><?php $fc = fee_classes($ev); foreach ($o['cls'] as $k => $d) echo '<label>' . e($k . ' – ' . $d) . '<input name="fee_cls[' . e($k) . ']" inputmode="decimal" maxlength="12" value="' . (isset($fc[$k]) ? e(number_format((float)$fc[$k], 2, ',', '')) : '') . '"></label>'; ?></div>
    </div>
    <h3><?= t('Zusatzfelder in der Anmeldung (optional)') ?></h3>
    <div class="box">
      <p class="info"><?= t('Beispiel: Bezeichnung „Mittagessen“, Auswahl „Schnitzel, Vegetarisch, Keines“. Ohne Auswahl kann frei geschrieben werden. Die Angaben sind nicht öffentlich.') ?> <?= t('Sonderkosten: Preis mit = anhängen, z. B. „Schnitzel=12,50, Keines“.') ?></p>
      <?php $xd = extra_defs($ev); for ($i = 0; $i < 10; $i++) { [$xl, $xo, $xr, $xp] = $xd[$i] ?? ['', [], false, []];
          $xo = array_map(fn($n) => isset($xp[$n]) ? $n . '=' . number_format($xp[$n], 2, ',', '') : $n, $xo); ?>
      <div class="grid xfrow"<?= $i > count($xd) ? ' hidden' : '' ?>>
        <label><?= t('Bezeichnung') ?><input name="xf[<?= $i ?>][l]" maxlength="80" value="<?= e($xl) ?>"></label>
        <label><?= t('Auswahl (mit Komma trennen, leer = Freitext)') ?><input name="xf[<?= $i ?>][o]" maxlength="200" value="<?= e(implode(', ', $xo)) ?>"></label>
        <label><?= t('Preis bei Freitext in EUR (optional)') ?><input name="xf[<?= $i ?>][f]" inputmode="decimal" maxlength="12" value="<?= isset($xp['*']) ? e(number_format($xp['*'], 2, ',', '')) : '' ?>"></label>
        <?php if ($i) { ?><label class="chk"><input type="checkbox" name="xf[<?= $i ?>][d]" value="1" <?= !empty($xd[$i][4]) ? 'checked' : '' ?>> <?= t('Nur anzeigen, wenn im Feld davor „Ja“ gewählt ist') ?></label><?php } ?>
        <label class="chk"><input type="checkbox" name="xf[<?= $i ?>][p]" value="1" <?= $xr ? 'checked' : '' ?>> <?= t('Pflichtfeld') ?></label>
      </div>
      <?php } ?>
      <button type="button" class="sm ghost" onclick="var r=document.querySelector('.xfrow[hidden]');if(r)r.hidden=false"><?= t('+ Feld hinzufügen') ?></button>
    </div>
    <h3><?= t('Durchgänge (max. 10)') ?></h3>
    <?php $ia = iq("SELECT SesOrder FROM Session WHERE SesTournament=? AND SesType='Q' ORDER BY SesOrder", [$ev['to_id']])->fetchAll(PDO::FETCH_COLUMN); ?>
    <div class="kv"><span><?= t('In ianseo angelegte Qualifikations-Durchgänge') ?></span><div><?= $ia ? e(implode(', ', $ia)) : t('keine') ?></div></div><p class="info"><?= t('Aktiviere hier nur Nummern, die es in ianseo gibt. Ohne Haken bei den Bogenklassen sind alle zugelassen.') ?></p>
    <div class="box sesbox">
    <?php foreach (range(1, 10) as $n) { $s = $ses[$n] ?? null; $sel = $s && $s['divisions'] !== '' ? explode(',', $s['divisions']) : []; ?>
      <div class="sesrow">
        <div class="sesrow-top">
          <span class="sesnr" title="<?= e(t('Nr.')) ?>"><?= $n ?></span>
          <label class="chk sesact"><input type="checkbox" name="s[<?= $n ?>][on]" value="1" <?= $s ? 'checked' : '' ?>> <?= t('Aktiv') ?></label>
          <label class="sesname"><?= t('Bezeichnung') ?><input name="s[<?= $n ?>][name]" value="<?= e($s['name'] ?? '') ?>" placeholder="<?= e(t('z. B. Samstag Vormittag')) ?>"></label>
          <label class="sescap"><?= t('Plätze (0 = unbegrenzt)') ?><input type="number" min="0" name="s[<?= $n ?>][cap]" value="<?= e($s['capacity'] ?? 0) ?>"></label>
          <label class="sesdl"><?= t('Eigener Anmeldeschluss (optional, nur früher)') ?><input type="date" name="s[<?= $n ?>][dl]" value="<?= e($s['deadline'] ?? '') ?>"></label>
          <label class="chk sesclosed"><input type="checkbox" name="s[<?= $n ?>][closed]" value="1" <?= !empty($s['closed']) ? 'checked' : '' ?>> <?= t('Anmeldung geschlossen') ?></label>
        </div>
        <div class="sesdivs"><span class="seslbl"><?= t('Zugelassene Bogenklassen') ?></span><div class="divs"><?php foreach ($o['div'] as $k => $d) echo '<label class="chk" title="' . e($d) . '"><input type="checkbox" name="s[' . $n . '][div][]" value="' . e($k) . '"' . (in_array((string)$k, $sel, true) ? ' checked' : '') . '> ' . e($k . ' ' . $d) . '</label>'; ?></div></div>
      </div>
    <?php } ?>
    </div>
    <h3><?= t('E-Mail-Texte (optional)') ?></h3>
    <?php $tp = json_decode((string)($ev['mail_tpl'] ?? ''), true) ?: []; $tv = fn($k, $l, $f) => e($tp[$k][$l][$f] ?? ''); ?>
    <div class="box">
      <p class="info"><?= t('Leer = Standardtext. Platzhalter:') ?> <code><?= t('{vorname}') ?></code> <code><?= t('{nachname}') ?></code> <code><?= t('{name}') ?></code> <code><?= t('{turnier}') ?></code> <code><?= t('{durchgang}') ?></code> <code><?= t('{ref}') ?></code> <code><?= t('{verwendungszweck}') ?></code> <code><?= t('{zahlungsinfo}') ?></code> <code><?= t('{paypal}') ?></code> <code><?= t('{verein}') ?></code> <code><?= t('{lizenz}') ?></code> <code><?= t('{bogenklasse}') ?></code> <code><?= t('{altersklasse}') ?></code> <code><?= t('{anmeldeschluss}') ?></code> <code><?= t('{anmeldestart}') ?></code> <code><?= t('{nenngeld}') ?></code> <code><?= t('{organisation}') ?></code> <?= t('(Groß-/Kleinschreibung egal). Ist nur eine Sprache ausgefüllt, wird sie auch für die andere verwendet. Reiner Text, Zeilenumbrüche bleiben erhalten. Nach dem Speichern kannst du unten eine Testmail an dich senden.') ?></p>
      <?php foreach (['reg' => t('E-Mail nach der Anmeldung (Eingangsbestätigung)'), 'ok' => t('E-Mail bei bestätigtem Startplatz (nach Zahlungseingang)')] as $k => $lbl) { ?>
      <fieldset><legend><?= e($lbl) ?></legend><div class="grid">
        <label><?= t('Betreff (Deutsch)') ?><input name="tpl[<?= $k ?>][de][s]" maxlength="200" value="<?= $tv($k, 'de', 's') ?>" placeholder="<?= e(t('Standard: Anmeldung eingegangen: {turnier}')) ?>"></label>
        <label><?= t('Betreff (Englisch)') ?><input name="tpl[<?= $k ?>][en][s]" maxlength="200" value="<?= $tv($k, 'en', 's') ?>"></label>
        <label><?= t('Text (Deutsch)') ?><textarea rows="7" name="tpl[<?= $k ?>][de][b]"><?= $tv($k, 'de', 'b') ?></textarea></label>
        <label><?= t('Text (Englisch)') ?><textarea rows="7" name="tpl[<?= $k ?>][en][b]"><?= $tv($k, 'en', 'b') ?></textarea></label>
      </div></fieldset>
      <?php } ?>
    </div>
    <button class="go"><?= t('Speichern und mit ianseo abgleichen') ?></button></form>
    <h3><?= t('Eigener Mailserver für dieses Turnier (optional)') ?></h3>
    <?php $em = event_mail_cfg((int)$ev['id']); $ev_in = fn($k) => e($em[$k] ?? ''); ?>
    <form method="post" class="box grid"><?= tf() ?><input type="hidden" name="a" value="event_mail"><input type="hidden" name="id" value="<?= $ev['id'] ?>">
      <label><?= t('SMTP-Server') ?><input name="s_host" value="<?= $ev_in('host') ?>" placeholder="mail.gmx.net"></label>
      <label><?= t('Port') ?><input type="number" name="s_port" value="<?= e($em['port'] ?? 587) ?>"></label>
      <label><?= t('Verschlüsselung') ?><select name="s_secure"><option value="tls">STARTTLS</option><option value="ssl"<?= ($em['secure'] ?? '') === 'ssl' ? ' selected' : '' ?>>SSL/TLS</option></select></label>
      <label><?= t('Benutzername') ?><input name="s_user" value="<?= $ev_in('user') ?>" autocomplete="off"></label>
      <label><?= t('Passwort') ?><input type="password" name="s_pass" autocomplete="new-password" placeholder="<?= $em ? e(t('gespeichert – leer lassen zum Beibehalten')) : '' ?>"></label>
      <label><?= t('Absender-Adresse') ?><input type="email" name="m_from" value="<?= $ev_in('from') ?>"></label>
      <label><?= t('Absendername') ?><input name="m_from_name" value="<?= $ev_in('from_name') ?>" maxlength="100"></label>
      <div class="checks"><button><?= t('Speichern') ?></button> <button name="test" value="1"><?= t('Speichern und Testmail senden') ?></button><?php if ($em) { ?> <button name="remove" value="1" formnovalidate><?= t('Entfernen') ?></button><?php } ?></div>
      <p class="info wide"><?= t('Leer = zentraler Mailserver. Schlägt der Turnier-Server fehl, wird über den zentralen Server gesendet.') ?></p></form>
    <h3><?= t('Testmail') ?></h3>
    <form method="post" class="box grid"><?= tf() ?><input type="hidden" name="a" value="mail_tpl_test"><input type="hidden" name="id" value="<?= $ev['id'] ?>">
      <label><?= t('Testmail: Art') ?><select name="kind"><option value="reg"><?= t('Nach der Anmeldung') ?></option><option value="ok"><?= t('Startplatz bestätigt') ?></option></select></label>
      <label><?= t('Sprache') ?><select name="lang"><option value="de"><?= t('Deutsch') ?></option><option value="en"><?= t('Englisch') ?></option></select></label>
      <div class="checks"><button><?= t('Testmail an meine Adresse senden') ?></button></div><p class="info wide"><?= t('Es werden die zuletzt gespeicherten Texte mit Beispieldaten verwendet. Ohne eigenen Text erscheint der Standardtext.') ?></p></form>
    <?php $nc = (int)q("SELECT COUNT(*) FROM reg_clubs")->fetchColumn();
    if ($nc) { $have = array_flip(array_column(iq("SELECT CoCode FROM Countries WHERE CoTournament=?", [$ev['to_id']])->fetchAll(), 'CoCode')); $miss = 0;
        foreach (q("SELECT code FROM reg_clubs")->fetchAll() as $c) if (!isset($have[substr($c['code'], 0, 10)])) $miss++; ?>
    <h3><?= t('Vereine') ?></h3>
    <form method="post" class="box"><?= tf() ?><input type="hidden" name="a" value="clubs_to_ianseo"><input type="hidden" name="id" value="<?= $ev['id'] ?>">
      <div class="kv"><span><?= t('Vereinsliste') ?></span><div><?= $nc ?> <?= t('Vereine, davon fehlen') ?> <?= $miss ?> <?= t('in diesem ianseo-Turnier') ?></div></div>
      <button<?= $miss ? '' : ' disabled' ?>><?= t('Fehlende Vereine in ianseo anlegen') ?></button></form>
    <form method="post" class="box"><?= tf() ?><input type="hidden" name="a" value="clubs_refresh_ianseo"><input type="hidden" name="id" value="<?= $ev['id'] ?>">
      <p class="info"><?= t('Nach Änderungen in der Vereinsliste (Vereinsname, Bundesland): legt fehlende Vereine an, passt die Namen vorhandener Vereine im ianseo-Turnier an den Namen der Vereinsliste an und ordnet alle bereits übertragenen Starter neu zu (Verein und Bundesland). Namen, die du in ianseo von Hand geändert hast, werden dabei überschrieben.') ?></p>
      <button class="ghost" onclick="return confirm(<?= jsq('Vereine und Bundesländer in ianseo jetzt aktualisieren und alle übertragenen Starter neu zuordnen?') ?>)"><?= t('Vereine und Bundesländer in ianseo aktualisieren') ?></button></form>
    <?php } ?>
    <h3><?= t('Turnier entfernen') ?></h3>
    <form method="post" class="inl"><?= tf() ?><input type="hidden" name="a" value="del_event"><input type="hidden" name="id" value="<?= $ev['id'] ?>">
      <p class="info"><?= t('Entfernt Turnier, Durchgänge, Anmeldungen und hochgeladene Dateien aus der Anmeldeplattform. In ianseo und auf dem Server (außer den hochgeladenen Dateien dieses Turniers) wird nichts verändert.') ?> <a href="?p=csv&id=<?= $ev['id'] ?>"><?= t('Vorher CSV exportieren') ?></a>.</p>
      <button class="dng" onclick="return confirm(<?= jsq('Wirklich aus der Anmeldung entfernen?') ?>)"><?= t('Aus der Anmeldung entfernen') ?></button></form>
    <?php
}

// ---- Anmeldungen --------------------------------------------------------------
if ($p === 'entries') {
    $ev = get_event((int)($_GET['id'] ?? 0)); if (!can_view($ev)) deny();
    $cash = can_cash($ev); $oem = $ev['kind'] === 'oem';
    $status = statuses((int)$ev['id']);
    event_head($ev);
    // Filter und Suche (GET) / filter and search (GET)
    $f = entry_filter_params($_GET);
    $fq = entry_filter_query($f);
    $allRows = event_entries($ev);
    $rows = filter_entries($ev, $allRows, $f);
    // Knopf "Abweichende Vereine übernehmen" / button "take over differing clubs"
    $differ = count(array_filter($allRows, fn($x) => $x['lic_check'] === 'verein'));
    $bulkClubBtn = '';
    if ($cash && athletes_available() && $differ) {
        $ask = t('Bei %d Anmeldung(en) mit „Verein weicht ab“ den Verein aus der Schützenliste übernehmen? In ianseo bereits übertragene Starter werden mit aktualisiert.', $differ);
        $bulkClubBtn = '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="take_clubs_all"><input type="hidden" name="id" value="' . $ev['id'] . '">'
            . '<button class="sm ghost" onclick="return confirm(' . e(json_encode($ask, JSON_UNESCAPED_UNICODE)) . (')">' . t('Abweichende Vereine übernehmen (')) . $differ . ')</button></form> ';
    }
    if (can_event($ev)) {                                               // Anmeldung je Durchgang öffnen/schließen (Administrator, Organisationsleitung)
        $sx = q("SELECT * FROM reg_sessions WHERE event_id=? ORDER BY no", [$ev['id']])->fetchAll();
        $tg = fn($a, $i, $label) => '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="' . $a . '"><input type="hidden" name="id" value="' . $i . '"><input type="hidden" name="back" value="entries"><button class="sm ghost">' . $label . '</button></form>';
        echo ('<div class="box"><h4>' . t('Anmeldung öffnen / schließen') . '</h4><div class="kv"><span>' . t('Gesamtes Turnier') . '</span><div><span class="tag ') . (event_is_open($ev) ? 'paid' : 'open') . '">' . event_state($ev) . '</span> ' . $tg('toggle_event', $ev['id'], event_starts_later($ev) ? t('Jetzt öffnen') : ($ev['is_open'] ? t('Anmeldung schließen') : t('Anmeldung öffnen'))) . '</div></div>'
           . ('<div class="scroll"><table><thead><tr><th>' . t('Durchgang') . '</th><th>' . t('Anmeldung') . '</th><th></th></tr></thead><tbody>');
        foreach ($sx as $x) echo '<tr><td>' . $x['no'] . ($x['name'] ? ' – ' . e($x['name']) : '') . '</td><td><span class="tag ' . (session_is_open($ev, $x) ? 'paid' : 'open') . '">' . (session_is_open($ev, $x) ? t('offen') : (!empty($x['closed']) ? t('geschlossen') : (event_is_open($ev) ? t('geschlossen (Anmeldeschluss)') : event_state($ev)))) . '</span></td><td>' . $tg('toggle_session', $x['id'], !empty($x['closed']) ? t('Anmeldung öffnen') : t('Anmeldung schließen')) . '</td></tr>';
        echo '</tbody></table></div></div>';
    }
    if ($oem && can_verify($ev))
        echo '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="qual_auto"><input type="hidden" name="id" value="' . $ev['id'] . '"><button class="sm ghost">' . t('Nachweise automatisch prüfen') . '</button></form> ';
    echo '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="sync"><input type="hidden" name="id" value="' . $ev['id'] . ('"><button class="sm ghost">' . t('Mit ianseo abgleichen') . '</button></form> ')
       . ($cash && athletes_available() ? '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="athlete_sync"><input type="hidden" name="id" value="' . $ev['id'] . ('"><button class="sm ghost">' . t('Schützenabgleich (Lizenzen)') . '</button></form> ') : '')
       . $bulkClubBtn
       . '<a class="btn sm ghost" href="?p=csv&id=' . $ev['id'] . ($fq !== '' ? '&' . $fq : '') . ('">' . t('CSV exportieren')) . ($fq !== '' ? (' ' . t('(gefiltert)')) : '') . '</a> <a class="btn sm ghost" href="?p=stats&id=' . $ev['id'] . ('">' . t('Statistik') . '</a> ')
       . ($cash ? '<a class="btn sm ghost" href="?p=mail&id=' . $ev['id'] . ($fq !== '' ? '&' . $fq : '') . ('">' . t('Rundmail')) . ($fq !== '' ? (' ' . t('an Filterauswahl')) : '') . '</a> ' : '') . '<a class="btn sm ghost" href="?p=log&id=' . $ev['id'] . ('">' . t('Protokoll') . '</a>')
       . (can_event($ev) ? ' <a class="btn sm ghost" href="?p=resods&id=' . $ev['id'] . ('">' . t('Ergebnisliste (ODS)') . '</a>') : '')
       . ' <button type="button" class="sm ghost" id="freset">' . t('Filter zurücksetzen') . '</button>'
       . '<p class="info">' . ($fq !== '' ? count($rows) . (' ' . t('von') . ' ') . count($allRows) . (' ' . t('Anmeldungen (gefiltert)')) : count($allRows) . (' ' . t('Anmeldungen'))) . '</p>'
       . '<style>main{max-width:none}table.entries{font-size:.9em}table.entries th{white-space:normal;vertical-align:bottom}table.entries th,table.entries td{padding:.3rem .4rem}table.entries select{max-width:11rem}table.entries td.mail{overflow-wrap:anywhere;min-width:9rem}table.entries td.proof{min-width:12rem}table.entries button.sm{white-space:normal}table.entries tbody tr{background:#fff}table.entries tbody tr:nth-child(even){background:#e4e4e4}table.entries td.act{position:sticky;right:0;background:inherit;box-shadow:-3px 0 5px rgba(0,0,0,.12)}table.entries td.act>*{display:flex;margin:.15rem 0;justify-content:center}table.entries td.act button{width:100%}</style>'
       . ('<div class="box scroll"><table class="entries" data-ev="' . (int)$ev['id'] . '"><thead><tr><th>' . t('Durchgang') . '</th><th>' . t('Name') . '</th><th>' . t('Verein') . '</th><th>' . t('Lizenz') . '</th><th>' . str_replace('/', '/<br>', t('Bogen-/Altersklasse')) . '</th><th>' . t('E-Mail') . '</th>') . ($oem ? ('<th>' . t('Nachweis') . '</th>') : '') . (extra_defs($ev) ? '<th>' . t('Sonderangaben') . '</th>' : '') . (fees_used($ev) ? '<th>' . t('Betrag') . '</th>' : '') . ('<th>' . t('Status') . '</th><th>' . t('Zahlung') . '</th><th>' . t('in ianseo') . '</th>') . ($cash ? '<th></th>' : '') . '</tr></thead><tbody>';
    $sl = q("SELECT * FROM reg_sessions WHERE event_id=? ORDER BY no", [$ev['id']])->fetchAll();
    // Nachweis verifizieren dürfen nur Auswertung und Administrator / only evaluation and administrator may verify
    $canVer = can_verify($ev);
    $teams = array_column(q("SELECT * FROM reg_teams WHERE event_id=?", [$ev['id']])->fetchAll(), null, 'id');
    // "Verein weicht ab": Knopf zum Übernehmen des Vereins aus der Schützenliste (mit Rückfrage)
    // "Club differs": button to take over the club from the athlete list (with confirmation)
    $takeClub = function (array $r) use ($cash, $fq): string {
        if (!$cash || $r['lic_check'] !== 'verein' || $r['license'] === '') return '';
        $athlete = athlete_find((string)$r['license']);
        $club = $athlete ? club_by_code((string)$athlete['club_code']) : null;
        if (!$club) return '';
        $ask = t('Verein von „%s“ auf „%s“ ändern?', $r['club'], $club['name']);
        if ($r['en_id']) $ask .= (' ' . t('ianseo wird ebenfalls aktualisiert.'));
        $h = '<br><form method="post" class="inl">' . tf();
        $h .= '<input type="hidden" name="a" value="take_club"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="ret" value="' . e($fq) . '">';
        $h .= '<button class="sm ghost" onclick="return confirm(' . e(json_encode($ask, JSON_UNESCAPED_UNICODE)) . (')">' . t('Verein übernehmen:') . ' ') . e($club['name']) . '</button></form>';
        return $h;
    };
    if (!$rows) echo '<tr><td colspan="13" class="empty">' . ($allRows ? t('Keine Anmeldung entspricht dem Filter.') : t('Noch keine Anmeldungen.')) . '</td></tr>';
    foreach ($rows as $r) {
        $btn = fn($act, $v, $label, $cls = '') => '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="' . $act . '"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="v" value="' . $v . '"><input type="hidden" name="ret" value="' . e($fq) . '"><button class="sm ' . $cls . '"' . ($act === 'del_entry' ? ' onclick="return confirm(' . jsq('Wirklich löschen?') . ')"' : '') . '>' . $label . '</button></form>';
        if ($cash) {
            $mv = '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="move"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="ret" value="' . e($fq) . ('"><select name="sid" onchange="this.form.submit()" aria-label="' . e(t('Durchgang ändern')) . '">');
            foreach ($sl as $s) $mv .= '<option value="' . $s['id'] . '"' . ($s['id'] == $r['session_id'] ? ' selected' : '') . '>' . $s['no'] . ($s['name'] ? ' – ' . e($s['name']) : '') . '</option>';
            $mv .= '</select></form>';
        } else $mv = $r['no'] . ($r['sname'] ? ' – ' . e($r['sname']) : '');
        $licBtn = '';
        if ($cash && (!lic_clean($r) || !lic_ready($r))) {
            $licBtn = '<br>' . (!empty($r['lic_ok']) ? $btn('lic_ok', 0, t('bestätigt ✓ (zurücknehmen)'), 'ghost')
                : (lic_ready($r) ? $btn('lic_ok', 0, t('Lizenz zurückhalten'), 'ghost') : $btn('lic_ok', 1, t('Lizenz bestätigen'), 'go')));
        }
        // Grund für die Warteliste bei ÖM/ÖSTM / reason for the waiting list at Austrian championships
        // Mannschaft (Name und Nummer, sobald nach ianseo übertragen) / team (name and number once transferred to ianseo)
        $teamTag = '';
        if ($r['team_id'] && isset($teams[$r['team_id']])) {
            $tm = $teams[$r['team_id']];
            $teamTag = ('<br><small>' . t('Mannschaft:') . ' ') . e($tm['name']) . ($tm['seq'] ? (' ' . t('(Nr.') . ' ') . (int)$tm['seq'] . ')' : '') . '</small>';
        }
        $why = '';
        if (($status[$r['id']] ?? '') !== 'Starter') {
            if ($oem && !$r['paid'] && !$r['qual_ok']) $reason = t('Zahlung und Nachweis offen');
            elseif (!$r['paid']) $reason = t('Zahlung offen');
            elseif ($oem && !$r['qual_ok']) $reason = t('Nachweis offen');
            else $reason = t('Kapazität');
            $why = '<br><small>' . $reason . '</small>';
        }
        if ($r['paid'] && !lic_ready($r)) $why = '<br><small>' . (($r['lic_ok_by'] ?? '') === LIC_REVOKED ? t('Lizenz zurückgehalten') : t('Lizenz nicht bestätigt')) . ($oem && !$r['qual_ok'] ? ', ' . t('Nachweis offen') : '') . '</small>';
        // Zelle "Nachweis" bei ÖM/ÖSTM / "evidence" cell at Austrian championships
        $proofCell = '';
        if ($oem) {
            $missing = (int)$r['qtype'] === 3 && (string)$r['qe'] === '';
            $state = $r['qual_ok'] ? t('verifiziert') : ($missing ? t('Nachweis fehlt') : t('offen'));
            $proofCell = '<td class="proof" data-f="' . e($state) . '"><small>' . qual_html($r) . '</small><br>';
            if ($r['qual_ok']) $proofCell .= $canVer ? $btn('qual_ok', 0, t('verifiziert ✓ (zurücknehmen)'), 'ghost') : '<span class="tag paid">' . t('verifiziert') . '</span>';
            elseif (!$canVer) $proofCell .= '<span class="tag open">' . t('offen') . '</span>';
            elseif ($missing) $proofCell .= '<span class="tag open">' . t('Nachweis fehlt – bitte bearbeiten') . '</span>';
            else $proofCell .= $btn('qual_ok', 1, t('Nachweis bestätigen'), 'go');
            $proofCell .= '</td>';
        }
        echo '<tr><td data-f="' . e($r['no'] . ($r['sname'] ? ' – ' . $r['sname'] : '')) . '">' . $mv . '</td><td>' . e($r['lastname'] . ' ' . $r['firstname']) . '<br><small>' . e(dob_val($r['dob']) ?: '–') . ' · ' . ref_code((int)$ev['id'], (int)$r['id']) . '</small>' . $teamTag . (($r['note'] ?? '') !== '' ? '<br><small>✎ ' . e($r['note']) . '</small>' : '') . '</td><td>' . club_logo((string)$r['club_code']) . e($r['club'] . ($r['country'] !== '' ? ' (' . $r['country'] . ')' : '')) . '</td><td>' . e($r['license'] ?: '–') . lic_tag((string)$r['lic_check']) . $takeClub($r) . $licBtn . '</td><td data-f="' . e($r['division'] . ' / ' . $r['class']) . '">' . e($r['division'] . ' / ' . $r['class']) . '</td><td class="mail">' . e($r['email']) . '</td>'
           . $proofCell
           . (extra_defs($ev) ? '<td>' . (implode('<br>', array_map(fn($k, $v) => e($k) . ': <strong>' . e($v) . '</strong>', array_keys($x = array_filter(extra_vals($r), fn($v) => $v !== '')), $x)) ?: '–') . '</td>' : '')
           . (fees_used($ev) ? '<td>' . e(money(entry_amount($ev, $r), lang())) . '</td>' : '')
           . '<td data-f="' . t($status[$r['id']] ?? '?') . '"><span class="tag ' . (($status[$r['id']] ?? '') === 'Starter' ? 'paid' : '') . '">' . t($status[$r['id']] ?? '?') . '</span>' . $why . '</td>'
           . '<td data-f="' . ($r['paid'] ? t('bezahlt') : t('offen')) . '">' . ($cash ? ($r['paid'] ? $btn('paid', 0, t('als nicht bezahlt markieren'), 'ghost') : $btn('paid', 1, t('als bezahlt markieren'), 'go')) : ($r['paid'] ? t('bezahlt') : t('offen'))) . '</td>'
           . '<td data-f="' . ($r['en_id'] ? t('ja') : t('nein')) . '">' . ($r['en_id'] ? '<span title="EnId ' . (int)$r['en_id'] . '">' . t('ja') . '</span>' : (($status[$r['id']] ?? '') === 'Starter' ? '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="sync"><input type="hidden" name="id" value="' . $ev['id'] . '"><button class="sm go">' . t('In ianseo übernehmen') . '</button></form>' : '–')) . '</td>'
           . ($cash ? '<td class="act"><a class="btn sm ghost" href="?p=edit&id=' . $r['id'] . ($fq !== '' ? '&ret=' . rawurlencode($fq) : '') . ('">' . t('Bearbeiten') . '</a> ') . $btn('del_entry', 0, t('Löschen'), 'dng') . '</td>' : '') . '</tr>';
    }
    echo '</tbody></table></div>';
    echo <<<'HTML'
<script>(function(){var t=document.querySelector("table.entries");if(!t||!t.tBodies[0].rows.length||!t.tBodies[0].rows[0].cells[1])return;
var key="atrf"+t.dataset.ev,h=t.tHead.rows[0],r=t.tHead.insertRow(),rows=[].slice.call(t.tBodies[0].rows),f=[],saved={};
try{saved=JSON.parse(sessionStorage.getItem(key))||{}}catch(e){}
function txt(c){if(c.hasAttribute("data-f"))return c.dataset.f;var x=c.cloneNode(true);x.querySelectorAll("select,button,a,form").forEach(function(e){e.remove()});return x.textContent}
function run(){var s={};f.forEach(function(e,i){if(e&&e.value)s[i]=e.value});
rows.forEach(function(tr){tr.hidden=Object.keys(s).some(function(i){var v=txt(tr.cells[i]),q=s[i];return f[i].tagName==="SELECT"?v!==q:v.toLowerCase().indexOf(q.trim().toLowerCase())<0})});
try{sessionStorage.setItem(key,JSON.stringify(s))}catch(e){}}
[].forEach.call(h.cells,function(c,i){var th=document.createElement("th");r.appendChild(th);if(!c.textContent.trim())return;var e;
if(rows[0].cells[i].hasAttribute("data-f")){e=document.createElement("select");e.add(new Option("–",""));
rows.map(function(x){return x.cells[i].dataset.f}).filter(function(v,k,a){return v&&a.indexOf(v)===k}).sort().forEach(function(v){e.add(new Option(v,v))})}
else{e=document.createElement("input");e.type="search"}
e.setAttribute("aria-label","Filter "+c.textContent);e.style.cssText="width:100%;min-width:3.5rem;min-height:2rem;padding:.2rem .3rem";
if(saved[i]){e.value=saved[i]}e.addEventListener("input",run);e.addEventListener("change",run);th.appendChild(e);f[i]=e});
var z=document.getElementById("freset");if(z)z.addEventListener("click",function(){f.forEach(function(e){if(e)e.value=""});run()});run()})();</script>
HTML;
    if (can_event($ev) && !is_team_event($ev)) echo ('<h3>' . t('Anmeldungen importieren') . '</h3><form method="post" enctype="multipart/form-data" class="box stack">') . tf() . '<input type="hidden" name="a" value="import_entries"><input type="hidden" name="id" value="' . $ev['id'] . '">'
       . ('<p class="info">' . t('CSV im Format des Exports (Spalten u. a. Durchgang, Nachname, Vorname, Geschlecht, Geburtsdatum, Verein, Vereinsnummer, Lizenz, E-Mail, Bogenklasse, Altersklasse, Bezahlt). Der Import gilt nur für dieses Turnier, Duplikate (gleicher Name, Geburtsdatum und Durchgang) werden übersprungen, es werden keine Mails versendet. Bezahlte Starter werden mit vorhandenen ianseo-Einträgen verknüpft, sonst neu angelegt.') . '</p>')
       . ('<label>' . t('CSV-Datei') . '<input type="file" name="csv" accept=".csv,.txt,text/csv" required></label><button class="go">' . t('Importieren') . '</button></form>');
}

// ---- Anmeldung bearbeiten ----------------------------------------------------
if ($p === 'edit') {
    $r = q("SELECT * FROM reg_entries WHERE id=?", [(int)($_GET['id'] ?? 0)])->fetch() ?: exit(t('Anmeldung nicht gefunden'));
    $ev = get_event((int)$r['event_id']); if (!can_cash($ev)) deny();
    $o = ianseo_opts((int)$ev['to_id']);
    $pick = function (string $name, array $list, string $cur, array $sex = []): string {
        if (!$list) return '<input name="' . $name . '" value="' . e($cur) . '" maxlength="10" required>';
        if ($cur !== '' && !isset($list[$cur])) $list[$cur] = $cur . (' ' . t('(nicht in ianseo)'));
        $h = '<select name="' . $name . '">';
        foreach ($list as $k => $d) $h .= '<option value="' . e($k) . '" data-sex="' . (int)($sex[$k] ?? -1) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . e($k . ' – ' . $d) . '</option>';
        return $h . '</select>';
    };
    $teamField = '';
    if ($r['team_id']) {
        $tm = q("SELECT * FROM reg_teams WHERE id=?", [$r['team_id']])->fetch();
        if ($tm) $teamField = ('<label class="wide">' . t('Mannschaftsname (gilt für alle Schützen der Mannschaft)') . '<input name="team_name" maxlength="60" value="') . e($tm['name']) . '" required></label>';
    }
    echo ('<h2>' . t('Anmeldung bearbeiten') . '</h2><p class="info">') . e($ev['title']) . ($r['en_id'] ? (' ' . t('· bereits in ianseo (Änderungen werden dorthin übernommen)')) : '') . '</p>'
       . '<form method="post" class="box grid">' . tf() . '<input type="hidden" name="a" value="save_entry"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="ret" value="' . e((string)($_GET['ret'] ?? '')) . '">'
       . $teamField
       . ('<label>' . t('Vorname') . '<input name="firstname" maxlength="30" value="') . e($r['firstname']) . '" required></label>'
       . ('<label>' . t('Nachname') . '<input name="lastname" maxlength="30" value="') . e($r['lastname']) . '" required></label>'
       . ('<label>' . t('Geschlecht') . '<select name="sex"><option value="0"') . ($r['sex'] ? '' : ' selected') . ('>' . t('Männlich') . '</option><option value="1"') . ($r['sex'] ? ' selected' : '') . ('>' . t('Weiblich') . '</option></select></label>')
       . ('<label>' . t('Geburtsdatum (leer = unbekannt)') . '<input type="date" name="dob" value="') . e(dob_val($r['dob'])) . '"></label>'
       . ('<label>' . t('Verein') . '<input name="club" list="clubs" maxlength="80" value="') . e($r['club']) . '"></label><datalist id="clubs">';
    $names = array_column(q("SELECT name FROM reg_clubs ORDER BY name")->fetchAll(), 'name');
    foreach (iq("SELECT DISTINCT CoName FROM Countries WHERE CoTournament=? AND CoName<>'' ORDER BY CoName", [$ev['to_id']]) as $c) $names[] = $c['CoName'];
    foreach (array_unique($names) as $nm) echo '<option value="' . e($nm) . '">';
    echo ('</datalist><label>' . t('Lizenznummer') . '<input name="license" maxlength="25" value="') . e($r['license']) . '"></label>'
       . ('<label>' . t('Land (IOC-Code, nur bei Ausländern)') . '<input name="country" maxlength="3" value="') . e($r['country']) . '" style="text-transform:uppercase"></label>'
       . ('<label>' . t('E-Mail') . '<input type="email" name="email" value="') . e($r['email']) . '" required></label>'
       . ('<label>' . t('Bogenklasse')) . $pick('division', $o['div'], $r['division']) . '</label>'
       . ('<label>' . t('Altersklasse')) . $pick('class', $o['cls'], $r['class'], $o['clsex']) . '</label>'
       . ('<label class="wide"><input type="checkbox" name="wheelchair" value="1"') . (!empty($r['wheelchair']) ? ' checked' : '') . ('> ' . t('Rollstuhlfahrer:in (2 Startplätze, Häkchen in ianseo)') . '</label>');
    if ($ev['kind'] === 'oem') echo ('<label>' . t('Nachweis-Option') . '<select name="qtype"><option value="0">–</option><option value="1"') . ((int)$r['qtype'] === 1 ? ' selected' : '') . ('>' . t('1: drei Turniere') . '</option><option value="2"') . ((int)$r['qtype'] === 2 ? ' selected' : '') . ('>' . t('2: Teilnahme an ÖM/ÖSTM') . '</option><option value="3"' . ((int)$r['qtype'] === 3 ? ' selected' : '') . '>' . t('3: Ausnahme/Sonderregelung') . '</option></select></label>')
       . ('<label>' . t('Turnier 1') . '<input name="q1" maxlength="150" value="') . e($r['q1']) . ('"></label><label>' . t('Turnier 2') . '<input name="q2" maxlength="150" value="') . e($r['q2']) . ('"></label><label>' . t('Turnier 3') . '<input name="q3" maxlength="150" value="') . e($r['q3']) . '"></label>'
       . ('<label>' . t('ÖM/ÖSTM Jahr') . '<input name="qy" maxlength="4" value="') . e($r['qy']) . ('"></label><label>' . t('ÖM/ÖSTM Turnier bzw. Begründung der Ausnahme') . '<input name="qe" maxlength="150" value="') . e($r['qe']) . '"></label>';
    // Altersklassen passend zum Geschlecht anzeigen / only show age classes matching the gender
    echo '<script>(function(){var x=document.querySelector("select[name=sex]"),c=document.querySelector("select[name=class]");if(!x||!c)return;'
       . 'function f(){for(var i=0;i<c.options.length;i++){var o=c.options[i],s=o.dataset.sex,ok=!s||s==="-1"||s===x.value;o.hidden=!ok;o.disabled=!ok;}'
       . 'if(c.selectedOptions[0]&&c.selectedOptions[0].disabled){for(var j=0;j<c.options.length;j++)if(!c.options[j].disabled){c.selectedIndex=j;break;}}}'
       . 'x.addEventListener("change",f);f();})();</script>';
    echo extra_inputs($ev, array_map(fn($d) => extra_vals($r)[$d[0]] ?? '', extra_defs($ev)), false);
    if (($r['note'] ?? '') !== '') echo '<p class="info wide">' . t('Anmerkung') . ': ' . e($r['note']) . '</p>';
    echo ('<button class="go wide">' . t('Speichern') . '</button></form>');
}

// ---- Benutzer ---------------------------------------------------------------
if ($p === 'users') {
    if (!is_admin()) deny();
    echo ('<h2>' . t('Benutzer') . '</h2><div class="box scroll"><table><thead><tr><th>' . t('Benutzername') . '</th><th>' . t('Klarname') . '</th><th>' . t('E-Mail') . '</th><th>' . t('Rolle') . '</th><th></th></tr></thead><tbody>');
    foreach (q("SELECT * FROM reg_users ORDER BY fullname, username") as $u)
        echo '<tr><td>' . e($u['username']) . '</td><td>' . e($u['fullname']) . '</td><td>' . e($u['email']) . '</td><td>' . e(isset(ROLES[$u['role']]) ? t(ROLES[$u['role']]) : $u['role']) . '</td><td><a class="btn sm ghost" href="?p=user&id=' . $u['id'] . ('">' . t('Bearbeiten') . '</a> ')
           . ($u['id'] == uid() ? t('(du)') : '<form method="post" class="inl">' . tf() . '<input type="hidden" name="a" value="del_user"><input type="hidden" name="id" value="' . $u['id'] . ('"><button class="sm dng" onclick="return confirm(' . jsq('Benutzer löschen?') . ')">' . t('Löschen') . '</button></form>')) . '</td></tr>';
    echo ('</tbody></table></div><h3>' . t('Neuen Benutzer anlegen') . '</h3><form method="post" class="stack">') . tf() . '<input type="hidden" name="a" value="add_user">'
       . ('<label>' . t('Benutzername') . '<input name="u" required></label><label>' . t('Vor- und Nachname (Klarname)') . '<input name="fullname" required></label><label>' . t('E-Mail') . '<input type="email" name="email" required></label>')
       . ('<label>' . t('Passwort (min. 6 Zeichen)') . '<input type="password" name="pw" minlength="6" required></label><label>' . t('Rolle') . '<select name="role">');
    foreach (ROLES as $k => $l) echo '<option value="' . $k . '">' . e(t($l)) . '</option>';
    echo ('</select></label><button>' . t('Anlegen') . '</button></form>')
       . ('<p class="info">' . t('Administrator: darf alles. Organisationsleitung: legt Turnieranmeldungen an, bearbeitet und löscht eigene Turniere, gibt Kassier:innen frei (höchstens 2 je Turnier) und vergibt die Auswertung (höchstens 3 je Turnier). Auswertung: gleiche Rechte wie die Organisationsleitung. Kassier:in: nur für freigegebene Turniere – bezahlt setzen, zurücksetzen, Starter bearbeiten und löschen.') . '</p>');
}
if ($p === 'user') {
    $tid = is_admin() ? (int)($_GET['id'] ?? uid()) : uid();
    $u = q("SELECT * FROM reg_users WHERE id=?", [$tid])->fetch() ?: exit(t('Benutzer nicht gefunden'));
    echo '<h2>' . ($tid === uid() ? t('Mein Konto') : t('Benutzer bearbeiten')) . '</h2><form method="post" class="stack">' . tf() . '<input type="hidden" name="a" value="save_user"><input type="hidden" name="id" value="' . $u['id'] . '">'
       . ('<label>' . t('Benutzername') . '<input value="') . e($u['username']) . ('" disabled></label><label>' . t('Vor- und Nachname (Klarname)') . '<input name="fullname" value="') . e($u['fullname']) . '" required></label>'
       . ('<label>' . t('E-Mail') . '<input type="email" name="email" value="') . e($u['email']) . '" required></label>';
    if (is_admin() && $tid !== uid()) { echo ('<label>' . t('Rolle') . '<select name="role">'); foreach (ROLES as $k => $l) echo '<option value="' . $k . '"' . ($k === $u['role'] ? ' selected' : '') . '>' . e(t($l)) . '</option>'; echo '</select></label>'; }
    echo ('<label>' . t('Neues Passwort (leer = unverändert, min. 6 Zeichen)') . '<input type="password" name="pw" minlength="6" autocomplete="new-password"></label><button class="go">' . t('Speichern') . '</button></form>');
}

// ---- Stammdaten: Schützen und Vereine (eine CSV) ---------------------------------------
if ($p === 'master') {
    if (!is_admin()) deny();
    $na = (int)q("SELECT COUNT(*) FROM reg_athletes")->fetchColumn(); $nc = (int)q("SELECT COUNT(*) FROM reg_clubs")->fetchColumn(); $sq = trim((string)($_GET['q'] ?? ''));
    echo ('<h2>' . t('Stammdaten: Schützen und Vereine') . '</h2><div class="box"><div class="kv"><span>' . t('Bestand') . '</span><div><strong>') . $na . ('</strong> ' . t('Schützen,') . ' <strong>') . $nc . ('</strong> ' . t('Vereine') . '</div></div>')
       . ('<div class="kv"><span>' . t('Spalten der CSV') . '</span><div><code>' . t('Lizenznummer; Vorname; Nachname; Vereinsnummer; Geschlecht (optional: M/W)') . '; ' . e(t('Altersklassen (optional, z. B. "M,50M")')) . '</code></div></div>')
       . ('<p class="info">' . t('Trennzeichen ; , oder Tab, UTF-8 oder Windows-1252. Die Reihenfolge der Spalten ist fix, die Überschriften sind beliebig. Die ersten drei Spalten sind Pflicht; leere Spalten dazwischen müssen erhalten bleiben. Verein und Bundesland kommen über die Vereinsnummer aus der Vereinsliste.') . '</p>')
       . '<form method="post" enctype="multipart/form-data" class="stack">' . tf() . '<input type="hidden" name="a" value="import_master">'
       . ('<label>' . t('CSV-Datei') . '<input type="file" name="csv" accept=".csv,.txt,text/csv" required></label>')
       . ('<label class="chk"><input type="radio" name="mode" value="merge" checked> ' . t('Ergänzen / aktualisieren (bestehende Einträge bleiben)') . '</label>')
       . ('<label class="chk"><input type="radio" name="mode" value="replace"> ' . t('Bisherige Schützenliste ersetzen (Vereine bleiben erhalten)') . '</label><button>' . t('Importieren') . '</button></form></div>')
       . '<div class="box"><h4>' . t('Vereinsliste') . '</h4><p class="info">' . t('Spalten in dieser Reihenfolge: Vereinsnummer; Vereinsname; Bundeslandkürzel; Status; Bundeslandname (optional). Vorhandene Vereine werden aktualisiert, keiner wird gelöscht.') . '</p>'
       . '<form method="post" enctype="multipart/form-data" class="stack">' . tf() . '<input type="hidden" name="a" value="import_clubs"><label>' . t('CSV-Datei') . '<input type="file" name="csv" accept=".csv,.txt,text/csv" required></label><button>' . t('Importieren') . '</button></form>'
       . '<form method="post" enctype="multipart/form-data" class="stack">' . tf() . '<input type="hidden" name="a" value="import_logos"><label>' . t('Vereinslogos (ZIP, Dateiname = Vereinsnummer, z. B. 429.png)') . '<input type="file" name="zip" accept=".zip" required></label><button>' . t('Logos importieren') . '</button></form></div>'
       . '<div class="box"><h4>' . t('Teilnahmen für den ÖM/ÖSTM-Nachweis') . '</h4><p class="info">' . t('Bestand: %d Teilnahmen. Spalten in dieser Reihenfolge (Überschriften beliebig): Lizenznummer; Turniername; Datum (TT.MM.JJJJ); TourType; CompTyp; Division; weitere Spalten werden ignoriert. Erfüllt ist der Nachweis mit 3 Turnieren in den 12 Monaten vor Turnierbeginn oder mit einer Teilnahme an einer Staatsmeisterschaft (CompTyp „ÖM“ oder „ÖSTM“).', (int)q("SELECT COUNT(*) FROM reg_results")->fetchColumn()) . '</p>'
       . '<form method="post" enctype="multipart/form-data" class="stack">' . tf() . '<input type="hidden" name="a" value="import_results">'
       . '<label>' . t('CSV-Datei') . '<input type="file" name="csv" accept=".csv,.txt,text/csv" required></label>'
       . '<label class="chk"><input type="radio" name="mode" value="replace" checked> ' . t('Bisherige Teilnahmen ersetzen') . '</label>'
       . '<label class="chk"><input type="radio" name="mode" value="merge"> ' . t('Ergänzen') . '</label><button>' . t('Importieren') . '</button></form></div>'
       . '<form method="get" class="inl"><input type="hidden" name="p" value="master"><input name="q" value="' . e($sq) . ('" placeholder="' . e(t('Lizenz, Name oder Verein suchen …')) . '"> <button class="sm">' . t('Suchen') . '</button></form> <a class="btn" href="?p=athlete">' . t('+ Schützen hinzufügen') . '</a>')
       . ('<div class="box scroll"><table><thead><tr><th>' . t('Lizenz (anklicken = bearbeiten)') . '</th><th>' . t('Nachname') . '</th><th>' . t('Vorname') . '</th><th>' . t('Geschl.') . '</th><th>' . t('Vereinsnr.') . '</th><th>' . t('Verein') . '</th><th>' . t('BL-Kürzel') . '</th><th>' . t('Bundesland') . '</th><th>' . t('Altersklassen') . '</th></tr></thead><tbody>');
    $like = '%' . $sq . '%';
    $rows = q("SELECT a.license,a.lastname,a.firstname,a.sex,a.club_code,c.name,c.state_code,c.state,a.classes FROM reg_athletes a LEFT JOIN reg_clubs c ON c.code=a.club_code
               WHERE ?='' OR a.license LIKE ? OR a.lastname LIKE ? OR a.firstname LIKE ? OR c.name LIKE ? ORDER BY a.lastname,a.firstname LIMIT 300", [$sq, $like, $like, $like, $like])->fetchAll(PDO::FETCH_NUM);
    foreach ($rows as $r) { $lic = array_shift($r); $r[2] = $r[2] === null ? '–' : ((int)$r[2] ? 'W' : 'M'); echo '<tr><td><a href="?p=athlete&l=' . rawurlencode((string)$lic) . '">' . e($lic) . '</a></td><td>' . implode('</td><td>', array_replace($cells = array_map('e', $r), [4 => club_logo((string)$r[3]) . $cells[4]])) . '</td></tr>'; }
    if (!$rows) echo ('<tr><td colspan="9" class="empty">' . t('Keine Einträge.') . '</td></tr>');
    echo ('</tbody></table></div><p class="info">' . t('Angezeigt werden maximal 300 Einträge – die Suche filtert die gesamte Liste.') . '</p>');
}

// ---- Protokoll der Anmeldungen ---------------------------------------------------------------
if ($p === 'log') {
    [$evs, $fe, $fa, $fq, $w, $par] = log_scope();
    $pg = max(1, (int)($_GET['pg'] ?? 1)); $per = 100;
    $total = (int)q("SELECT COUNT(*) FROM reg_log l $w", $par)->fetchColumn();
    $rows = q("SELECT l.*, e.title FROM reg_log l LEFT JOIN reg_events e ON e.id=l.event_id $w ORDER BY l.id DESC LIMIT $per OFFSET " . (($pg - 1) * $per), $par)->fetchAll();
    $qs = fn(array $o = []) => http_build_query(array_filter(['p' => 'log', 'id' => $fe ?: '', 'act' => $fa, 'q' => $fq] + $o, fn($v) => $v !== '' && $v !== null));
    echo ('<h2>' . t('Protokoll der Anmeldungen') . '</h2><form method="get" class="box grid"><input type="hidden" name="p" value="log">')
       . ('<label>' . t('Turnier') . '<select name="id"><option value="">' . t('Alle Turniere') . '</option>');
    foreach ($evs as $x) echo '<option value="' . $x['id'] . '"' . ($fe == $x['id'] ? ' selected' : '') . '>' . e($x['title']) . '</option>';
    echo ('</select></label><label>' . t('Aktion') . '<select name="act"><option value="">' . t('Alle Aktionen') . '</option>');
    foreach (LOG_ACTIONS as $k => $l) echo '<option value="' . $k . '"' . ($fa === $k ? ' selected' : '') . '>' . e(t($l)) . '</option>';
    echo ('</select></label><label>' . t('Suche (Name, Benutzer, Details)') . '<input name="q" value="') . e($fq) . ('"></label><div class="checks"><button>' . t('Filtern') . '</button> <a class="btn sm ghost" href="?') . e($qs(['p' => 'logcsv'])) . ('">' . t('CSV exportieren') . '</a></div></form>')
       . '<p class="info">' . $total . (' ' . t('Einträge')) . ($total > $per ? (t(', Seite') . ' ') . $pg . (' ' . t('von') . ' ') . (int)ceil($total / $per) : '') . (t('. Das Protokoll wird nach spätestens 24 Monaten automatisch gelöscht.') . '</p>')
       . ('<div class="box scroll"><table><thead><tr><th>' . t('Zeit') . '</th><th>' . t('Turnier') . '</th><th>' . t('Aktion') . '</th><th>' . t('Wer') . '</th><th>' . t('Details') . '</th></tr></thead><tbody>');
    if (!$rows) echo ('<tr><td colspan="5" class="empty">' . t('Keine Einträge.') . '</td></tr>');
    foreach ($rows as $r) echo '<tr><td>' . e(date('d.m.Y H:i:s', (int)strtotime($r['ts']))) . '</td><td>' . e($r['title'] ?? '–') . '</td><td><span class="tag">' . e((isset(LOG_ACTIONS[$r['action']]) ? t(LOG_ACTIONS[$r['action']]) : $r['action'])) . '</span></td><td>' . e($r['actor']) . '</td><td>' . e($r['details']) . '</td></tr>';
    echo '</tbody></table></div><p>' . ($pg > 1 ? '<a href="?' . e($qs(['pg' => $pg - 1])) . ('">' . t('← neuere') . '</a> ') : '') . ($pg * $per < $total ? '<a href="?' . e($qs(['pg' => $pg + 1])) . ('">' . t('ältere →') . '</a>') : '') . '</p>';
}

// ---- Schützen bearbeiten / hinzufügen ---------------------------------------------------
if ($p === 'athlete') {
    if (!is_admin()) deny();
    $l = trim((string)($_GET['l'] ?? '')); $a = $l !== '' ? athlete_by_license($l) : null;
    if ($l !== '' && !$a) echo ('<p class="msg err">' . t('Schütze nicht gefunden.') . '</p><p><a href="admin.php?p=master">' . t('Zurück zu den Stammdaten') . '</a></p>');
    else {
        $cur = $a['club_code'] ?? '';
        echo '<h2>' . ($a ? t('Schützen bearbeiten') : t('Schützen hinzufügen')) . '</h2><form method="post" class="box grid">' . tf() . '<input type="hidden" name="a" value="save_athlete"><input type="hidden" name="orig" value="' . e($l) . '">'
           . ('<label>' . t('Lizenznummer') . '<input name="license" maxlength="25" value="') . e($a['license'] ?? '') . '" required></label>'
           . ('<label>' . t('Verein') . '<select name="club_code"><option value="">' . t('– kein Verein –') . '</option>');
        $known = false;
        foreach (q("SELECT code,name,state_code FROM reg_clubs ORDER BY name")->fetchAll() as $c) { if ((string)$c['code'] === (string)$cur) $known = true; echo '<option value="' . e($c['code']) . '"' . ((string)$c['code'] === (string)$cur ? ' selected' : '') . '>' . e($c['name'] . ($c['state_code'] !== '' ? ' (' . $c['state_code'] . ')' : '') . ' – ' . $c['code']) . '</option>'; }
        if ($cur !== '' && !$known) echo '<option value="' . e($cur) . '" selected>' . e($cur) . (' ' . t('(nicht in der Vereinsliste)') . '</option>');
        echo ('</select></label><label>' . t('Vorname') . '<input name="firstname" maxlength="60" value="') . e($a['firstname'] ?? '') . '" required></label>'
           . ('<label>' . t('Nachname') . '<input name="lastname" maxlength="60" value="') . e($a['lastname'] ?? '') . '" required></label>'
           . ('<label>' . t('Geschlecht') . '<select name="sex"><option value="">' . t('– unbekannt –') . '</option><option value="0"') . (($a['sex'] ?? null) !== null && (int)$a['sex'] === 0 ? ' selected' : '') . ('>' . t('Männlich') . '</option><option value="1"') . (($a['sex'] ?? null) !== null && (int)$a['sex'] === 1 ? ' selected' : '') . ('>' . t('Weiblich') . '</option></select></label>')
           . ('<label>' . t('Erlaubte Altersklassen (leer = alle)') . '<input name="classes" maxlength="100" value="') . e($a['classes'] ?? '') . '" placeholder="M,50M"></label>'
           . ('<p class="info wide">' . t('Die Änderung gilt für künftige Anmeldungen und Abgleiche. Bereits gespeicherte Anmeldungen bleiben unverändert (im Turnier kann der „Schützenabgleich“ sie aktualisieren).') . '</p><button class="go wide">' . t('Speichern') . '</button></form>');
        if ($a) echo '<form method="post" class="box">' . tf() . '<input type="hidden" name="a" value="del_athlete"><input type="hidden" name="orig" value="' . e($l) . ('"><button class="dng" onclick="return confirm(' . jsq('Schützen aus den Stammdaten löschen?') . ')">' . t('Schützen löschen') . '</button></form>');
        echo ('<p><a href="admin.php?p=master">' . t('Zurück zu den Stammdaten') . '</a></p>');
    }
}

// ---- Einstellungen (Admin) ------------------------------------------------------------
if ($p === 'settings') {
    if (!is_admin()) deny();
    $mc = mail_cfg(); $sm = $mc['smtp'] ?? []; $im = $mc['imap'] ?? [];
    $ck = fn($b) => $b ? ' checked' : ''; $sl = fn($v, $o) => $v === $o ? ' selected' : '';
    $secSel = fn(string $name, string $cur) => '<select name="' . $name . '"><option value="tls"' . $sl($cur, 'tls') . ('>' . t('TLS (STARTTLS)') . '</option><option value="ssl"') . $sl($cur, 'ssl') . ('>' . t('SSL') . '</option><option value="none"') . $sl($cur, '') . ('>' . t('keine') . '</option></select>');
    echo ('<h2>' . t('Einstellungen') . '</h2>');
    $so = fn(string $k) => (($_GET['open'] ?? 'general') === $k) ? ' open' : '';
    echo '<details class="sect"' . $so('general') . ('><summary>' . t('Allgemein') . '</summary><div class="sect-body"><form method="post" class="box grid">') . tf() . ('<input type="hidden" name="a" value="set_general"><label class="wide">' . t('Name der Plattform (Seitentitel in der Kopfzeile)') . '<input name="site_title" maxlength="100" value="') . e(setting('site_title_hide') === '1' ? '' : site_title()) . ('" placeholder="optional"><small class="hint">' . t('Optional. Leer = in der Kopfzeile erscheint nur das Logo (ohne Logo wird der Standardname gezeigt).') . '</small></label><button class="go wide">' . t('Speichern') . '</button></form>')
       . '<form method="post" enctype="multipart/form-data" class="box stack">' . tf() . ('<input type="hidden" name="a" value="set_logo"><div class="kv"><span>' . t('Seitenlogo (Kopfzeile, max. 100 px hoch und 500 px breit)') . '</span><div>') . (setting('logo') ? logo_html() : ('<span class="info">' . t('Kein Logo hochgeladen – es werden die Ringe angezeigt.') . '</span>')) . '</div></div>'
       . ('<label>' . t('Logo hochladen (PNG/JPG/WebP, max. 2 MB)') . '<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label><button>' . t('Hochladen') . '</button>') . (setting('logo') ? ('<button name="rm_logo" value="1" class="dng">' . t('Logo entfernen (Ringe verwenden)') . '</button>') : '') . '</form>';

    echo '</div></details>';
    echo '<details class="sect"' . $so('features') . ('><summary>' . t('Funktionen') . '</summary><div class="sect-body"><form method="post" class="box stack" style="max-width:none">') . tf() . '<input type="hidden" name="a" value="set_features">'
       . '<label>' . t('Quelle für die Lizenzprüfung') . '<select name="lic_source">'
       . implode('', array_map(fn($k, $v) => '<option value="' . $k . '"' . (lic_source() === $k ? ' selected' : '') . '>' . e($v) . '</option>', ['local', 'sql', 'api'], [t('Stammdaten (CSV)'), t('Externe SQL-Datenbank'), t('Externe API')]))
       . '</select></label>' . (athletes_available() ? '' : '<p class="msg err">' . t('Die gewählte Quelle ist nicht eingerichtet: Lizenzen werden derzeit nicht geprüft.') . '</p>')
       . '<label class="chk"><input type="checkbox" name="autofill"' . $ck(setting('autofill') === '1') . ('> ' . t('Anmeldemaske: Name und Verein nach Eingabe der Lizenznummer automatisch ergänzen (benötigt die Stammdaten-CSV; Abfragen sind je IP begrenzt; wird in der Datenschutzerklärung erwähnt)') . '</label>')
       . '<label class="chk"><input type="checkbox" name="media_required"' . $ck(setting('media_required') !== '0') . ('> ' . t('Zustimmung zu Foto-/Film-/Social-Media-Nutzung ist Pflicht für die Anmeldung (ohne Haken: freiwillig)') . '</label>')
       . ('<p class="info">' . t('Hinweis: Eine Einwilligung, die zur Bedingung der Teilnahme gemacht wird, kann datenschutzrechtlich angreifbar sein (freiwillige Einwilligung). Alternativ „freiwillig“ wählen und die Nutzung in der Ausschreibung regeln.') . '</p><button class="go">' . t('Speichern') . '</button></form>');

    $ac = api_cfg();
    $ai = fn(string $name, string $k, string $label, string $ph = '') => '<label>' . $label . '<input name="' . $name . '" value="' . e($ac[$k]) . '" placeholder="' . e($ph) . '" autocomplete="off"></label>';
    echo '</div></details>';
    echo '<details class="sect"' . $so('api') . ('><summary>' . t('Externe Lizenzprüfung (API)') . '</summary><div class="sect-body"><form method="post" class="box" style="max-width:none">') . tf() . '<input type="hidden" name="a" value="set_api">'
       . ('<p class="info">' . t('Optional: Lizenznummern können bei einer externen Lizenzdatenbank nachgeschlagen werden (Schnittstelle mit OAuth2 „client_credentials“, z. B. Archery Austria „API-Zugänge für Anwendungen“). Es gelten max. 5 Anfragen pro Sekunde und 100 pro Minute je Zugang – die Plattform hält das ein und speichert Antworten bis zu 24 Stunden zwischen. Bei Störungen gilt die Lizenz als „nicht in Liste“: Die Anmeldung ist dann nur bei lizenzfreier Teilnahme möglich, sonst wird sie abgelehnt. Das Geheimnis wird verschlüsselt gespeichert.') . '</p>')
       . '<div class="grid"><label class="chk wide"><input type="checkbox" name="a_on"' . ($ac['enabled'] ? ' checked' : '') . ('> ' . t('Externe Lizenzprüfung aktivieren') . '</label>')
       . $ai('a_base', 'base', t('Basis-URL der Schnittstelle'), 'https://www.archeryaustria.net/api/v2') . $ai('a_token', 'token_url', t('Token-Adresse (leer = Basis-URL + /oauth/token)'), 'https://…/api/v2/oauth/token')
       . $ai('a_id', 'client_id', 'Client-ID') . ('<label>' . t('Client-Geheimnis') . '<input type="password" name="a_secret" autocomplete="new-password" placeholder="') . ($ac['secret'] !== '' ? t('unverändert') : '') . '"></label>'
       . ('<label>' . t('Anmeldung am Token-Dienst') . '<select name="a_auth"><option value="form"') . ($ac['auth'] === 'form' ? ' selected' : '') . ('>' . t('Formularfelder (client_id / client_secret)') . '</option><option value="basic"') . ($ac['auth'] === 'basic' ? ' selected' : '') . ('>' . t('HTTP Basic') . '</option></select></label>')
       . $ai('a_path', 'path', t('Pfad der Lizenzprüfung'), '/ext/licence/check') . ('<label>' . t('Methode') . '<select name="a_method"><option value="GET"') . ($ac['method'] === 'GET' ? ' selected' : '') . ('>' . t('GET') . '</option><option value="POST"') . ($ac['method'] === 'POST' ? ' selected' : '') . ('>' . t('POST') . '</option></select></label>')
       . $ai('a_param', 'param', t('Parametername für die Lizenznummer'), 'licence') . '</div>'
       . ('<h4>' . t('Felder der Antwort (JSON, Punktschreibweise z. B. data.firstname)') . '</h4><div class="grid">') . $ai('a_found', 'found_key', t('Feld „Lizenz gültig/gefunden“ (leer = gefunden, wenn Name/Verein geliefert wird)'), 'valid') . $ai('a_first', 'first_key', 'Vorname', 'firstname') . $ai('a_last', 'last_key', 'Nachname', 'lastname')
       . $ai('a_cc', 'club_code_key', 'Vereinsnummer', 'club_id') . $ai('a_cn', 'club_name_key', 'Vereinsname', 'club_name') . $ai('a_sex', 'sex_key', t('Geschlecht (m/w, männlich/weiblich, male/female)'), 'gender') . $ai('a_kl', 'classes_key', t('Feld erlaubte Altersklassen (optional)'), 'classes')
       . '<label class="chk wide"><input type="checkbox" name="a_club"' . ($ac['check_club'] ? ' checked' : '') . ('> ' . t('Verein auch gegen die Schnittstelle prüfen (nur ankreuzen, wenn deren Vereinsnummern mit deiner Vereinsliste übereinstimmen)') . '</label></div>')
       . ('<button class="go">' . t('Speichern') . '</button></form>')
       . '<form method="post" class="box stack">' . tf() . ('<input type="hidden" name="a" value="api_test"><label>' . t('Test: Lizenznummer abfragen (leer = nur Token holen)') . '<input name="lic" autocomplete="off"></label><button>' . t('Verbindung und Abfrage testen') . '</button>')
       . ('<p class="info">' . t('Der Test zeigt die Rohantwort der Schnittstelle. Passe danach die Feldnamen oben an, bis „Abbildung“ Name und Verein richtig zeigt.') . '</p></form>');
    if (!empty($_SESSION['api_test'])) {
        $t = $_SESSION['api_test']; unset($_SESSION['api_test']);
        echo ('<div class="box"><h4>' . t('Testergebnis') . '</h4><div class="kv"><span>' . t('Token') . '</span><div>') . e($t['token']) . '</div></div>'
           . ($t['status'] ? ('<div class="kv"><span>' . t('Antwort der Schnittstelle') . '</span><div>' . t('HTTP') . ' ') . e($t['status']) . ($t['error'] ? ' · ' . e($t['error']) : '') . '</div></div>' : '')
           . ($t['map'] !== null ? ('<div class="kv"><span>' . t('Abbildung (so wird die Antwort verwendet)') . '</span><div><code>') . e(json_encode($t['map'], JSON_UNESCAPED_UNICODE)) . '</code></div></div>' : '')
           . ($t['raw'] !== '' ? ('<div class="kv"><span>' . t('Rohantwort') . '</span></div><div class="licbox"><pre>') . e($t['raw']) . '</pre></div>' : '') . '</div>';
    }
    $sc = sql_cfg(); $drvs = sql_drivers(); $dl = ['mysql' => t('MySQL / MariaDB'), 'pgsql' => 'PostgreSQL', 'sqlsrv' => t('Microsoft SQL Server')];
    $si = fn(string $name, string $k, string $label, string $ph = '') => '<label>' . $label . '<input name="' . $name . '" value="' . e($sc[$k]) . '" placeholder="' . e($ph) . '" autocomplete="off"></label>';
    echo '</div></details>';
    echo '<details class="sect"' . $so('sql') . ('><summary>' . t('Externe SQL-Datenbank (Lesezugriff)') . '</summary><div class="sect-body"><form method="post" class="box" style="max-width:none">') . tf() . '<input type="hidden" name="a" value="set_sql">'
       . ('<p class="info">' . t('Optional: Lizenznummern können direkt in einer externen SQL-Datenbank nachgeschlagen werden (nur Lesen, ein SELECT mit gebundenem Parameter je Anfrage). Die Quelle wird unter „Funktionen“ gewählt. Bitte einen eigenen Benutzer nur mit Leserechten auf die benötigte Tabelle/View verwenden, den Zugriff per IP-Freigabe beschränken und die Verbindung absichern (VPN/TLS). Das Passwort wird verschlüsselt gespeichert.') . '</p>')
       . ($drvs ? '' : ('<p class="msg err">' . t('Auf diesem Server ist kein passender PDO-Treiber (mysql, pgsql, sqlsrv) verfügbar.') . '</p>'))
       . '<div class="grid"><label class="chk wide"><input type="checkbox" name="s_on"' . ($sc['enabled'] ? ' checked' : '') . ('> ' . t('Externe SQL-Abfrage aktivieren') . '</label><label>' . t('Datenbanktyp') . '<select name="s_driver">')
       . implode('', array_map(fn($d) => '<option value="' . $d . '"' . ($sc['driver'] === $d ? ' selected' : '') . '>' . $dl[$d] . '</option>', $drvs)) . '</select></label>'
       . $si('s_host', 'host', t('Server (Host)'), 'db.example.at') . $si('s_port', 'port', t('Port (optional)'), '3306') . $si('s_db', 'db', 'Datenbankname') . $si('s_user', 'user', t('Benutzer (nur Lesen)'))
       . ('<label>' . t('Passwort') . '<input type="password" name="s_pass" autocomplete="new-password" placeholder="') . ($sc['pass'] !== '' ? t('unverändert') : '') . '"></label></div>'
       . ('<h4>' . t('Tabelle/View und Spalten') . '</h4><div class="grid">') . $si('s_table', 'table', t('Tabelle oder View'), 'schuetzenlizenzen') . $si('s_lic', 'license_col', t('Spalte Lizenznummer (Pflicht)')) . $si('s_first', 'first_col', t('Spalte Vorname')) . $si('s_last', 'last_col', t('Spalte Nachname'))
       . $si('s_cc', 'club_code_col', t('Spalte Vereinsnummer')) . $si('s_cn', 'club_name_col', t('Spalte Vereinsname')) . $si('s_sex', 'sex_col', t('Spalte Geschlecht (m/w, männlich/weiblich)')) . $si('s_kl', 'classes_col', t('Spalte erlaubte Altersklassen (optional)')) . $si('s_valid', 'valid_col', t('Spalte „gültig/aktiv“ (optional; 1/ja/aktiv = gültig)'))
       . '<label class="chk wide"><input type="checkbox" name="s_club"' . ($sc['check_club'] ? ' checked' : '') . ('> ' . t('Verein auch gegen diese Datenbank prüfen (nur wenn deren Vereinsnummern mit deiner Vereinsliste übereinstimmen)') . '</label></div><button class="go">' . t('Speichern') . '</button></form>')
       . '<form method="post" class="box stack">' . tf() . ('<input type="hidden" name="a" value="sql_test"><label>' . t('Test: Lizenznummer abfragen (leer = nur Verbindung testen)') . '<input name="lic" autocomplete="off"></label><button>' . t('Verbindung und Abfrage testen') . '</button></form>');
    if (!empty($_SESSION['sql_test'])) {
        $t = $_SESSION['sql_test']; unset($_SESSION['sql_test']);
        echo ('<div class="box"><h4>' . t('Testergebnis') . '</h4><div class="kv"><span>' . t('Verbindung') . '</span><div>') . e($t['conn']) . '</div></div>'
           . ($t['result'] !== null ? ('<div class="kv"><span>' . t('Abfrage') . '</span><div>') . ($t['result']['error'] !== '' ? e($t['result']['error']) : ($t['result']['found'] ? (t('gefunden:') . ' <code>') . e(json_encode($t['result']['data'], JSON_UNESCAPED_UNICODE)) . '</code>' : t('nicht gefunden (oder nicht gültig)'))) . '</div></div>' : '') . '</div>';
    }
    echo '</div></details>';
    echo '<details class="sect"' . $so('legal') . ('><summary>' . t('Impressum und Datenschutz') . '</summary><div class="sect-body"><form method="post" class="box stack" style="max-width:none">') . tf() . '<input type="hidden" name="a" value="set_legal">'
       . ('<label>' . t('Impressum (Markdown, einfacher Text oder HTML – nicht gemischt; Skripte werden entfernt)') . '<textarea name="impressum" rows="9">') . e(setting('impressum')) . '</textarea></label>'
       . ('<label>' . t('Datenschutzerklärung (vollständiger Text: Markdown, einfacher Text oder HTML – nicht gemischt; Zeilenumbrüche bleiben erhalten; wird allein angezeigt)') . '<textarea name="privacy_text" rows="18">') . e(trim(setting('privacy_text')) !== '' ? setting('privacy_text') : trim(trim(setting('privacy_controller')) . "\n\n" . trim(setting('privacy_extra')))) . '</textarea></label>'
       . ('<p class="info">' . t('Die Datenschutzerklärung (') . '<a href="datenschutz.php" target="_blank" rel="noopener">' . t('ansehen') . '</a>' . t(') wird ausschließlich aus dem oben eingetragenen Text gebildet (kein Standardtext; derselbe Text für Deutsch und Englisch). Bitte vor dem Livebetrieb rechtlich prüfen lassen.') . '</p><button class="go">' . t('Speichern') . '</button></form>');

    echo '</div></details>';
    echo '<details class="sect"' . $so('mail') . ('><summary>' . t('E-Mail-Server') . '</summary><div class="sect-body"><form method="post" class="box" style="max-width:none">') . tf() . '<input type="hidden" name="a" value="set_mail">'
       . ('<div class="kv"><span>' . t('Status') . '</span><div>') . (empty($mc['enabled']) ? ('<span class="tag open">' . t('Versand aus') . '</span>') : ('<span class="tag paid">' . t('Versand an') . '</span> ' . t('über') . ' ') . e(($mc['driver'] ?? 'mail') === 'smtp' ? 'SMTP ' . ($sm['host'] ?? '') . ':' . ($sm['port'] ?? '') . (!empty($mc['fallback_mail']) ? (' ' . t('(Rückfall: PHP mail())')) : '') : t('PHP mail()'))) . '</div></div>'
       . '<div class="grid"><label class="chk wide"><input type="checkbox" name="m_on"' . $ck(!empty($mc['enabled'])) . ('> ' . t('E-Mail-Versand aktivieren') . '</label>')
       . ('<label>' . t('Versandart') . '<select name="m_driver"><option value="smtp"') . $sl($mc['driver'] ?? 'smtp', 'smtp') . ('>' . t('SMTP-Server') . '</option><option value="mail"') . $sl($mc['driver'] ?? 'smtp', 'mail') . ('>' . t('PHP mail() des Webservers') . '</option></select></label>')
       . ('<label>' . t('Absender-Adresse') . '<input type="email" name="m_from" value="') . e($mc['from'] ?? '') . '" placeholder="anmeldung@meinverein.at"></label>'
       . ('<label>' . t('Absender-Name') . '<input name="m_from_name" value="') . e($mc['from_name'] ?? '') . '"></label>'
       . '<label class="chk"><input type="checkbox" name="m_fallback"' . $ck(!empty($mc['fallback_mail'])) . ('> ' . t('Bei SMTP-Fehler PHP mail() versuchen') . '</label></div>')
       . ('<h4>' . t('SMTP (Postausgang)') . '</h4><div class="grid"><label>' . t('Server') . '<input name="s_host" value="') . e($sm['host'] ?? '') . ('" placeholder="smtp.example.at"></label><label>' . t('Port') . '<input name="s_port" inputmode="numeric" value="') . e($sm['port'] ?? 587) . '"></label>'
       . ('<label>' . t('Verschlüsselung')) . $secSel('s_secure', (string)($sm['secure'] ?? 'tls')) . ('</label><label>' . t('Benutzer') . '<input name="s_user" value="') . e($sm['user'] ?? '') . '" autocomplete="off"></label>'
       . ('<label>' . t('Passwort') . '<input type="password" name="s_pass" autocomplete="new-password" placeholder="') . (!empty($sm['pass']) ? t('unverändert') : '') . '"></label></div>'
       . ('<h4>' . t('IMAP (optional: gesendete Mails im Ordner „Gesendet“ ablegen)') . '</h4><div class="grid"><label class="chk wide"><input type="checkbox" name="i_on"') . $ck(!empty($im['enabled'])) . ('> ' . t('IMAP-Ablage aktivieren') . '</label>')
       . ('<label>' . t('Server') . '<input name="i_host" value="') . e($im['host'] ?? '') . ('" placeholder="imap.example.at"></label><label>' . t('Port') . '<input name="i_port" inputmode="numeric" value="') . e($im['port'] ?? 993) . '"></label>'
       . ('<label>' . t('Verschlüsselung')) . $secSel('i_secure', (string)($im['secure'] ?? 'ssl')) . ('</label><label>' . t('Benutzer') . '<input name="i_user" value="') . e($im['user'] ?? '') . '" autocomplete="off"></label>'
       . ('<label>' . t('Passwort') . '<input type="password" name="i_pass" autocomplete="new-password" placeholder="') . (!empty($im['pass']) ? t('unverändert') : '') . ('"></label><label>' . t('Ordner') . '<input name="i_folder" value="') . e($im['folder'] ?? 'Sent') . '"></label></div>'
       . ('<p class="info">' . t('Passwörter werden verschlüsselt in der Datenbank gespeichert (benötigt die PHP-Erweiterung openssl).') . '</p><button class="go">' . t('Speichern') . '</button></form>')
       . '<form method="post" class="box stack">' . tf() . ('<input type="hidden" name="a" value="mailtest"><label>' . t('Testmail senden an') . '<input type="email" name="to" required></label><button>' . t('Testmail senden') . '</button></form>');

    echo '</div></details>';
    echo '<details class="sect"' . $so('backup') . '><summary>' . t('Datensicherung') . '</summary><div class="sect-body"><form method="post" class="box stack" style="max-width:none">' . tf() . '<input type="hidden" name="a" value="backup">'
       . '<p class="info">' . t('Lädt alle Daten der Anmeldeplattform (Tabellen reg_…) und die hochgeladenen Dateien herunter. ianseo-Daten und die Konfigurationsdatei sind nicht enthalten. Die Datei enthält personenbezogene Daten und Passwort-Prüfsummen: sicher aufbewahren! Zurückspielen geht gleich darunter.') . '</p>'
       . '<button>' . t('Backup herunterladen') . '</button></form>'
       . '<form method="post" enctype="multipart/form-data" class="box stack" style="max-width:none">' . tf() . '<input type="hidden" name="a" value="restore">'
       . '<h4>' . t('Backup einspielen') . '</h4><p class="info">' . t('Ersetzt ALLE Daten der Plattform durch den Stand der Sicherung. Anmeldungen und Zahlungen, die danach dazugekommen sind, gehen verloren – vorher ein aktuelles Backup herunterladen. ianseo-Daten werden dabei nicht verändert. Ist das ZIP zu groß für den Upload, nur die enthaltene datenbank.sql wählen.') . '</p>'
       . '<label>' . t('Backup-Datei (.zip oder .sql)') . '<input type="file" name="backup" accept=".zip,.sql" required></label>'
       . '<label class="chk"><input type="checkbox" name="confirm" value="1" required> ' . t('Ja, die vorhandenen Daten sollen ersetzt werden') . '</label>'
       . '<button class="dng" onclick="return confirm(' . jsq('Backup jetzt einspielen und alle Plattform-Daten ersetzen?') . ')">' . t('Backup einspielen') . '</button></form></div></details>';
    echo '<details class="sect"' . $so('source') . ('><summary>' . t('Quellcode') . '</summary><div class="sect-body"><form method="post" class="box stack" style="max-width:none">') . tf() . '<input type="hidden" name="a" value="set_source">'
       . ('<p class="info">' . t('Der Quellcode ist auf Anfrage erhältlich. Optional hier einen Link eintragen, auf den der Footer verweist (sonst führt er zum Impressum).') . '</p>')
       . ('<label>' . t('Eigener Quellcode-Link (optional)') . '<input type="url" name="source_url" value="') . e(setting('source_url')) . ('" placeholder="https://…"></label><button class="go">' . t('Speichern') . '</button></form>');
    echo '</div></details>';
}

// ---- Schema-Check -------------------------------------------------------------
if ($p === 'check') {
    if (!is_admin()) deny();
    $need = [
        'Tournament' => ['ToId', 'ToCode', 'ToName', 'ToWhenFrom', 'ToWhenTo', 'ToWhere'],
        'Divisions' => ['DivTournament', 'DivId', 'DivDescription', 'DivAthlete', 'DivViewOrder'],
        'Classes' => ['ClTournament', 'ClId', 'ClDescription', 'ClAthlete', 'ClViewOrder'],
        'Countries' => ['CoId', 'CoTournament', 'CoCode', 'CoName', 'CoNameComplete'],
        'Entries' => ['EnId', 'EnTournament', 'EnDivision', 'EnClass', 'EnAgeClass', 'EnSubClass', 'EnCountry', 'EnCode', 'EnName', 'EnFirstName', 'EnSex', 'EnDob', 'EnStatus', 'EnIndClEvent', 'EnTeamClEvent', 'EnIndFEvent', 'EnTeamFEvent', 'EnTeamMixEvent', 'EnAthlete', 'EnOdfShortname'],
        'Qualifications' => ['QuId', 'QuSession', 'QuScore'],
        'Session' => ['SesTournament', 'SesOrder', 'SesType', 'SesName'],
    ];
    echo ('<h2>' . t('Schema-Check gegen die ianseo-Datenbank') . '</h2><p class="info">' . t('Fehlende Spalten werden beim Einfügen übersprungen; fehlende Pflichtspalten (Id/Tournament/Name) müssten angepasst werden.') . '</p><div class="box"><table><tbody>');
    foreach ($need as $t => $cols) {
        try { $have = array_column(idb()->query("SHOW COLUMNS FROM `$t`")->fetchAll(), 'Field'); $miss = array_diff($cols, $have);
              echo '<tr><td>' . $t . '</td><td>' . ($miss ? ('<span class="tag open">' . t('fehlt:') . ' ') . e(implode(', ', $miss)) . '</span>' : ('<span class="tag paid">' . t('OK') . '</span>')) . '</td></tr>'; }
        catch (Throwable $x) { echo '<tr><td>' . $t . ('</td><td><span class="tag open">' . t('Tabelle nicht gefunden') . '</span></td></tr>'); }
    }
    echo '</tbody></table></div>';
}
// ---- Statistik je Turnier / statistics per tournament ----
if ($p === 'stats') {
    $ev = get_event((int)($_GET['id'] ?? 0));
    if (!can_view($ev)) deny();
    // Filterbar sind nur Durchgang und Zahlung / only session and payment can be filtered
    $f = entry_filter_params($_GET);
    $f['q'] = $f['div'] = $f['cls'] = $f['st'] = $f['nw'] = $f['lc'] = '';
    $fq = entry_filter_query($f);
    [$st, $opt, $sessions, $srows] = stats_data($ev, $f);
    $id = (int)$ev['id'];
    $isOem = $ev['kind'] === 'oem';
    $t = $st['total'];
    $zero = ['n' => 0, 'paid' => 0, 'open' => 0, 'starter' => 0, 'wait' => 0, 'nw' => 0];
    event_head($ev);

    $pct = fn(array $c) => $c['n'] ? (int)round(100 * $c['paid'] / $c['n']) : 0;
    $bar = fn(array $c) => '<span class="bar" title="' . $pct($c) . ' % bezahlt"><i style="width:' . $pct($c) . '%"></i></span> <small>' . $pct($c) . ' %</small>';
    // Tabellenzeile: Anmeldungen, bezahlt, nicht bezahlt, Anteil / table row: registrations, paid, unpaid, share
    $row = function (string $label, array $c, bool $sum = false) use ($bar) {
        $h = '<tr' . ($sum ? ' class="sum"' : '') . '><td>' . $label . '</td>';
        $h .= '<td class="sn">' . $c['n'] . '</td><td class="sn">' . $c['paid'] . '</td><td class="sn">' . $c['open'] . '</td>';
        return $h . '<td>' . $bar($c) . '</td></tr>';
    };
    $head = fn(string $first) => '<thead><tr><th>' . $first . ('</th><th class="sn">' . t('Anmeldungen') . '</th><th class="sn">' . t('bezahlt') . '</th><th class="sn">' . t('nicht bezahlt') . '</th><th>' . t('Anteil bezahlt') . '</th></tr></thead>');
    $name = fn(string $k, array $map) => e(stat_label($k, $map));

    // Kopf und Filter / header and filter
    $sessionOptions = '';
    foreach ($sessions as $x) {
        $sel = (int)$f['ses'] === (int)$x['id'] ? ' selected' : '';
        $sessionOptions .= '<option value="' . $x['id'] . '"' . $sel . '>' . e($x['no'] . ($x['name'] !== '' ? ' – ' . $x['name'] : '')) . '</option>';
    }
    $payOptions = ('<option value="">' . t('alle') . '</option>');
    $payOptions .= '<option value="1"' . ($f['z'] === '1' ? ' selected' : '') . ('>' . t('nur bezahlt') . '</option>');
    $payOptions .= '<option value="0"' . ($f['z'] === '0' ? ' selected' : '') . ('>' . t('nur nicht bezahlt') . '</option>');
    echo ('<h3>' . t('Statistik') . '</h3><div class="tbar"><a class="btn sm ghost" href="?p=statscsv&id=') . $id . ($fq !== '' ? '&' . $fq : '') . ('">' . t('Statistik als CSV') . '</a>');
    if (can_cash($ev)) echo ' <a class="btn sm ghost" href="?p=mail&id=' . $id . ('">' . t('Rundmail') . '</a>');
    echo '</div>';
    echo '<form method="get" class="box filt"><input type="hidden" name="p" value="stats"><input type="hidden" name="id" value="' . $id . '">';
    echo ('<label>' . t('Durchgang') . '<select name="ses"><option value="">' . t('alle') . '</option>') . $sessionOptions . '</select></label>';
    echo ('<label>' . t('Zahlung') . '<select name="z">') . $payOptions . '</select></label>';
    echo ('<button class="sm">' . t('Anzeigen') . '</button>');
    if ($fq !== '') echo ' <a href="?p=stats&id=' . $id . ('">' . t('Zurücksetzen') . '</a>');
    echo '</form>';

    if ($t['n'] === 0) {
        echo '<p class="empty">' . ($fq !== '' ? t('Keine Anmeldungen für diese Auswahl.') : t('Noch keine Anmeldungen.')) . '</p>';
    } else {
        $divKeys = stat_keys(array_keys($st['div']), $opt['div']);
        $clsKeys = stat_keys(array_keys($st['cls']), $opt['cls']);

        // Überblick / overview
        echo ('<div class="box scroll"><table class="stat"><thead><tr><th class="sn">' . t('Anmeldungen') . '</th><th class="sn">' . t('bezahlt') . '</th><th class="sn">' . t('nicht bezahlt') . '</th><th class="sn">' . t('Starter') . '</th><th class="sn">' . t('Warteliste') . '</th>');
        if ($isOem) echo ('<th class="sn">' . t('Nachweis verifiziert') . '</th>');
        echo ('<th>' . t('Anteil bezahlt') . '</th></tr></thead><tbody><tr>');
        echo '<td class="sn">' . $t['n'] . '</td><td class="sn">' . $t['paid'] . '</td><td class="sn">' . $t['open'] . '</td><td class="sn">' . $t['starter'] . '</td><td class="sn">' . $t['wait'] . '</td>';
        if ($isOem) echo '<td class="sn">' . $t['nw'] . ' / ' . $t['n'] . '</td>';
        echo '<td>' . $bar($t) . '</td></tr></tbody></table></div>';

        [$xf, $sum] = extra_stats($ev, $srows);
        if (fees_used($ev))
            echo '<h4>' . t('Beträge') . '</h4><div class="box scroll"><table class="stat"><thead><tr><th class="sn">' . t('Gesamt') . '</th><th class="sn">' . t('bezahlt') . '</th><th class="sn">' . t('offen') . '</th></tr></thead><tbody><tr><td class="sn">' . money($sum['all'], lang()) . '</td><td class="sn">' . money($sum['paid'], lang()) . '</td><td class="sn">' . money($sum['open'], lang()) . '</td></tr></tbody></table></div>';
        foreach ($xf as $label => $vals) {
            echo '<h4>' . e($label) . '</h4><div class="box scroll"><table class="stat">' . $head(t('Auswahl')) . '<tbody>';
            foreach ($vals as $v => $c) echo $row(e((string)$v), $c + ['open' => $c['n'] - $c['paid']]);
            echo '</tbody></table></div>';
        }

        // Je Durchgang / per session
        echo ('<h4>' . t('Je Durchgang') . '</h4><div class="box scroll"><table class="stat"><thead><tr><th>' . t('Durchgang') . '</th><th class="sn">' . t('Anmeldungen') . '</th><th class="sn">' . t('bezahlt') . '</th><th class="sn">' . t('nicht bezahlt') . '</th><th class="sn">' . t('Starter / Plätze') . '</th><th class="sn">' . t('Warteliste') . '</th></tr></thead><tbody>');
        foreach ($sessions as $x) {
            if ($f['ses'] && (int)$x['id'] !== (int)$f['ses']) continue;
            $c = $st['ses'][$x['id']] ?? $zero;
            $places = (int)$x['capacity'] > 0 ? ' / ' . (int)$x['capacity'] : '';
            echo '<tr><td>' . e($x['no'] . ($x['name'] !== '' ? ' – ' . $x['name'] : '')) . '</td>';
            echo '<td class="sn">' . $c['n'] . '</td><td class="sn">' . $c['paid'] . '</td><td class="sn">' . $c['open'] . '</td>';
            echo '<td class="sn">' . $c['starter'] . $places . '</td><td class="sn">' . $c['wait'] . '</td></tr>';
        }
        echo '</tbody></table></div>';

        // Je Bogenklasse und je Altersklasse / per division and per age class
        echo ('<h4>' . t('Je Bogenklasse') . '</h4><div class="box scroll"><table class="stat">') . $head(t('Bogenklasse')) . '<tbody>';
        foreach ($divKeys as $d) echo $row($name($d, $opt['div']), $st['div'][$d]);
        echo $row(t('Gesamt'), $t, true) . '</tbody></table></div>';
        echo ('<h4>' . t('Je Altersklasse') . '</h4><div class="box scroll"><table class="stat">') . $head(t('Altersklasse')) . '<tbody>';
        foreach ($clsKeys as $c) echo $row($name($c, $opt['cls']), $st['cls'][$c]);
        echo $row(t('Gesamt'), $t, true) . '</tbody></table></div>';

        // Matrix Bogenklasse x Altersklasse / matrix division x age class
        echo ('<h4>' . t('Bogenklasse × Altersklasse (Anzahl Schützen)') . '</h4><div class="box scroll"><table class="stat"><thead><tr><th>' . t('Bogenklasse') . '</th>');
        foreach ($clsKeys as $c) echo '<th class="sn" title="' . e(stat_label($c, $opt['cls'])) . '">' . e($c) . '</th>';
        echo ('<th class="sn">' . t('Gesamt') . '</th></tr></thead><tbody>');
        foreach ($divKeys as $d) {
            echo '<tr><td>' . $name($d, $opt['div']) . '</td>';
            foreach ($clsKeys as $c) {
                $n = $st['combo'][$d][$c]['n'] ?? 0;
                echo '<td class="sn' . ($n ? '' : ' z') . '">' . ($n ?: '·') . '</td>';
            }
            echo '<td class="sn"><strong>' . $st['div'][$d]['n'] . '</strong></td></tr>';
        }
        echo ('<tr class="sum"><td>' . t('Gesamt') . '</td>');
        foreach ($clsKeys as $c) echo '<td class="sn">' . $st['cls'][$c]['n'] . '</td>';
        echo '<td class="sn">' . $t['n'] . '</td></tr></tbody></table></div>';

        // Kombinationen im Detail / combinations in detail
        echo ('<h4>' . t('Kombinationen im Detail (bezahlt / nicht bezahlt)') . '</h4><div class="box scroll"><table class="stat">') . $head(t('Bogenklasse / Altersklasse')) . '<tbody>';
        foreach ($divKeys as $d) {
            foreach (stat_keys(array_keys($st['combo'][$d]), $opt['cls']) as $c) {
                echo $row($name($d, $opt['div']) . ' / ' . $name($c, $opt['cls']), $st['combo'][$d][$c]);
            }
        }
        echo '</tbody></table></div>';
    }
}

// ---- Rundmail (alle, je Durchgang, je Klasse, bezahlt / nicht bezahlt) / bulk mail ----
if ($p === 'mail') {
    $ev = get_event((int)($_GET['id'] ?? 0));
    if (!can_cash($ev)) deny();
    $f = entry_filter_params($_GET);
    $fq = entry_filter_query($f);
    $id = (int)$ev['id'];
    $all = event_entries($ev);
    $rows = filter_entries($ev, $all, $f);
    $dr = $_SESSION['mass_draft'][$id] ?? [];
    $tp = $dr['tpl'] ?? [];
    $emails = [];
    foreach ($rows as $r) {
        if (filter_var($r['email'], FILTER_VALIDATE_EMAIL)) $emails[mb_strtolower((string)$r['email'])] = 1;
    }
    event_head($ev);
    // Schnellauswahl als Link mit Filter / quick selection as a link with a filter
    $chip = function (string $label, string $query) use ($fq, $id) {
        $class = $fq === $query ? 'tag paid' : 'tag';
        $url = '?p=mail&id=' . $id . ($query !== '' ? '&' . $query : '');
        return '<a class="' . $class . '" href="' . $url . '">' . $label . '</a>';
    };
    echo ('<h3>' . t('Rundmail') . '</h3><div class="tbar"><a class="btn sm ghost" href="?p=stats&id=') . $id . ('">' . t('Statistik') . '</a></div>');
    if (empty(mail_cfg()['enabled'])) {
        echo ('<p class="msg err">' . t('Der E-Mail-Versand ist nicht aktiviert (Administrator: Einstellungen → Mailserver). Ohne Mailserver können keine Rundmails gesendet werden.') . '</p>');
    }
    echo ('<p>' . t('Schnellauswahl:') . ' ') . $chip(t('alle'), '') . ' ' . $chip(t('nicht bezahlt'), 'z=0') . ' ' . $chip(t('bezahlt'), 'z=1') . '</p>';
    echo filter_form($ev, 'mail', $all, $f, t('Empfänger auswählen'));
    ?>
    <form method="post" class="box stack" style="max-width:none"><?= tf() ?>
      <input type="hidden" name="a" value="send_mass"><input type="hidden" name="id" value="<?= (int)$ev['id'] ?>">
      <?php foreach ($f as $k => $v) if ($v !== '' && $v !== 0) echo '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">'; ?>
      <h4><?= t('Empfänger:') ?> <?= count($rows) ?> <?= count($rows) === 1 ? t('Anmeldung') : t('Anmeldungen') ?> (<?= count($emails) ?> <?= t('verschiedene E-Mail-Adressen)') ?></h4>
      <?php if (!$rows): ?>
        <p class="empty"><?= t('Keine Anmeldungen für diese Auswahl.') ?></p>
      <?php else: ?>
        <label><input type="checkbox" checked onclick="var a=this.checked;document.querySelectorAll('.selc:not(:disabled)').forEach(function(c){c.checked=a})"> <?= t('alle auswählen / abwählen') ?></label>
        <div class="scroll" style="max-height:22rem;overflow:auto"><table><thead><tr><th></th><th><?= t('Name') ?></th><th><?= t('Durchgang') ?></th><th><?= t('Bogen-/Altersklasse') ?></th><th><?= t('E-Mail') ?></th><th><?= t('Zahlung') ?></th></tr></thead><tbody>
        <?php foreach ($rows as $r): $ok = (bool)filter_var($r['email'], FILTER_VALIDATE_EMAIL); ?>
          <tr><td><input type="checkbox" class="selc" name="sel[]" value="<?= (int)$r['id'] ?>"<?= $ok ? ' checked' : ' disabled' ?>></td><td><?= e($r['lastname'] . ' ' . $r['firstname']) ?></td><td><?= e($r['no']) ?></td><td><?= e($r['division'] . ' / ' . $r['class']) ?></td><td><?= e($r['email']) ?><?= $ok ? '' : (' <span class="tag open">' . t('ungültig') . '</span>') ?></td><td><span class="tag <?= $r['paid'] ? 'paid' : 'open' ?>"><?= $r['paid'] ? 'bezahlt' : 'offen' ?></span></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <h4><?= t('Nachricht') ?></h4>
        <label><?= t('Betreff') ?><input name="s_de" required maxlength="200" value="<?= e($tp['de']['s'] ?? '') ?>"></label>
        <label><?= t('Text') ?><textarea name="b_de" rows="10" required><?= e($tp['de']['b'] ?? '') ?></textarea></label>
        <details><summary><?= t('Englische Fassung (optional – wird für Anmeldungen in englischer Sprache verwendet, sonst der deutsche Text)') ?></summary>
          <label><?= t('Subject') ?><input name="s_en" maxlength="200" value="<?= e($tp['en']['s'] ?? '') ?>"></label>
          <label><?= t('Text') ?><textarea name="b_en" rows="8"><?= e($tp['en']['b'] ?? '') ?></textarea></label>
        </details>
        <p class="info"><?= t('Platzhalter (je Empfänger ersetzt): {vorname} {nachname} {name} {turnier} {durchgang} {verein} {lizenz} {bogenklasse} {altersklasse} {ref} {verwendungszweck} {zahlungsinfo} {paypal} {anmeldeschluss} {anmeldestart} {nenngeld} {betrag} {organisation} (Groß-/Kleinschreibung egal).') ?><br>
          <?= t('Beispiel Zahlungserinnerung: „Hallo {vorname}, für „{turnier}“ ist noch keine Zahlung eingegangen. Nenngeld: {nenngeld}, Verwendungszweck: {verwendungszweck} {zahlungsinfo}“') ?></p>
        <label><input type="checkbox" name="dedupe" value="1"<?= ($dr['dedupe'] ?? true) ? ' checked' : '' ?>> <?= t('Pro E-Mail-Adresse nur eine Mail senden (Platzhalter beziehen sich dann auf die erste Anmeldung dieser Adresse)') ?></label>
        <label><input type="checkbox" name="copy" value="1"<?= ($dr['copy'] ?? true) ? ' checked' : '' ?>> <?= t('Kopie an mich senden') ?></label>
        <p class="info"><?= t('Antworten der Empfänger gehen an die E-Mail-Adresse deines Kontos (Mein Konto), sonst an die Organisationsleitung. Jede Rundmail wird im Protokoll vermerkt (höchstens 500 Anmeldungen pro Versand).') ?></p>
        <div><button name="test" value="1" class="ghost"><?= t('Testmail an mich') ?></button>
        <button onclick="var n=document.querySelectorAll('.selc:checked').length;return n>0&amp;&amp;confirm(<?= e(json_encode(t('Rundmail jetzt an {n} ausgewählte Anmeldung(en) senden?'), JSON_UNESCAPED_UNICODE)) ?>.replace('{n}',n))"><?= t('Rundmail senden') ?></button></div>
      <?php endif; ?>
    </form>
    <?php
}

if (!in_array($p, ['events', 'event', 'entries', 'edit', 'stats', 'mail', 'users', 'user', 'master', 'athlete', 'settings', 'check', 'log'], true)) echo ('<h2>' . t('Seite nicht gefunden') . '</h2><p><a href="admin.php">' . t('Zur Turnierliste') . '</a></p>');
} catch (Throwable $x) {
    error_log('[anmeldung] ' . $x);
    echo ('<div class="msg err"><strong>' . t('Fehler:') . '</strong> ') . e($x->getMessage()) . ' (' . e(basename($x->getFile())) . ':' . (int)$x->getLine() . ')</div>';
}
page_foot();