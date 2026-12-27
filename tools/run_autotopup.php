<?php
/**
 * Pay the weekly wallet top-ups that have come due. For a Cloudways cron job,
 * or to run by hand from SSH:
 *
 *     php ~/applications/zfpvkgkjhr/public_html/../tools/run_autotopup.php
 *
 * Nothing breaks if it never runs: the canteen also pays a due top-up the next
 * time anyone opens the sale screen or a customer opens the menu. A cron job
 * only makes the timing tidy on a day nobody uses the app.
 *
 * Safe to run as often as you like, including twice at the same moment: a week
 * that has already been paid is refused by the database, not by this script.
 */
declare(strict_types=1);

$home = getenv('HOME') ?: (function_exists('posix_getpwuid') && function_exists('posix_geteuid')
        ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
$look = [];
if (($argv[1] ?? '') !== '') $look[] = rtrim($argv[1], '/');
if ($home !== '') {
  $look[] = $home . '/applications/zfpvkgkjhr/public_html';
  foreach (glob($home . '/applications/*/public_html') ?: [] as $g) $look[] = $g;
}
foreach (glob('/home/*/applications/*/public_html') ?: [] as $g) $look[] = $g;

$pub = null;
foreach (array_unique($look) as $d) {
  // The canteen is the app whose config carries ZAS_CARD_KEY, so the ZAS app
  // beside it is never touched by mistake.
  if (is_file($d . '/wallet_auto.php') && is_file($d . '/config.php')
      && str_contains((string) @file_get_contents($d . '/config.php'), 'ZAS_CARD_KEY')) { $pub = $d; break; }
}
if ($pub === null) {
  fwrite(STDERR, "Could not find the canteen. Give its public_html as the first argument.\n");
  exit(1);
}

require $pub . '/wallet_auto.php';

$r = wauto_run();
$when = date('Y-m-d H:i');

if ($r['rules'] === 0)  { echo "$when  nothing is set up\n"; exit(0); }
if ($r['paid'] === 0 && !$r['errors']) {
  echo "$when  nothing due ({$r['rules']} rule(s), {$r['skipped']} already paid this week)\n";
  exit(0);
}
echo "$when  paid {$r['paid']}, total " . number_format($r['total'], 2)
   . ", already paid {$r['skipped']}\n";
foreach ($r['errors'] as $e) fwrite(STDERR, "  problem: $e\n");
exit($r['errors'] ? 1 : 0);
