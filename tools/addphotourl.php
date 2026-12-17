<?php
/**
 * Adds ONE line to the canteen's config.php:
 *
 *     define('ZAS_PHOTO_URL', 'https://invoice.thqlinen.com/api/v1/index.php?route=/canteen/photos');
 *
 * It changes nothing else, and it will not replace config.php until the new
 * version has passed three checks: it parses, it prints nothing at all when
 * loaded (the fault that leaked the database password in November), and every
 * setting that was there before is still there with the same value.
 *
 * A copy of the current config.php is kept in the home folder first — never in
 * public_html, where the web server would serve it as plain text.
 *
 * Run it twice and the second run says there is nothing to do.
 */
declare(strict_types=1);

$LINE = "define('ZAS_PHOTO_URL', 'https://invoice.thqlinen.com/api/v1/index.php?route=/canteen/photos');";

function die_(string $m): never { echo "\nSTOPPED: $m\nconfig.php has NOT been changed.\n"; exit(1); }

/* Find the canteen's config.php. The path can be given on the command line;
   otherwise look in the usual Cloudways places. The canteen is told apart from
   the other apps on the server by its own ZAS_CARD_KEY setting, so the ZAS app
   can never be edited by mistake. */
$home = getenv('HOME') ?: (function_exists('posix_getpwuid') && function_exists('posix_geteuid')
        ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
$tries = [];
if (($argv[1] ?? '') !== '') $tries[] = $argv[1];
if ($home !== '') {
  $tries[] = $home . '/applications/zfpvkgkjhr/public_html/config.php';
  foreach (glob($home . '/applications/*/public_html/config.php') ?: [] as $g) $tries[] = $g;
}
foreach (glob('/home/*/applications/*/public_html/config.php') ?: [] as $g) $tries[] = $g;

$CFG = null;
foreach (array_unique($tries) as $t) {
  if (!is_file($t) || !is_readable($t)) continue;
  $peek = (string) @file_get_contents($t);
  if (str_contains($peek, 'ZAS_CARD_KEY')) { $CFG = $t; break; }   // this is the canteen
}
if ($CFG === null) {
  echo "Could not find the canteen's config.php by itself.\n";
  echo "Run it again with the path, like this:\n";
  echo "  php ~/addphotourl.php ~/applications/zfpvkgkjhr/public_html/config.php\n";
  die_('config.php not found');
}
$PUB = dirname($CFG);
echo "using $CFG\n";

if (!is_file($CFG))     die_("cannot find $CFG");
if (!is_writable($CFG)) die_("$CFG is not writable");

$src = (string) file_get_contents($CFG);
if (str_contains($src, 'ZAS_PHOTO_URL')) {
  echo "ZAS_PHOTO_URL is already in config.php — nothing to do.\n";
  exit(0);
}

/* ---- what is in there now, so we can prove nothing was lost ------------- */
function defines_in(string $file): array {
  $out = [];
  $code = 'foreach (get_defined_constants(true)["user"] as $k => $v) '
        . 'if (is_scalar($v)) fwrite(STDERR, $k . "=" . $v . "\n");';
  $tmp = tempnam(sys_get_temp_dir(), 'cfgchk') . '.php';
  file_put_contents($tmp, "<?php require " . var_export($file, true) . "; $code");
  $p = proc_open([PHP_BINARY, '-d', 'display_errors=0', $tmp], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
  $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
  proc_close($p);
  @unlink($tmp);
  foreach (explode("\n", trim($stderr)) as $l) {
    if ($l !== '' && str_contains($l, '=')) { [$k, $v] = explode('=', $l, 2); $out[$k] = $v; }
  }
  return [$out, $stdout];
}

[$before, $noise] = defines_in($CFG);
if (!$before) die_('could not read the settings out of config.php');
echo 'config.php now holds ', count($before), " settings.\n";
if ($noise !== '') {
  echo "WARNING: loading config.php already prints ", strlen($noise), " characters it should not.\n";
  echo "         That is a separate fault and must be fixed first.\n";
  die_('config.php prints output when loaded');
}

/* ---- build the new text ------------------------------------------------- */
/* Put the new line directly after ZAS_CARD_KEY so the ZAS settings stay
   together. Appending blindly at the end is what breaks a file that ends in a
   closing tag: the line would land outside the PHP tags and be printed to
   every visitor instead of being a setting. (A closing tag is not written out
   in a // comment anywhere in this file on purpose — it would end PHP mode
   there too, and print the rest of this script.) */
$new = null;
if (preg_match("/^.*define\(\s*'ZAS_CARD_KEY'.*$/m", $src, $m, PREG_OFFSET_CAPTURE)) {
  $at  = $m[0][1] + strlen($m[0][0]);
  $new = substr($src, 0, $at) . "\n" . $LINE . substr($src, $at);
  echo "inserting after the ZAS_CARD_KEY line.\n";
} elseif (preg_match('/\?>\s*$/', $src)) {
  $new = preg_replace('/\?>\s*$/', $LINE . "\n?>\n", $src, 1);
  echo "inserting before the closing tag.\n";
} else {
  $new = rtrim($src, " \t\n\r") . "\n" . $LINE . "\n";
  echo "adding at the end.\n";
}
if ($new === null || $new === $src) die_('could not work out where to put the line');

/* ---- check it before it goes anywhere near config.php -------------------- */
$try = $PUB . '/.config.photourl.try.php';          // not served: name starts with a dot
if (@file_put_contents($try, $new) === false) die_("could not write $try");

$lint = [];
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($try) . ' 2>&1', $lint, $rc);
if ($rc !== 0) { @unlink($try); die_('the new file would not parse: ' . implode(' ', $lint)); }
echo "  check 1 of 3: it parses.\n";

[$after, $noise2] = defines_in($try);
if ($noise2 !== '') { @unlink($try); die_('the new file prints ' . strlen($noise2) . ' characters when loaded'); }
echo "  check 2 of 3: it prints nothing when loaded.\n";

$lost = [];
foreach ($before as $k => $v) if (!array_key_exists($k, $after) || $after[$k] !== $v) $lost[] = $k;
if ($lost)                       { @unlink($try); die_('these settings would change or go missing: ' . implode(', ', $lost)); }
if (!isset($after['ZAS_PHOTO_URL'])) { @unlink($try); die_('ZAS_PHOTO_URL did not take'); }
echo "  check 3 of 3: all ", count($before), " old settings unchanged, and ZAS_PHOTO_URL is set.\n";

/* ---- only now ----------------------------------------------------------- */
$bak = getenv('HOME') . '/canteen-config-before-photos.php';
if (!@copy($CFG, $bak)) { @unlink($try); die_("could not save a backup to $bak"); }
if (!@rename($try, $CFG)) { @unlink($try); die_('could not put the new config.php in place'); }
@chmod($CFG, 0640);

echo "\nDONE. ZAS_PHOTO_URL is on.\n";
echo "The old config.php is saved at $bak (outside public_html, so the web cannot read it).\n";
echo "To undo:  cp $bak " . $CFG . "\n";
