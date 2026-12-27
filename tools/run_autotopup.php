<?php
/**
 * Start the week for every weekly wallet plan that has come round. Optional.
 * The canteen does this by itself the moment anyone looks at or spends wallet
 * money; a cron job only tidies up a day when nobody opens the app.
 *
 * Put this file in the home folder, not in public_html, and run:
 *
 *     php ~/run_autotopup.php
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
echo date('Y-m-d H:i'), "  {$r['paid']} started, ", number_format($r['cleared'], 2), ' cleared, ',
     number_format($r['total'], 2), " given ({$r['rules']} plan(s))\n";
foreach ($r['errors'] as $e) fwrite(STDERR, "  problem: $e\n");
exit($r['errors'] ? 1 : 0);
