<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – MIT-Lizenz, siehe LICENSE – RevStand 20270102-v10.5 */
require __DIR__ . '/lib.php';
$events = sort_events_by_date(q("SELECT * FROM reg_events WHERE published=1 ORDER BY id DESC")->fetchAll());
$ev = null; $eid = (int)($_GET['e'] ?? 0);
foreach ($events as $x) if ($x['id'] == $eid || (!$eid && count($events) == 1)) $ev = $x;

$err = []; $qualAuto = false; $done = null; $purpose = ''; $f = []; $foreign = false;
$doneTeam = null; $team = null; $teamMode = false;
$mediaReq = setting('media_required') !== '0';                                   // Foto-/Filmzustimmung verpflichtend (Standard)
$autofill = setting('autofill') === '1' && athletes_available();
if ($ev) {
    $sessions = q("SELECT * FROM reg_sessions WHERE event_id=? ORDER BY no", [$ev['id']])->fetchAll();
    $opts = ianseo_opts((int)$ev['to_id']);
    $oem = $ev['kind'] === 'oem';
    // Turnierart Mannschaft: NUR Mannschaftsanmeldung, sonst NUR Einzelanmeldung / team kind: ONLY team registration, otherwise ONLY individual registration
    $teamMode = is_team_event($ev);
    $clubs = q("SELECT * FROM reg_clubs ORDER BY name")->fetchAll();
    $clubMap = array_column($clubs, null, 'code');
    $isOpen = event_is_open($ev);
    // ---- Mannschaftsanmeldung: Mannschaftsname + 3 Schützen mit Lizenz / team registration: team name + 3 archers with licence ----
    if ($isOpen && $teamMode && $_SERVER['REQUEST_METHOD'] === 'POST') {
        post_guard();
        if (($_POST['website'] ?? '') !== '') exit;                              // Honeypot
        $team = [
            'name' => mb_substr(trim((string)($_POST['team_name'] ?? '')), 0, 60),
            'sid' => (int)($_POST['sid'] ?? 0),
            'email' => trim((string)($_POST['email'] ?? '')),
            'p' => [],
        ];
        $ses = null;
        foreach ($sessions as $s) if ($s['id'] == $team['sid']) $ses = $s;
        if ($team['name'] === '') $err[] = t('Bitte einen Mannschaftsnamen eingeben.');
        if (!filter_var($team['email'], FILTER_VALIDATE_EMAIL)) $err[] = t('E-Mail-Adresse ungültig.');
        if (!$ses) $err[] = t('Bitte einen Durchgang wählen.');
        elseif (!session_is_open($ev, $ses)) $err[] = t('Für diesen Durchgang ist die Anmeldung geschlossen.');
        for ($i = 1; $i <= 3; $i++) {
            $pf = [];
            foreach (['firstname', 'lastname', 'dob', 'club', 'license', 'division', 'class'] as $k) $pf[$k] = trim((string)($_POST["s{$i}_$k"] ?? ''));
            $pf['sex'] = (int)($_POST["s{$i}_sex"] ?? -1);
            $pf['club_sel'] = trim((string)($_POST["s{$i}_club_code"] ?? ''));
            $pf['club_code'] = '';
            $pf['country'] = '';
            $pf['lic_check'] = '';
            $pf['wheelchair'] = !empty($_POST["s{$i}_wheelchair"]) ? 1 : 0;   // Rollstuhlfahrer:in – 2 Startplätze
            $pf['email'] = $team['email'];
            $pre = t('Schütze/Schützin') . ' ' . $i . ': ';
            if ($clubs) {
                if ($pf['club_sel'] === '') {
                    $err[] = $pre . t('Bitte einen Verein wählen (oder „Anderer Verein“).');
                } elseif ($pf['club_sel'] !== 'other') {
                    if (isset($clubMap[$pf['club_sel']])) {
                        $pf['club_code'] = $pf['club_sel'];
                        $pf['club'] = $clubMap[$pf['club_sel']]['name'];
                    } else {
                        $err[] = $pre . t('Verein ungültig.');
                    }
                }
            }
            if ($pf['firstname'] === '' || $pf['lastname'] === '') $err[] = $pre . t('Vor- und Nachname sind Pflicht.');
            if ($pf['license'] === '') $err[] = $pre . t('Lizenznummer ist Pflicht.');
            if (!in_array($pf['sex'], [0, 1], true)) $err[] = $pre . t('Bitte Geschlecht wählen.');
            if ($pf['dob'] !== '') {
                $d = DateTime::createFromFormat('Y-m-d', $pf['dob']);
                if (!$d || $d->format('Y-m-d') !== $pf['dob'] || $pf['dob'] > date('Y-m-d')) $err[] = $pre . t('Geburtsdatum ungültig.');
            }
            if ($opts['div'] && !isset($opts['div'][$pf['division']])) $err[] = $pre . t('Bitte Bogenklasse wählen.');
            if ($opts['cls'] && !isset($opts['cls'][$pf['class']])) {
                $err[] = $pre . t('Bitte Altersklasse wählen.');
            } elseif (in_array($pf['sex'], [0, 1], true) && ($opts['clsex'][$pf['class']] ?? -1) >= 0 && (int)$opts['clsex'][$pf['class']] !== $pf['sex']) {
                $err[] = $pre . t('Diese Altersklasse passt nicht zum gewählten Geschlecht.');
            }
            if ($ses && $ses['divisions'] !== '' && !in_array($pf['division'], explode(',', $ses['divisions']), true)) {
                $err[] = $pre . t('Diese Bogenklasse ist in diesem Durchgang nicht zugelassen.');
            }
            $team['p'][$i] = $pf;
        }
        if (empty($_POST['privacy'])) $err[] = t('Bitte der Datenschutzerklärung und der Datenverarbeitung zustimmen.');
        $media = !empty($_POST['media']) ? 1 : 0;
        if ($mediaReq && !$media) $err[] = t('Bitte der Nutzung von Foto-, Bild- und Filmmaterial gemäß Ausschreibung zustimmen.');
        $xv = extra_read($ev, $_POST['extra'] ?? [], $err);
        // Lizenz, Name und Verein gegen die Schützenliste prüfen / check licence, name and club against the athlete list
        if (!$err) {
            foreach ([1, 2, 3] as $i) {
                if ($m = athlete_check($team['p'][$i])) $err[] = t('Schütze/Schützin') . ' ' . $i . ': ' . $m;
                elseif ($m = licence_required_error($ev, $team['p'][$i])) $err[] = $m;
            }
        }
        // Doppelte Personen in der Mannschaft und im Durchgang / duplicate people in the team and in the session
        if (!$err && $ses) {
            foreach ([[1, 2], [1, 3], [2, 3]] as [$a, $c2]) {
                $pa = $team['p'][$a];
                $pc = $team['p'][$c2];
                $sameName = mb_strtolower($pa['firstname'] . '|' . $pa['lastname'] . '|' . $pa['dob']) === mb_strtolower($pc['firstname'] . '|' . $pc['lastname'] . '|' . $pc['dob']);
                if ($sameName || $pa['license'] === $pc['license']) $err[] = t('Schütze/Schützin %d und %d sind dieselbe Person.', $a, $c2);
            }
            foreach ($team['p'] as $i => $pf) {
                $dob = $pf['dob'] !== '' ? $pf['dob'] : null;
                if (entry_duplicate((int)$ev['id'], $pf['license'], $pf['firstname'], $pf['lastname'], $dob, $pf['division'], $pf['class']))
                { $err[] = t('Schütze/Schützin') . ' ' . $i . ': ' . duplicate_message($opts, $pf['class']); $dupTeam = true; }
            }
        }
        if (!empty($dupTeam)) $team = null;                                        // Formular leeren
        if (!$err && $ses) {
            $pdo = db();
            $refs = [];
            $purposes = [];
            $pdo->beginTransaction();
            try {
                q("INSERT INTO reg_teams (event_id,session_id,name,created) VALUES (?,?,?,?)", [$ev['id'], $ses['id'], $team['name'], date('Y-m-d H:i:s')]);
                $teamId = (int)$pdo->lastInsertId();
                foreach ($team['p'] as $i => $pf) {
                    $dob = $pf['dob'] !== '' ? $pf['dob'] : null;
                    // Mannschaftsschützen brauchen bei ÖM/ÖSTM keinen Nachweis / team archers need no evidence at Austrian championships
                    $sql = "INSERT INTO reg_entries (event_id,session_id,firstname,lastname,sex,dob,club,license,email,division,class,qtype,q1,q2,q3,qy,qe,club_code,lic_check,country,lang,consent_at,consent_media,wheelchair,team_id,qual_ok,qual_ok_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
                    q($sql, [$ev['id'], $ses['id'], $pf['firstname'], $pf['lastname'], $pf['sex'], $dob, $pf['club'], $pf['license'], $pf['email'], $pf['division'], $pf['class'],
                        null, '', '', '', '', '', $pf['club_code'], $pf['lic_check'], '', lang(), date('Y-m-d H:i:s'), $media, $pf['wheelchair'], $teamId, 0, '']);
                    $newId = (int)$pdo->lastInsertId();
                    extra_save($newId, $xv);
                    $pf['amount'] = calc_amount($ev, $pf['class'], $i === 1 ? $xv : []); $team['p'][$i]['amount'] = $pf['amount'];
                    amount_save($newId, $pf['amount']);
                    $refs[$i] = ref_code((int)$ev['id'], $newId);
                    $purposes[$i] = purpose_text($ev, $pf, $refs[$i]);
                    log_event('anmeldung', (int)$ev['id'], $newId, $pf['lastname'] . ' ' . $pf['firstname'] . ', Mannschaft ' . $team['name'] . ', ' . ($ses['name'] ?: 'Durchgang ' . $ses['no']) . ', ' . $pf['division'] . '/' . $pf['class'], 'Teilnehmer/in');
                }
                $pdo->commit();
            } catch (Throwable $x) {
                $pdo->rollBack();
                error_log('[anmeldung] Mannschaft: ' . $x->getMessage());
                $err[] = t('Die Anmeldung konnte nicht gespeichert werden.');
            }
        }
        if (!$err && $ses) {
            // Eine Bestätigung an die Kontaktadresse mit allen drei Verwendungszwecken / one confirmation to the contact address with all three payment references
            $first = $team['p'][1];
            $total = array_sum(array_column($team['p'], 'amount'));
            $first['amount'] = $total;
            [$ms, $mb] = mail_render($ev, 'reg', lang(), mail_vars($ev, $first, $ses, $refs[1], lang()));
            $extra = "\n\n" . t('Mannschaft') . ': ' . $team['name'] . "\n";
            foreach ($team['p'] as $i => $pf) $extra .= $i . '. ' . $pf['lastname'] . ' ' . $pf['firstname'] . ' – ' . t('Verwendungszweck') . ': ' . $purposes[$i] . (fees_used($ev) ? ' – ' . money($pf['amount'], lang()) : '') . "\n";
            send_mail($team['email'], $ms, $mb . $extra, null, (int)$ev['id']);
            if (event_orga_recipients($ev)) {
                $body = "Neue Mannschaftsanmeldung zu \"{$ev['title']}\"\n\nMannschaft: {$team['name']}\nDurchgang: " . ($ses['name'] ?: $ses['no']) . "\nE-Mail: {$team['email']}\n\n";
                foreach ($team['p'] as $i => $pf) $body .= $i . '. ' . $pf['lastname'] . ' ' . $pf['firstname'] . ', ' . $pf['club'] . ', Lizenz ' . $pf['license'] . ', ' . $pf['division'] . '/' . $pf['class'] . ' (' . $refs[$i] . ")\n";
                notify_orga($ev, 'Neue Mannschaftsanmeldung: ' . $ev['title'], $body . "\nZahlung ist noch offen (Warteliste).");
            }
            $rows = [];
            foreach ($team['p'] as $i => $pf) $rows[] = [$pf['lastname'] . ' ' . $pf['firstname'], $purposes[$i] . (fees_used($ev) ? ' – ' . money($pf['amount'], lang()) : '')];
            $doneTeam = ['name' => $team['name'], 'rows' => $rows, 'total' => $total];
            unset($_POST['extra']);
            $team = null;
        }
    }
    if ($isOpen && !$teamMode && $_SERVER['REQUEST_METHOD'] === 'POST') {
        post_guard();
        if (($_POST['website'] ?? '') !== '') exit;                              // Honeypot
        foreach (['firstname', 'lastname', 'dob', 'club', 'license', 'email', 'division', 'class', 'q1', 'q2', 'q3', 'qy', 'qe', 'note'] as $k) $f[$k] = trim((string)($_POST[$k] ?? ''));
        $f['sex'] = (int)($_POST['sex'] ?? -1); $f['sid'] = (int)($_POST['sid'] ?? 0); $f['qtype'] = (int)($_POST['qtype'] ?? 0);
        $foreign = !empty($ev['allow_foreign']) && !empty($_POST['foreign']);
        if (empty($ev['allow_nolic']) && empty($ev['allow_foreign']) && trim((string)($_POST['license'] ?? '')) === '') $err[] = t('Lizenznummer ist Pflicht.');                                     // Ausländer: keine österreichische Lizenzprüfung
        $f['country'] = $foreign ? strtoupper(trim((string)($_POST['country'] ?? ''))) : '';
        $f['club_sel'] = trim((string)($_POST['club_code'] ?? '')); $f['club_code'] = '';
        $f['wheelchair'] = !empty($_POST['wheelchair']) ? 1 : 0;                      // Rollstuhlfahrer:in – 2 Startplätze
        if ($clubs && !$foreign) {
            if ($f['club_sel'] === '') $err[] = t('Bitte einen Verein wählen (oder „Anderer Verein“).');
            elseif ($f['club_sel'] !== 'other') {
                if (isset($clubMap[$f['club_sel']])) { $f['club_code'] = $f['club_sel']; $f['club'] = $clubMap[$f['club_sel']]['name']; } else $err[] = t('Verein ungültig.');
            }
        }
        if ($foreign) {
            if (!preg_match('/^[A-Z]{3}$/', $f['country'])) $err[] = t('Bitte das Land als 3-Buchstaben-Code angeben (z. B. GER).');
            elseif ($f['country'] === 'AUT') $err[] = t('Für österreichische Schützen bitte das Häkchen „Ausländische/r Schütze/in“ entfernen.');
        }
        $ses = null; foreach ($sessions as $s) if ($s['id'] == $f['sid']) $ses = $s;
        if ($ses && !session_is_open($ev, $ses)) $err[] = t('Für diesen Durchgang ist die Anmeldung geschlossen.');
        $nolic = !empty($ev['allow_nolic']) && !empty($_POST['nolic']);
        $f['lic_check'] = $foreign ? 'ausland' : '';
        if ($nolic) $f['license'] = '';
        elseif (!empty($ev['allow_nolic']) && !$foreign && $f['license'] === '') $err[] = t('Bitte Lizenznummer eingeben oder „Keine Lizenz“ ankreuzen.');
        if ($f['firstname'] === '' || $f['lastname'] === '') $err[] = t('Vor- und Nachname sind Pflicht.');
        if (!in_array($f['sex'], [0, 1], true)) $err[] = t('Bitte Geschlecht wählen.');
        if ($f['dob'] !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $f['dob']);
            if (!$d || $d->format('Y-m-d') !== $f['dob'] || $f['dob'] > date('Y-m-d')) $err[] = t('Geburtsdatum ungültig.');
        }
        if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $err[] = t('E-Mail-Adresse ungültig.');
        if (!$ses) $err[] = t('Bitte einen Durchgang wählen.');
        if ($opts['div'] && !isset($opts['div'][$f['division']])) $err[] = t('Bitte Bogenklasse wählen.');
        if ($opts['cls'] && !isset($opts['cls'][$f['class']])) $err[] = t('Bitte Altersklasse wählen.');
        elseif (in_array($f['sex'], [0, 1], true) && ($opts['clsex'][$f['class']] ?? -1) >= 0 && (int)$opts['clsex'][$f['class']] !== $f['sex']) $err[] = t('Diese Altersklasse passt nicht zum gewählten Geschlecht.');
        if ($ses && $ses['divisions'] !== '' && !in_array($f['division'], explode(',', $ses['divisions']), true)) $err[] = t('Diese Bogenklasse ist in diesem Durchgang nicht zugelassen.');
        if (!$oem) { $f['qtype'] = 0; $f['q1'] = $f['q2'] = $f['q3'] = $f['qy'] = $f['qe'] = ''; }
        if (empty($_POST['privacy'])) $err[] = t('Bitte der Datenschutzerklärung und der Datenverarbeitung zustimmen.');
        $media = !empty($_POST['media']) ? 1 : 0;
        if ($mediaReq && !$media) $err[] = t('Bitte der Nutzung von Foto-, Bild- und Filmmaterial gemäß Ausschreibung zustimmen.');
        $xv = extra_read($ev, $_POST['extra'] ?? [], $err);
        $dob = $f['dob'] !== '' ? $f['dob'] : null;
        if (!$err && !$nolic && !$foreign && ($m = athlete_check($f))) $err[] = $m;   // Lizenz, Name UND Verein gegen die Schützenliste
        elseif (!$err && !$foreign && ($m = licence_required_error($ev, $f))) $err[] = $m;   // ohne Lizenzzuordnung keine Anmeldung
        if ($oem && !$err) { [$qualAuto, $qm] = qual_apply($ev, $f); if ($qm !== '') $err[] = $qm; }   // automatischer Nachweis, sonst händisch
        if (!$err && $ses && entry_duplicate((int)$ev['id'], $nolic ? '' : $f['license'], $f['firstname'], $f['lastname'], $dob, $f['division'], $f['class'])) { $err[] = duplicate_message($opts, $f['class']); $f = []; $foreign = false; unset($_POST['nolic']); }   // Formular leeren
        if (!$err && $ses) {
            if ($foreign && $f['club'] === '') { $f['club'] = ioc_name($f['country'], 'de'); $f['club_code'] = $f['country']; }
            if ($nolic) { $f['license'] = next_nolic((int)$ev['id']); $f['lic_check'] = 'frei'; }
            q("INSERT INTO reg_entries (event_id,session_id,firstname,lastname,sex,dob,club,license,email,division,class,qtype,q1,q2,q3,qy,qe,club_code,lic_check,country,lang,consent_at,consent_media,wheelchair) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
              [$ev['id'], $ses['id'], $f['firstname'], $f['lastname'], $f['sex'], $dob, $f['club'], $f['license'], $f['email'], $f['division'], $f['class'],
               $oem ? $f['qtype'] : null, $f['q1'], $f['q2'], $f['q3'], $f['qy'], $f['qe'], $f['club_code'], $f['lic_check'], $f['country'], lang(), date('Y-m-d H:i:s'), $media, $f['wheelchair']]);
            $newId = (int)db()->lastInsertId();
            $done = ref_code((int)$ev['id'], $newId);
            extra_save($newId, $xv); unset($_POST['extra']);
            $f['amount'] = calc_amount($ev, $f['class'], $xv); amount_save($newId, $f['amount']); $doneAmount = $f['amount'];
            $note = mb_substr($f['note'], 0, 500);
            if ($note !== '') q("UPDATE reg_entries SET note=? WHERE id=?", [$note, $newId]);
            if ($qualAuto) q("UPDATE reg_entries SET qual_ok=1, qual_ok_at=?, qual_ok_by=? WHERE id=?", [date('Y-m-d H:i:s'), QUAL_AUTO_BY, $newId]);
            if ($qualAuto) log_event('nachweis_ok', (int)$ev['id'], $newId, $f['lastname'] . ' ' . $f['firstname'] . ' – ' . qual_text($f), QUAL_AUTO_BY);
            log_event('anmeldung', (int)$ev['id'], $newId, $f['lastname'] . ' ' . $f['firstname'] . ', ' . ($ses['name'] ?: 'Durchgang ' . $ses['no']) . ', ' . $f['division'] . '/' . $f['class'] . ($f['club'] !== '' ? ', ' . $f['club'] : ''), 'Teilnehmer/in');
            $purpose = purpose_text($ev, $f, $done);
            $pp = paypal_url($ev);
            [$ms, $mb] = mail_render($ev, 'reg', lang(), mail_vars($ev, $f, $ses, $done, lang()));
            send_mail($f['email'], $ms, $mb, null, (int)$ev['id']);
            notify_orga($ev, 'Neue Anmeldung: ' . $ev['title'],
                "Neue Anmeldung zu \"{$ev['title']}\" ($done)\n\n{$f['lastname']} {$f['firstname']}\nVerein: {$f['club']}" . ($f['country'] ? " ({$f['country']})" : '') . "\nLizenz: {$f['license']}\nBogenklasse/Altersklasse: {$f['division']} / {$f['class']}\nDurchgang: "
                . ($ses['name'] ?: $ses['no']) . "\nE-Mail: {$f['email']}" . ($oem ? "\nNachweis: " . qual_text($f) . ($qualAuto ? ' (automatisch bestätigt)' : ' (händisch – bitte im Backend prüfen)') : '') . "" . ($note !== '' ? "\nAnmerkung: $note" : '') . ($xv ? "\n" . extra_text(['extra' => json_encode($xv)]) : '') . "\n\nZahlung ist noch offen (Warteliste).");
            $f = []; $foreign = false; unset($_POST['nolic']);
        }
    }
}
// Formular für die Mannschaftsanmeldung: Mannschaftsname, Durchgang, Kontakt-E-Mail und 3 Schützen
// Form for the team registration: team name, session, contact e-mail and 3 archers
function team_form(array $c): void {
    $ev = $c['ev']; $opts = $c['opts']; $clubs = $c['clubs'];
    $t = $c['team'] ?? ['name' => '', 'sid' => 0, 'email' => '', 'p' => []];
    $docLink = $c['docLink'];
    ?>
    <details class="box regbox" <?= !empty($c['open']) ? 'open' : '' ?>><summary><?= e(t('Mannschaft anmelden')) ?></summary>
    <form method="post" class="reg"><?= tf() ?>
      <input type="hidden" name="mode" value="team">
      <input class="hp" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">

      <section class="sec"><h3><span class="num">1</span><?= e(t('Mannschaft')) ?></h3>
        <div class="grid">
          <label class="wide"><?= e(t('Mannschaftsname')) ?><input name="team_name" maxlength="60" value="<?= e($t['name']) ?>" required></label>
          <label><?= e(t('Durchgang')) ?><select name="sid" required><option value="">–</option>
            <?php foreach ($c['sessions'] as $s) {
                [$st, , $cap] = lists((int)$s['id']);
                $open = session_is_open($ev, $s);
                $label = ($s['name'] ?: t('Durchgang') . ' ' . $s['no']) . ' (' . ($cap ? places_used($st) . '/' . $cap . ' ' . t('Plätze') : count($st) . ' ' . t('Starter')) . ')' . ($open ? '' : ' – ' . t('Anmeldung geschlossen'));
                echo '<option value="' . $s['id'] . '" data-div="' . e($s['divisions']) . '"' . ($open ? '' : ' disabled') . ((int)$t['sid'] === (int)$s['id'] ? ' selected' : '') . '>' . e($label) . '</option>';
            } ?>
          </select></label>
          <label><?= e(t('E-Mail (nicht öffentlich)')) ?><input type="email" name="email" value="<?= e($t['email']) ?>" required></label>
        </div></section>

      <?php for ($i = 1; $i <= 3; $i++) {
          $p = $t['p'][$i] ?? [];
          $val = fn($k) => e($p[$k] ?? '');
          $sexSel = fn($v) => (($p['sex'] ?? -1) === $v) ? 'selected' : '';
          $cs = $p['club_sel'] ?? '';
          ?>
      <section class="sec"><h3><span class="num"><?= $i + 1 ?></span><?= e(t('Schütze/Schützin')) ?> <?= $i ?></h3>
        <div class="grid">
          <div><label><?= e(t('Lizenznummer')) ?><input name="s<?= $i ?>_license" maxlength="25" autocomplete="off" value="<?= $val('license') ?>" required></label>
            <?php if (!empty($c['autofill'])) { ?><p class="hint" id="lichint<?= $i ?>"><?= e(t('Lizenznummer eingeben – Name und Verein werden automatisch ergänzt.')) ?></p><?php } ?></div>
          <label><?= e(t('Vorname')) ?><input name="s<?= $i ?>_firstname" maxlength="30" value="<?= $val('firstname') ?>" required></label>
          <label><?= e(t('Nachname')) ?><input name="s<?= $i ?>_lastname" maxlength="30" value="<?= $val('lastname') ?>" required></label>
          <label><?= e(t('Geschlecht')) ?><select name="s<?= $i ?>_sex" required><option value="">–</option><option value="0" <?= $sexSel(0) ?>><?= e(t('Männlich')) ?></option><option value="1" <?= $sexSel(1) ?>><?= e(t('Weiblich')) ?></option></select></label>
          <label><?= e(t('Geburtsdatum (optional)')) ?><input type="date" name="s<?= $i ?>_dob" value="<?= $val('dob') ?>"></label>
          <?php if ($clubs) { ?>
          <label><?= e(t('Verein')) ?><select name="s<?= $i ?>_club_code" required><option value="">–</option>
            <?php foreach ($clubs as $cl) echo '<option value="' . e($cl['code']) . '"' . ($cs === (string)$cl['code'] ? ' selected' : '') . '>' . e($cl['name'] . ($cl['state_code'] !== '' ? ' (' . $cl['state_code'] . ')' : '')) . '</option>'; ?>
            <option value="other"<?= $cs === 'other' ? ' selected' : '' ?>><?= e(t('Anderer Verein / Einzelstarter')) ?></option></select></label>
          <label id="co<?= $i ?>"><?= e(t('Vereinsname (bei „Anderer Verein“ bzw. Ausland)')) ?><input name="s<?= $i ?>_club" maxlength="80" value="<?= $val('club') ?>"></label>
          <?php } else { ?>
          <label class="wide"><?= e(t('Verein')) ?><input name="s<?= $i ?>_club" maxlength="80" value="<?= $val('club') ?>"></label>
          <?php } ?>
          <label><?= e(t('Bogenklasse')) ?><select name="s<?= $i ?>_division" data-role="div" required><option value="">–</option>
            <?php foreach ($opts['div'] as $id => $d) echo '<option value="' . e($id) . '"' . (($p['division'] ?? '') === (string)$id ? ' selected' : '') . '>' . e($id . ' – ' . $d) . '</option>'; ?></select></label>
          <label><?= e(t('Altersklasse')) ?><select name="s<?= $i ?>_class" required><option value="">–</option>
            <?php foreach ($opts['cls'] as $id => $d) echo '<option value="' . e($id) . '" data-sex="' . (int)($opts['clsex'][$id] ?? -1) . '"' . (($p['class'] ?? '') === (string)$id ? ' selected' : '') . '>' . e($id . ' – ' . $d) . '</option>'; ?></select></label>
          <label class="wide chk"><input type="checkbox" name="s<?= $i ?>_wheelchair" value="1" <?= !empty($p['wheelchair']) ? 'checked' : '' ?>> <?= e(t('Rollstuhlfahrer:in (es werden 2 Startplätze reserviert)')) ?></label>
        </div></section>
      <?php } ?>

      <?php if (extra_defs($ev)) { ?>
      <section class="sec"><h3><span class="num">5</span><?= e(t('Sonderangaben')) ?></h3>
        <div class="grid">
          <?= extra_inputs($ev, (array)($_POST['extra'] ?? [])) ?>
        </div></section>

      <?php } ?>
      <section class="sec"><h3><span class="num"><?= extra_defs($ev) ? 6 : 5 ?></span><?= e(t('Zustimmung')) ?></h3>
        <div class="grid">
          <label class="wide chk"><input type="checkbox" name="privacy" value="1" required> <span><?= str_replace('%s', '<a href="datenschutz.php" target="_blank" rel="noopener">' . e(t('Datenschutzerklärung')) . '</a>', e(t('Ich habe die %s gelesen und stimme zu, dass meine Angaben zur Durchführung des Turniers verarbeitet werden.'))) ?></span></label>
          <label class="wide chk"><input type="checkbox" name="media" value="1" <?= $c['mediaReq'] ? 'required' : '' ?>> <span><?= str_replace('%s', $docLink !== '' ? $docLink : e(t('Ausschreibung')), e(t('Ich stimme der Nutzung von Foto-, Bild- und Filmmaterial (auch in sozialen Medien) durch den Veranstalter gemäß %s zu.'))) ?></span></label>
        </div></section>

      <button class="submit"><?= e(t('Mannschaft verbindlich anmelden')) ?></button>
    </form>
    <script>
    (function(){
      var s=document.querySelector('select[name=sid]');
      function divs(){var o=s.options[s.selectedIndex],x=o&&o.dataset.div?o.dataset.div.split(','):null;
        document.querySelectorAll('select[data-role=div]').forEach(function(d){
          for(var i=0;i<d.options.length;i++){var v=d.options[i].value,ok=!x||!v||x.indexOf(v)>-1;d.options[i].hidden=!ok;d.options[i].disabled=!ok;}
          if(d.selectedOptions[0]&&d.selectedOptions[0].disabled)d.value='';});}
      s.addEventListener('change',divs);divs();
      for(var n=1;n<=3;n++)(function(n){
        var xs=document.querySelector('select[name=s'+n+'_sex]'),xc=document.querySelector('select[name=s'+n+'_class]'),cs=document.querySelector('select[name=s'+n+'_club_code]'),co=document.getElementById('co'+n),al=[];
        function g(){var v=xs.value;for(var i=0;i<xc.options.length;i++){var o=xc.options[i],x=o.dataset.sex,ok=(v===''||!x||x==='-1'||x===v)&&(!al.length||!o.value||o.value==='G'||al.indexOf(o.value.toUpperCase())>-1);o.hidden=!ok;o.disabled=!ok;}
          if(xc.selectedOptions[0]&&xc.selectedOptions[0].disabled)xc.value='';}
        function c(){if(cs&&co)co.style.display=cs.value==='other'?'':'none';}
        xs.addEventListener('change',g);g();if(cs){cs.addEventListener('change',c);c();}
        <?php if (!empty($c['autofill'])) { ?>
        var li=document.querySelector('input[name=s'+n+'_license]'),h=document.getElementById('lichint'+n);
        li.addEventListener('change',function(){var v=li.value.trim();al=[];g();if(!v)return;
          fetch('lookup.php?lic='+encodeURIComponent(v)+'&lang=<?= lang() ?>',{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){
            h.textContent=r.msg||'';h.className='hint'+(r.ok?' ok':'');if(!r.ok)return;
            li.form.querySelectorAll('[name=s'+n+'_wheelchair],[name=privacy],[name=media]').forEach(function(c){c.checked=false});
            al=r.classes||[];g();document.querySelector('input[name=s'+n+'_firstname]').value=r.first;document.querySelector('input[name=s'+n+'_lastname]').value=r.last;
            if(r.sex===0||r.sex===1){xs.value=String(r.sex);xs.dispatchEvent(new Event('change'));}
            if(cs){if(r.club_code&&cs.querySelector('option[value="'+r.club_code+'"]'))cs.value=r.club_code;else if(r.club){cs.value='other';document.querySelector('input[name=s'+n+'_club]').value=r.club;}c();}
          }).catch(function(){});});
        <?php } ?>
      })(n);
    })();
    </script></details>
    <?php
}

