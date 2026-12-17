<?php
/**
 * Fetches the worker faces now, from the command line, and says what happened.
 *
 * Exactly the same code the counter screen uses in the background — this just
 * runs it on demand, so the photos can be proved without a card to tap and
 * without waiting for the kiosk page to do it by itself.
 *
 * It only ever ADDS pictures to the canteen's own cache. It changes no
 * setting, no database row and no page. Safe to run again: faces already
 * there are not fetched twice.
 *
 *   php ~/warmfaces.php            fetch for everyone who has tapped a card
 *   php ~/warmfaces.php 41 57      fetch for these employee numbers
 */
declare(strict_types=1);

/* Find the canteen, the same way addphotourl.php does: the app whose
   config.php carries a ZAS_CARD_KEY. */
$home = getenv('HOME') ?: (function_exists('posix_getpwuid') && function_exists('posix_geteuid')
        ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
$pub = null;
$look = [];
if ($home !== '') {
  $look[] = $home . '/applications/zfpvkgkjhr/public_html';
  foreach (glob($home . '/applications/*/public_html') ?: [] as $g) $look[] = $g;
}
foreach (glob('/home/*/applications/*/public_html') ?: [] as $g) $look[] = $g;
foreach (array_unique($look) as $d) {
  $c = $d . '/config.php';
  if (is_file($c) && str_contains((string) @file_get_contents($c), 'ZAS_CARD_KEY')) { $pub = $d; break; }
}
if ($pub === null) { echo "Could not find the canteen's public_html.\n"; exit(1); }

// Nothing may be printed before this: lib.php starts a session, and PHP
// refuses to once any output has gone out, which would fill the screen with
// warnings. So the line above is held back until the app is loaded.
require $pub . '/zas_link.php';          // brings config.php and lib.php with it

echo "canteen at $pub\n";

if (!defined('ZAS_PHOTO_URL') || ZAS_PHOTO_URL === '') {
  echo "\nZAS_PHOTO_URL is not set in config.php, so no photo is ever requested.\n";
  echo "Run addphotourl.php first.\n";
  exit(1);
}
echo 'photo route: ', ZAS_PHOTO_URL, "\n";

$tried = [];
$dir   = zas_face_dir($tried);
echo "\nwhere the faces can be kept:\n";
foreach ($tried as $t) echo '  ', $t, "\n";

// Compare the exact fallback, not just "starts with the temp folder": an app
// that genuinely lives under /tmp would otherwise be reported as a fallback
// when it is nothing of the sort.
$temp = realpath($dir) === realpath(sys_get_temp_dir() . '/zas_empcache');
if ($temp) {
  echo "\nNOTE: this is the system temp folder. It works, but it is emptied on a\n";
  echo "      reboot, so the photos would be downloaded again afterwards. The\n";
  echo "      lines above say why the better folders could not be used.\n";
} else {
  /* Anything left in the old temp folder from an earlier run is moved into the
     proper one, so the same faces are not fetched a second time and no copies
     are left lying about in a folder the other apps on this server can see. */
  $old = sys_get_temp_dir() . '/zas_empcache';
  if (is_dir($old) && realpath($old) !== realpath($dir)) {
    $moved = 0;
    foreach (glob($old . '/*') ?: [] as $f) {
      if (is_file($f) && @rename($f, $dir . '/' . basename($f))) { @chmod($dir . '/' . basename($f), 0640); $moved++; }
    }
    @rmdir($old);
    if ($moved) echo "\nmoved $moved face(s) out of $old into the folder above, and tidied it away.\n";
  }
}
echo "\n";

/* Who to fetch. Employee numbers on the command line win; otherwise everybody
   who has ever tapped a card at this canteen. */
$ids = array_values(array_filter(array_map('intval', array_slice($argv, 1)), fn($i) => $i > 0));
if (!$ids) {
  $ids = array_map('intval', db()->query(
    'SELECT DISTINCT zas_emp_id FROM users WHERE zas_emp_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
  if (!$ids) {
    echo "Nobody has tapped a card at this canteen yet, so there is no employee\n";
    echo "number to ask about. Give one on the command line to try anyway:\n";
    echo "  php ~/warmfaces.php 1 2 3\n";
    exit(1);
  }
  echo count($ids), " worker(s) have tapped a card here.\n";
}

$have = $get = $none = 0;
foreach ($ids as $id) {
  $was = zas_face_state($id);
  if ($was === 'img') { $have++; continue; }
  $r = zas_face_fetch([$id]);
  if ($r['error'] !== null) { echo "  employee $id : could not ask ZAS ({$r['error']})\n"; continue; }
  $now = zas_face_state($id);
  if ($now === 'img') {
    $get++;
    echo "  employee $id : photo fetched, ", number_format(filesize(zas_face_path($id))), " bytes\n";
  } else {
    $none++;
    echo "  employee $id : no photo on file at ZAS\n";
  }
}

echo "\n";
echo "already had a photo : $have\n";
echo "fetched just now    : $get\n";
echo "no photo at ZAS     : $none\n\n";

if ($get + $have > 0) {
  echo "WORKING. Those faces are on this server now and will show the instant a\n";
  echo "card is tapped - no wait, and ZAS is not asked again.\n";
} elseif ($none > 0) {
  echo "The link works, but none of these people has a photo stored in ZAS.\n";
  echo "The counter will show their initials, which is the intended fallback.\n";
} else {
  echo "Nothing came back. The error above says why.\n";
}
