<?php
// php tests/fuzz.php <photo.jpg> <picture.png> <12-megapixel photo.jpg> <harmful files ...>: cut and broken files, and how long big ones take
define('QA_VERSION', 'test');
require __DIR__ . '/../qa-photo-cleaner.php';

set_error_handler(function ($level, $message, $file, $line) {
	throw new ErrorException($message, 0, $level, $file, $line);
});

mt_srand(29);
$runs = 0;
foreach (array($argv[1], $argv[2]) as $file) {
	$bytes = file_get_contents($file);
	$length = strlen($bytes);
	for ($cut = 0; $cut <= $length; $cut += $cut < 4000 ? 1 : 97, $runs++)
		qa_photo_cleaner::clean(substr($bytes, 0, $cut));
	for ($i = 0; $i < 4000; $i++, $runs++) {
		$bad = $bytes;
		for ($j = 0; $j < 1 + $i % 4; $j++)
			$bad[mt_rand(0, min($length - 1, 6000))] = chr($i % 3 ? mt_rand(0, 255) : 255);
		qa_photo_cleaner::clean($bad);
	}
}

$slow = 0;
foreach (array_slice($argv, 3) as $file) {
	$bytes = file_get_contents($file);
	$start = microtime(true);
	$clean = qa_photo_cleaner::clean($bytes);
	$seconds = microtime(true) - $start;
	$slow += $seconds > 2 || !isset($clean) || strpos($clean, "Exif\0") !== false;
	printf("%s: %.1f MB cleaned in %.3f s, %.0f MB of memory at most so far\n", basename($file), strlen($bytes) / 1e6, $seconds, memory_get_peak_usage() / 1e6);
}
printf("%d broken files read\n", $runs);
exit($slow ? 1 : 0);