page_head(t('Anmeldung'), $ev && count($events) > 1 ? '<a class="navl" href="index.php">' . e(t('Alle Turniere')) . '</a>' : '');

if (!$ev) {
    if (!$events) echo '<h2>' . e(t('Turniere')) . '</h2><p>' . e(t('Derzeit sind keine Turniere veröffentlicht.')) . '</p>';
    else event_table($events);
    page_foot(); exit;
}
event_head($ev);
if ($ev['info']) echo '<p class="info">' . nl2br(e($ev['info'])) . '</p>';
$divName = fn(string $d) => $opts['div'][$d] ?? $d;
$allowed = fn(array $s) => implode(', ', array_map($divName, explode(',', $s['divisions'])));

if ($done) {
    $pp = paypal_url($ev, fees_used($ev) ? $doneAmount : null);
    echo '<section class="box ok"><h3>' . e(t('Anmeldung eingegangen')) . '</h3><p>' . e(t('Du stehst auf der Warteliste, bis die Zahlung verbucht ist. Erst danach rückst du in die Starterliste.')) . '</p>'
       . ($ev['kind'] === 'oem' ? '<p>' . e($qualAuto ? t('Dein Nachweis wurde automatisch bestätigt. Du rückst nach Zahlungseingang in die Starterliste, sofern Platz ist.') : t('Bei ÖM/ÖSTM prüft die Organisation zusätzlich deinen Nachweis (3 Turniere bzw. frühere ÖM/ÖSTM-Teilnahme). Erst wenn Zahlung und Nachweis bestätigt sind, rückst du in die Starterliste.')) . '</p>' : '')
       . '<div class="kv"><span>' . e(t('Verwendungszweck')) . '</span><strong>' . e($purpose) . '</strong></div>' . (fees_used($ev) ? '<div class="kv"><span>' . e(t('Betrag')) . '</span><strong>' . e(money($doneAmount, lang())) . '</strong></div>' : '') . ($ev['pay_info'] ? '<p>' . nl2br(e($ev['pay_info'])) . '</p>' : '')
       . ($pp !== '' ? '<p><a class="btn" href="' . e($pp) . '" target="_blank" rel="noopener noreferrer">' . e(t('Alternativ: mit PayPal bezahlen')) . '</a></p><p class="hint">' . e(t('Externer Link zu PayPal. Bitte den Verwendungszweck in der PayPal-Nachricht angeben. Die Zahlung wird manuell bestätigt.')) . '</p>' : '')
       . '</section>';
}
if ($doneTeam) {
    $pp = paypal_url($ev);
    echo '<section class="box ok"><h3>' . e(t('Mannschaftsanmeldung eingegangen')) . ' – ' . e($doneTeam['name']) . '</h3><p>' . e(t('Die Schützen stehen auf der Warteliste, bis die Zahlung je Schütze verbucht ist. Erst danach rücken sie in die Starterliste.')) . '</p>';
    foreach ($doneTeam['rows'] as $row) echo '<div class="kv"><span>' . e($row[0]) . '</span><strong>' . e($row[1]) . '</strong></div>';
    if (fees_used($ev)) echo '<div class="kv"><span>' . e(t('Gesamtbetrag')) . '</span><strong>' . e(money($doneTeam['total'], lang())) . '</strong></div>';
    if ($ev['pay_info']) echo '<p>' . nl2br(e($ev['pay_info'])) . '</p>';
    if ($pp !== '') echo '<p><a class="btn" href="' . e($pp) . '" target="_blank" rel="noopener noreferrer">' . e(t('Alternativ: mit PayPal bezahlen')) . '</a></p>';
    echo '</section>';
}
if (!$isOpen) echo '<p class="msg err">' . e(event_starts_later($ev) ? t('Die Anmeldung öffnet am %s.', fmt_date($ev['reg_start'])) : t('Die Anmeldung ist geschlossen.')) . '</p>';
elseif (!$sessions) echo '<p class="msg err">' . e(t('Für dieses Turnier sind noch keine Durchgänge angelegt.')) . '</p>';
elseif (!array_filter($sessions, fn($s) => session_is_open($ev, $s))) echo '<p class="msg err">' . e(t('Für alle Durchgänge ist die Anmeldung geschlossen.')) . '</p>';
else {
    foreach ($err as $m) echo '<p class="msg err">' . e($m) . '</p>';
    if ($teamMode) {
        team_form(['open' => (bool)$err, 'ev' => $ev, 'sessions' => $sessions, 'opts' => $opts, 'clubs' => $clubs, 'team' => $team, 'mediaReq' => $mediaReq, 'docLink' => doc_link($ev), 'autofill' => $autofill]);
    } else {
    $v = fn($k) => e($f[$k] ?? '');
    $selCls = implode('', array_map(fn($id, $d) => '<option value="' . e($id) . '" data-sex="' . (int)($opts['clsex'][$id] ?? -1) . '"' . (($f['class'] ?? '') === (string)$id ? ' selected' : '') . '>' . e($id . ' – ' . $d . (fee_classes($ev) ? ' (' . money(class_fee($ev, (string)$id), lang()) . ')' : '')) . '</option>', array_keys($opts['cls']), $opts['cls']));
    $sel = fn(array $o, string $k) => implode('', array_map(fn($id, $d) => '<option value="' . e($id) . '"' . (($f[$k] ?? '') === (string)$id ? ' selected' : '') . '>' . e($id . ' – ' . $d) . '</option>', array_keys($o), $o));
    $cs = $f['club_sel'] ?? '';
    $docLink = doc_link($ev);
    ?>
    <details class="box regbox" <?= $err ? 'open' : '' ?>><summary><?= e(t('Jetzt anmelden')) ?></summary>
    <form method="post" class="reg"><?= tf() ?>
      <input class="hp" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">

      <section class="sec"><h3><span class="num">1</span><?= e(t('Lizenz')) ?></h3>
        <div class="grid">
          <?php if ($ev['allow_foreign']) { ?>
          <label class="wide chk"><input type="checkbox" name="foreign" id="foreign" value="1" <?= $foreign ? 'checked' : '' ?>> <?= e(t('Ausländische/r Schütze/in (keine österreichische Lizenz)')) ?></label>
          <?php } ?>
          <div><label><?= e($ev['allow_nolic'] || !$ev['allow_foreign'] ? t('Lizenznummer') : t('Lizenznummer (optional)')) ?><input name="license" id="licin" style="max-width:22rem" maxlength="25" autocomplete="off"<?= !$ev['allow_nolic'] && !$ev['allow_foreign'] ? ' required' : '' ?> value="<?= $v('license') ?>"></label>
            <?php if ($autofill) { ?><p class="hint" id="lichint"><?= e(t('Lizenznummer eingeben – Name und Verein werden automatisch ergänzt.')) ?></p><?php } ?>
            <?php if ($ev['allow_nolic']) { ?><label class="chk"><input type="checkbox" name="nolic" id="nolic" value="1" <?= !empty($_POST['nolic']) ? 'checked' : '' ?>> <?= e(t('Keine Lizenz – Nummer wird automatisch vergeben (LL1, LL2, …)')) ?></label><?php } ?></div>
          <?php if ($ev['allow_foreign']) { ?>
          <label id="countrybox"><?= e(t('Land (3-Buchstaben-Code, z. B. GER)')) ?><input name="country" id="country" list="countries" maxlength="3" style="text-transform:uppercase" value="<?= $v('country') ?>"></label>
          <datalist id="countries"><?php foreach (ioc_countries() as $code => $nm) echo '<option value="' . $code . '">' . e($nm[lang() === 'en' ? 1 : 0]) . '</option>'; ?></datalist>
          <?php } ?>
        </div></section>

      <section class="sec"><h3><span class="num">2</span><?= e(t('Persönliche Daten')) ?></h3>
        <div class="grid">
          <label><?= e(t('Vorname')) ?><input name="firstname" id="fn" maxlength="30" value="<?= $v('firstname') ?>" required></label>
          <label><?= e(t('Nachname')) ?><input name="lastname" id="ln" maxlength="30" value="<?= $v('lastname') ?>" required></label>
          <label><?= e(t('Geschlecht')) ?><select name="sex" required><option value="">–</option><option value="0" <?= ($f['sex'] ?? -1) === 0 ? 'selected' : '' ?>><?= e(t('Männlich')) ?></option><option value="1" <?= ($f['sex'] ?? -1) === 1 ? 'selected' : '' ?>><?= e(t('Weiblich')) ?></option></select></label>
          <label><?= e(t('Geburtsdatum (optional)')) ?><input type="date" name="dob" value="<?= $v('dob') ?>"></label>
          <label class="wide"><?= e(t('E-Mail (nicht öffentlich)')) ?><input type="email" name="email" value="<?= $v('email') ?>" required></label>
          <label class="wide chk"><input type="checkbox" name="wheelchair" value="1" <?= !empty($f['wheelchair']) ? 'checked' : '' ?>> <?= e(t('Rollstuhlfahrer:in (es werden 2 Startplätze reserviert)')) ?></label>
        </div></section>

      <section class="sec"><h3><span class="num">3</span><?= e(t('Verein')) ?></h3>
        <div class="grid">
        <?php if ($clubs) { ?>
          <label><?= e(t('Verein')) ?><select name="club_code" id="clubsel" required><option value="">–</option>
            <?php foreach ($clubs as $c) echo '<option value="' . e($c['code']) . '"' . ($cs === (string)$c['code'] ? ' selected' : '') . '>' . e($c['name'] . ($c['state_code'] !== '' ? ' (' . $c['state_code'] . ')' : '')) . '</option>'; ?>
            <option value="other"<?= $cs === 'other' ? ' selected' : '' ?>><?= e(t('Anderer Verein / Einzelstarter')) ?></option></select></label>
          <label id="clubother"><?= e($ev['allow_foreign'] ? t('Vereinsname (bei „Anderer Verein“ bzw. Ausland)') : t('Vereinsname (bei „Anderer Verein“)')) ?><input name="club" id="clubname" maxlength="80" value="<?= $v('club') ?>"></label>
        <?php } else { ?>
          <label class="wide"><?= e(t('Verein')) ?><input name="club" list="clubs" maxlength="80" value="<?= $v('club') ?>"></label>
          <datalist id="clubs"><?php try { foreach (iq("SELECT DISTINCT CoName FROM Countries WHERE CoTournament=? AND CoName<>'' ORDER BY CoName", [$ev['to_id']]) as $c) echo '<option value="' . e($c['CoName']) . '">'; } catch (Throwable $x) {} ?></datalist>
        <?php } ?>
        </div></section>

      <section class="sec"><h3><span class="num">4</span><?= e($oem ? t('Qualifikationsturniere') : t('Turnierdurchgänge')) ?></h3>
        <div class="grid">
          <label class="wide"><?= e(t('Durchgang')) ?><select name="sid" required><option value="">–</option>
            <?php foreach ($sessions as $s) { [$st, , $cap] = lists((int)$s['id']);
                echo '<option value="' . $s['id'] . '" data-div="' . e($s['divisions']) . '"' . (session_is_open($ev, $s) ? '' : ' disabled') . (($f['sid'] ?? 0) == $s['id'] ? ' selected' : '') . '>'
                   . e(($s['name'] ?: t('Durchgang') . ' ' . $s['no']) . ' (' . ($cap ? places_used($st) . '/' . $cap . ' ' . t('Plätze') : count($st) . ' ' . t('Starter')) . ')' . (session_is_open($ev, $s) ? '' : ' – ' . t('Anmeldung geschlossen'))) . '</option>'; } ?>
          </select></label>
          <label><?= e(t('Bogenklasse')) ?><select name="division" required><option value="">–</option><?= $sel($opts['div'], 'division') ?></select></label>
          <label><?= e(t('Altersklasse')) ?><select name="class" required><option value="">–</option><?= $selCls ?></select></label>
          <?php if ($oem) { $qt = $f['qtype'] ?? 0; ?>
          <fieldset class="wide" id="qualbox"><legend><?= e(t('Qualifikation für die ÖM/ÖSTM')) ?></legend>
            <p class="hint" id="qualhint"><?= e(t('Der Nachweis wird anhand der Lizenznummer automatisch geprüft.')) ?></p>
            <label class="chk"><input type="radio" name="qtype" value="1" <?= $qt === 1 ? 'checked' : '' ?>> <?= e(t('Option 1: Bitte die 3 für die Teilnahme notwendigen Turniere angeben')) ?></label>
            <div class="grid"><input name="q1" maxlength="150" placeholder="<?= e(t('Turnier 1')) ?>" value="<?= $v('q1') ?>"><input name="q2" maxlength="150" placeholder="<?= e(t('Turnier 2')) ?>" value="<?= $v('q2') ?>"><input name="q3" maxlength="150" placeholder="<?= e(t('Turnier 3')) ?>" value="<?= $v('q3') ?>"></div>
            <label class="chk"><input type="radio" name="qtype" value="2" <?= $qt === 2 ? 'checked' : '' ?>> <?= e(t('Option 2: Teilnahme an einer ÖM/ÖSTM')) ?></label>
            <div class="grid"><input name="qy" maxlength="4" inputmode="numeric" placeholder="<?= e(t('Jahr (z. B. 2025)')) ?>" value="<?= $v('qy') ?>"><input name="qe" maxlength="150" placeholder="<?= e(t('Turnier')) ?>" value="<?= $v('qe') ?>"></div>
            <label class="chk"><input type="radio" name="qtype" value="3" <?= $qt === 3 ? 'checked' : '' ?>> <?= e(t('Trotzdem anmelden, Qualifikationsturniere werden nachgereicht')) ?></label>
          </fieldset>
          <?php } ?>
          <label class="wide"><?= e(t('Anmerkung an den Veranstalter (optional, z. B. Vereins- oder Altersklassenwechsel)')) ?><textarea name="note" maxlength="500" rows="3"><?= $v('note') ?></textarea></label>
        </div></section>

      <?php if (extra_defs($ev)) { ?>
      <section class="sec"><h3><span class="num">5</span><?= e(t('Sonderangaben')) ?></h3>
        <div class="grid">
          <?= extra_inputs($ev, (array)($_POST['extra'] ?? [])) ?>
        </div></section>

      <?php } ?>
      <section class="sec"><h3><span class="num"><?= extra_defs($ev) ? 6 : 5 ?></span><?= e(t('Zustimmung')) ?></h3>
        <div class="grid">
          <label class="wide chk"><input type="checkbox" name="privacy" value="1" required> <span><?= str_replace('%s', '<a href="datenschutz.php" target="_blank" rel="noopener">' . e(t('Datenschutzerklärung')) . '</a>', e(t('Ich habe die %s gelesen und stimme zu, dass meine Angaben zur Durchführung des Turniers gespeichert, im Ergebnissystem ianseo erfasst und – Name, Verein, Bogenklasse und Altersklasse – in der öffentlichen Liste angezeigt werden. Bei Teilnehmer/innen unter 14 Jahren stimmen die Erziehungsberechtigten zu.'))) ?></span></label>
          <label class="wide chk"><input type="checkbox" name="media" value="1" <?= $mediaReq ? 'required' : '' ?>> <span><?= str_replace('%s', $docLink !== '' ? $docLink : e(t('Ausschreibung')), e(t('Ich stimme der Nutzung von Foto-, Bild- und Filmmaterial (auch in sozialen Medien) durch den Veranstalter bzw. den jeweiligen Verein gemäß der %s zu.'))) ?><?= $mediaReq ? '' : ' <em>' . e(t('(freiwillig)')) . '</em>' ?></span></label>
        </div></section>

      <button class="submit"><?= e(t('Verbindlich anmelden')) ?></button>
    </form>
    <script>
    (function(){
      var q=function(i){return document.getElementById(i)},fo=q('foreign'),cs=q('clubsel'),co=q('clubother'),cb=q('countrybox'),cn=q('country'),nl=q('nolic'),li=q('licin');
      function a(){var F=!!(fo&&fo.checked);if(cb){cb.style.display=F?'':'none';cn.required=F;if(!F)cn.value='';}
        if(cs){cs.disabled=F;cs.required=!F;if(co)co.style.display=(F||cs.value==='other')?'':'none';}
        if(nl){li.required=!nl.checked&&!F;li.disabled=nl.checked;if(nl.checked)li.value='';}}
      if(fo)fo.addEventListener('change',function(){al=[];g2();});if(nl)nl.addEventListener('change',function(){al=[];g2();});if(fo)fo.addEventListener('change',a);if(cs)cs.addEventListener('change',a);if(nl)nl.addEventListener('change',a);a();
      var s=document.querySelector('select[name=sid]'),d=document.querySelector('select[name=division]');
      function f(){var o=s.options[s.selectedIndex],x=o&&o.dataset.div?o.dataset.div.split(','):null;
        for(var i=0;i<d.options.length;i++){var v=d.options[i].value,ok=!x||!v||x.indexOf(v)>-1;d.options[i].hidden=!ok;d.options[i].disabled=!ok;}
        if(d.selectedOptions[0]&&d.selectedOptions[0].disabled)d.value='';}
      s.addEventListener('change',f);f();
      var xs=document.querySelector('select[name=sex]'),xc=document.querySelector('select[name=class]'),al=[];
      function g2(){var v=xs.value;for(var i=0;i<xc.options.length;i++){var o=xc.options[i],x=o.dataset.sex,ok=(v===''||!x||x==='-1'||x===v)&&(!al.length||!o.value||o.value==='G'||al.indexOf(o.value.toUpperCase())>-1);o.hidden=!ok;o.disabled=!ok;}
        if(xc.selectedOptions[0]&&xc.selectedOptions[0].disabled)xc.value='';}
      if(xs&&xc){xs.addEventListener('change',g2);g2();}
      <?php if ($oem) { ?>
      var qh=q('qualhint');
      function lk(x){var b=q('qualbox');if(b)b.disabled=x;}
      if(fo)fo.addEventListener('change',function(){lk(false);});
      var qi=['q1','q2','q3'].map(function(n){return document.querySelector('input[name='+n+']')});
      function qr(){qi.forEach(function(e){if(e.dataset.auto){e.value='';delete e.dataset.auto;}e.style.display='';});}
      function qc(){lk(false);qr();var v=li.value.trim();if(!qh||!v||(fo&&fo.checked)||li.disabled)return;
        var dv=document.querySelector('select[name=division]');
        fetch('lookup.php?qual=<?= (int)$ev['id'] ?>&lic='+encodeURIComponent(v)+'&div='+encodeURIComponent(dv?dv.value:'')+'&lang=<?= lang() ?>',{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){
          if(!r.msg)return;lk(!!r.ok);qr();
          if(!r.ok&&r.list&&r.list.length){r.list.slice(0,2).forEach(function(n,i){qi[i].value=n;qi[i].dataset.auto='1';qi[i].style.display='none';});
            if(!document.querySelector('input[name=qtype]:checked'))document.querySelector('input[name=qtype][value="1"]').checked=true;}qh.textContent=r.msg;qh.className='hint'+(r.ok?' ok':'');
          (r.list||[]).forEach(function(n){var s=document.createElement('span');s.style.display='block';s.textContent='✓ '+n;qh.appendChild(s);});}).catch(function(){});}
      var qd=document.querySelector('select[name=division]');if(qd)qd.addEventListener('change',qc);
      if(li.value)qc();
      li.addEventListener('change',qc);
      <?php } ?>
      <?php if ($autofill) { ?>
      var h=q('lichint');
      li.addEventListener('change',function(){var v=li.value.trim();al=[];g2();if(!v||(fo&&fo.checked)||li.disabled)return;
        fetch('lookup.php?lic='+encodeURIComponent(v)+'&lang=<?= lang() ?>',{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){
          h.textContent=r.msg||'';h.className='hint'+(r.ok?' ok':'');if(!r.ok)return;
          li.form.querySelectorAll('input[type=checkbox]').forEach(function(c){c.checked=false});a();
          al=r.classes||[];g2();q('fn').value=r.first;q('ln').value=r.last;if(r.sex===0||r.sex===1){var sx=document.querySelector('select[name=sex]');if(sx){sx.value=String(r.sex);sx.dispatchEvent(new Event('change'));}}
          if(cs){if(r.club_code&&cs.querySelector('option[value="'+r.club_code+'"]'))cs.value=r.club_code;else if(r.club){cs.value='other';q('clubname').value=r.club;}a();}
        }).catch(function(){});});
      <?php } ?>
    })();
    </script></details>
    <?php
    }
}

