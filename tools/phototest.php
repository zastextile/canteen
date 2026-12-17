<?php
// Asks ZAS for a worker's face using the key already in the canteen's
// config.php, and says what came back. Reads only; writes nothing, changes
// nothing. Kept in the home folder, never in public_html.
$cfg = getenv('HOME') . '/applications/zfpvkgkjhr/public_html/config.php';
require $cfg;

$url = 'https://invoice.thqlinen.com/api/v1/index.php?route=/canteen/photos';

// Someone who has actually tapped a card here, so the id is a real one.
$ids = [];
try {
  $h = (DB_HOST === 'localhost') ? '127.0.0.1' : DB_HOST;
  $d = new PDO("mysql:host=$h;dbname=" . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS);
  $ids = array_map('intval', $d->query(
    'SELECT DISTINCT zas_emp_id FROM users WHERE zas_emp_id IS NOT NULL LIMIT 5')->fetchAll(PDO::FETCH_COLUMN));
} catch (Throwable $e) {
  echo "(could not read the canteen database: ", $e->getMessage(), ")\n";
}
if (!$ids) { $ids = [1, 2, 3]; echo "(nobody has tapped a card yet — trying ids 1,2,3)\n"; }
echo 'asking ZAS about employee ', implode(', ', $ids), "\n\n";

$ch = curl_init($url);
curl_setopt_array($ch, [
  CURLOPT_POST => true,
  CURLOPT_POSTFIELDS => json_encode(['employee_ids' => $ids]),
  CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Link-Key: ' . ZAS_CARD_KEY],
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_TIMEOUT => 20,
]);
$raw  = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

echo "HTTP $code", ($err ? "  ($err)" : ''), "\n";
$j = json_decode((string) $raw, true);
if (!is_array($j) || !isset($j['photos'])) { echo substr((string) $raw, 0, 400), "\n"; exit(1); }

$got = 0;
foreach ($j['photos'] as $id => $v) {
  if ($v === null) { echo "  employee $id : no photo on file\n"; continue; }
  $bytes = strlen((string) $v);
  $real  = preg_match('#^data:image/#', (string) $v) ? 'a real image' : 'NOT an image';
  echo "  employee $id : $real, $bytes characters\n";
  $got++;
}
echo "\n", $got > 0 ? "WORKING — $got face(s) came back.\n"
                    : "The route answers correctly, but none of these people has a photo in ZAS.\n";
