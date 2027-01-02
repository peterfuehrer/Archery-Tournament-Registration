<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – MIT-Lizenz, siehe LICENSE – RevStand 20270102-v10.3 */
// Quellcode dieser Installation als ZIP (ohne config.php und Uploads), nur für Administratoren.
declare(strict_types=1);
require __DIR__ . '/lib.php';
if (!is_admin()) deny();
if (!class_exists('ZipArchive')) { http_response_code(501); exit('ZipArchive (PHP-Erweiterung zip) ist nicht verfügbar – Quellcode siehe LICENSE/README bzw. beim Betreiber anfragen.'); }
$root = __DIR__;
$files = ['LICENSE', 'README.txt', 'HANDBUCH.md', 'config.sample.php', 'style.css', 'lang_en.php'];
foreach (glob($root . '/*.php') ?: [] as $p) { $b = basename($p); if ($b !== 'config.php') $files[] = $b; }
foreach (glob($root . '/assets/*') ?: [] as $p) if (is_file($p)) $files[] = 'assets/' . basename($p);
foreach (glob($root . '/assets/flags/*') ?: [] as $p) if (is_file($p)) $files[] = 'assets/flags/' . basename($p);
$files[] = 'uploads/.htaccess'; $files[] = '.htaccess';
$tmp = tempnam(sys_get_temp_dir(), 'src');
$zip = new ZipArchive();
$zip->open($tmp, ZipArchive::OVERWRITE);
foreach (array_unique($files) as $f) if (is_file($root . '/' . $f)) $zip->addFile($root . '/' . $f, 'anmeldung/' . $f);
$zip->close();
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="anmeldeplattform-quellcode.zip"');
header('Content-Length: ' . filesize($tmp));
readfile($tmp);
unlink($tmp);