// Sortierung der Starter- und Wartelisten / sort order of starting and waiting lists
$sorts = array_filter((array)($_GET['sort'] ?? []), fn($v) => in_array($v, ['div', 'name'], true));
$divPos = array_flip(array_map('strval', array_keys($opts['div'])));
$clsPos = array_flip(array_map('strval', array_keys($opts['cls'])));
$sortKey = function (array $r, string $sort) use ($divPos, $clsPos): array {
    $name = [norm_name((string)$r['lastname']), norm_name((string)$r['firstname'])];
    return $sort === 'div' ? array_merge([$divPos[$r['division']] ?? 999, $clsPos[$r['class']] ?? 999], $name) : $name;
};
echo '<style>table.slist th,table.slist td{width:1%}table.slist .club{width:auto}table.slist .cl{display:flex;align-items:center}table.slist .cl img{flex:none}@media(min-width:800px){table.slist th,table.slist td:not(.club){white-space:nowrap}}</style>';
foreach ($sessions as $s) {
    [$st, $wl, $cap] = lists((int)$s['id']);
    $sid = (int)$s['id'];
    $sort = (string)($sorts[$sid] ?? '');
    if ($sort !== '') foreach ([&$st, &$wl] as &$list) usort($list, fn($a, $b) => $sortKey($a, $sort) <=> $sortKey($b, $sort));
    unset($list);
    echo '<section class="ses" id="ses-' . $sid . '"><h3>' . e($s['name'] ?: t('Durchgang') . ' ' . $s['no']) . ' <span class="tag">' . ($cap ? places_used($st) . '/' . $cap . ' ' . e(t('Plätze')) : count($st) . ' ' . e(t('Starter'))) . '</span>' . ($isOpen && !session_is_open($ev, $s) ? ' <span class="tag open">' . e(t('Anmeldung geschlossen')) . '</span>' : '') . '</h3>'
       . '<form method="get" action="#ses-' . $sid . '" class="filt"><input type="hidden" name="e" value="' . (int)$ev['id'] . '">';
    if (isset($_GET['lang'])) echo '<input type="hidden" name="lang" value="' . lang() . '">';
    foreach ($sorts as $k => $v) if ((int)$k !== $sid) echo '<input type="hidden" name="sort[' . (int)$k . ']" value="' . e($v) . '">';   // Auswahl der anderen Durchgänge behalten
    echo '<label>' . e(t('Sortierung der Listen')) . '<select name="sort[' . $sid . ']" onchange="this.form.submit()">';
    foreach (['' => t('Reihenfolge der Liste'), 'div' => t('Bogen-/Altersklasse, dann Name'), 'name' => t('Alphabetisch')] as $k => $label)
        echo '<option value="' . $k . '"' . ($sort === $k ? ' selected' : '') . '>' . e($label) . '</option>';
    echo '</select></label><noscript><button class="sm">' . e(t('Anzeigen')) . '</button></noscript></form><div class="two">';
    foreach ([[t('Starterliste'), $st, false], [t('Warteliste'), $wl, true]] as [$title, $rows, $isW]) {
        echo '<div><h4>' . e($title) . ' (' . count($rows) . ')</h4>';
        if (!$rows) echo '<p class="empty">' . e(t('Noch niemand.')) . '</p>';
        else {
            echo '<div class="scroll"><table class="slist"><thead><tr><th>#</th><th>' . e(t('Name')) . '</th><th class="club">' . e(t('Verein')) . '</th><th>' . e(t('Bogenkl.')) . '</th><th>' . e(t('Altersk.')) . '</th>' . ($isW ? '<th>' . e(t('Status')) . '</th>' : '') . '</tr></thead><tbody>';
            foreach ($rows as $i => $r) {
                $np = $ev['kind'] === 'oem' && empty($r['qual_ok']);
                $why = $np ? ($r['paid'] ? t('Nachweis fehlt') : t('Zahlung und Nachweis offen')) : ($r['paid'] ? t('bezahlt, kein freier Platz') : t('Zahlung offen'));
                if ($r['paid'] && !$np && !lic_ready($r)) $why = t('Lizenzprüfung offen');
                echo '<tr><td>' . ($i + 1) . '</td><td>' . e($r['lastname'] . ' ' . $r['firstname']) . '</td><td class="club"><span class="cl">' . club_logo((string)$r['club_code']) . '<span>' . e($r['club'] . ($r['country'] !== '' ? ' (' . $r['country'] . ')' : '')) . '</span></span></td><td>' . e($r['division']) . '</td><td>' . e($r['class']) . '</td>'
                . ($isW ? '<td><span class="tag ' . ($r['paid'] && !$np && lic_ready($r) ? 'paid' : 'open') . '">' . e($why) . '</span></td>' : '') . '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }
    echo '</div></section>';
}
page_foot();