<?php
// lexexport: download of one resource in one format (the Export tab of lexsearch links here).
//   index.php?action=lexexport&store=KEY&res=RESOURCE&format=ID
// Only what the lexicon's author has allowed (lexadmin: Export), and only formats whose verdict is yes or partly.
// The export runs in proto/lexexport.py (called without a shell) into a temporary file that is sent and removed.

require_once __DIR__ . '/lex.inc.php';
if ( getset('lexicons/login') ) check_login(getset('lexicons/login'));

function lx_exp_fail ( $msg ) {
	global $maintext;
	$maintext .= lx_css() . "<div class='lx-shell'><div class='lx-content'><div class='lx-err'>" . lx_h($msg) . "</div></div></div>";
}
$stores = lx_stores();
$skey = lx_store_key($stores);
if ( $skey === '' ) { lx_exp_fail('{%This project has no lexicons.}'); return; };
$store = $stores[$skey];
$res = (string)($_GET['res'] ?? ''); $fmt = (string)($_GET['format'] ?? '');
$st = lx_stats($store['path']);
$infos = lx_resinfo($store, $st);
$known = array(); foreach ( ($st['resources'] ?? array()) as $r ) $known[$r['name']] = 1;
if ( !isset($known[$res]) ) { lx_exp_fail('{%No such dictionary.}'); return; };
$set = lx_export_settings($store, $res, $infos[$res] ?? array());
if ( !$set['allow'] ) { lx_exp_fail('{%This dictionary is not available for export in this format.}'); return; };
$args = array('--settings', json_encode(array('uri_base' => $set['uri_base'])));
$list = lx_run($store['path'], array_merge(array('--list', '--resource', $res), $args), 60, lx_lexexport());
$ok = false; $ext = 'txt'; $mime = 'application/octet-stream';
foreach ( ($list['resources'][0]['formats'] ?? array()) as $f ) if ( $f['id'] === $fmt ) { $ok = lx_export_offers($set, $fmt, $f['verdict']); $ext = $f['ext']; $why = $f['reason']; };
if ( !$ok ) { lx_exp_fail('{%This format is not available for this dictionary}' . (isset($why) ? ': ' . $why : '')); return; };
$mimes = array('lexjsonl' => 'application/x-ndjson', 'skos' => 'text/turtle', 'ontolex' => 'text/turtle', 'rdf' => 'text/turtle', 'xdxf' => 'application/xml', 'teilex0' => 'application/tei+xml');
$tmp = (is_dir('tmp') && is_writable('tmp') ? 'tmp' : sys_get_temp_dir()) . '/lexexport-' . bin2hex(random_bytes(6)) . '.out';
@set_time_limit(0);
$cmd = array_merge(array(lx_python(), '-I', '-B', lx_lexexport(), $store['path'], '--resource', $res, '--format', $fmt, '--out', $tmp), $args);
$proc = @proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
if ( !is_resource($proc) ) { lx_exp_fail('{%The export program could not be started.}'); return; };
$err = stream_get_contents($pipes[2]); stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]);
$code = proc_close($proc);
if ( $code !== 0 || !is_file($tmp) ) { @unlink($tmp); lx_exp_fail('{%The export failed}: ' . trim(substr($err, -400))); return; };
$name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $res) . '.' . $ext;
while ( ob_get_level() ) ob_end_clean();
header('Content-Type: ' . ($mimes[$fmt] ?? $mime) . '; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . filesize($tmp));
readfile($tmp); @unlink($tmp);
exit;
