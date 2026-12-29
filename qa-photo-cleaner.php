<?php

if (!defined('QA_VERSION')) {
	header('Location: ../../');
	exit;
}

/**
 * Takes the notes out of a JPEG or PNG without touching its pixels.
 * Three notes stay: how to turn the picture, whose it is, and that it was made with AI.
 */
class qa_photo_cleaner
{
	/** The PNG chunks that make up the picture, and those that change how it looks. Every other one goes. */
	const PNG_KEEP = array('IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'mDCv', 'cLLI', 'cLLi', 'bKGD', 'hIST', 'pHYs', 'sPLT', 'acTL', 'fcTL', 'fdAT');

	/** The longest author or copyright line that is kept, in bytes. */
	const LONGEST_LINE = 1000;

	/**
	 * The clean file, or null if this is no JPEG or PNG.
	 * $orientation becomes the number that says how to turn the picture: 1 (not at all) to 8, as EXIF counts.
	 */
	public static function clean($bytes, &$orientation = 1)
	{
		$orientation = 1;
		$parts = self::split($bytes);
		if (!isset($parts))
			return null;

		list($type, $head, $body, $exif, $marks) = $parts;
		$keep = self::readExif($exif);
		$orientation = $keep['orientation'];
		$exifnew = self::writeExif($keep);
		$ai = self::aiSource($marks);

		if ($type === 'jpg') {
			if ($exifnew !== '')
				$head .= self::segment("Exif\0\0" . $exifnew);
			if ($ai)
				$head .= self::segment("http://ns.adobe.com/xap/1.0/\0" . self::xmp($ai));
		} else {
			if ($exifnew !== '')
				$head .= self::chunk('eXIf', $exifnew);
			if ($ai)
				$head .= self::chunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . self::xmp($ai));
		}

		return $head . $body;
	}

	/** Turns the GD picture the way its EXIF number asks for. */
	public static function turn($image, $orientation)
	{
		$degrees = array(3 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90);
		if (isset($degrees[$orientation]))
			$image = imagerotate($image, $degrees[$orientation], 0);

		if ($image && in_array($orientation, array(2, 5, 7)))
			imageflip($image, IMG_FLIP_HORIZONTAL);
		if ($image && $orientation === 4)
			imageflip($image, IMG_FLIP_VERTICAL);

		return $image;
	}

	/** @return array|null type, what has to stand first, the rest, the EXIF block, and the texts that may say "made with AI" */
	private static function split($bytes)
	{
		if (substr($bytes, 0, 3) === "\xff\xd8\xff")
			return self::splitJpeg($bytes);
		if (substr($bytes, 0, 8) === "\x89PNG\r\n\x1a\n")
			return self::splitPng($bytes);
		return null;
	}

	private static function splitJpeg($bytes)
	{
		$length = strlen($bytes);
		$head = "\xff\xd8";
		$body = $exif = $xmp = $credentials = '';
		$scans = false;
		$at = 2;

		while ($at < $length) {
			$at = strpos($bytes, "\xff", $at); // decoders skip stray bytes between two blocks as well
			if ($at === false)
				break;
			while ($at + 1 < $length && $bytes[$at + 1] === "\xff") // fill bytes
				$at++;
			if ($at + 1 >= $length)
				break;

			$marker = ord($bytes[$at + 1]);
			if ($marker <= 1 || $marker >= 0xd0 && $marker <= 0xd8) { // blocks without content
				$at += 2;
				continue;
			}
			if ($marker === 0xd9) {
				$body .= "\xff\xd9"; // what follows the end goes
				break;
			}
			if ($at + 4 > $length)
				break;

			$size = unpack('n', substr($bytes, $at + 2, 2))[1];
			$next = $at + 2 + $size;
			if ($size < 2 || $next > $length)
				break;

			if ($marker === 0xda) { // the picture itself: up to the next marker that is no restart
				$scans = true;
				$next = self::scanEnd($bytes, $next, $length);
				$body .= substr($bytes, $at, $next - $at);
			} elseif ($marker >= 0xc0 && $marker <= 0xcf || $marker >= 0xdb && $marker <= 0xdf) { // tables and sizes
				$body .= substr($bytes, $at, $next - $at);
			} elseif ($marker >= 0xe0 && $marker <= 0xef) {
				$data = substr($bytes, $at + 4, $size - 2);
				if ($marker === 0xe0 && $body === '' && strlen($head) === 2 && $size >= 14 && strncmp($data, "JFIF\0", 5) === 0)
					$head .= "\xff\xe0" . pack('n', 16) . substr($data, 0, 12) . "\0\0"; // without its small preview
				elseif ($marker === 0xe1 && $exif === '' && strncmp($data, "Exif\0", 5) === 0)
					$exif = (string)substr($data, 6);
				elseif ($marker === 0xe1 && strncmp($data, 'http://ns.adobe.com/', 20) === 0)
					$xmp .= $data;
				elseif ($marker === 0xe2 && strncmp($data, "ICC_PROFILE\0", 12) === 0)
					$body .= substr($bytes, $at, $next - $at);
				elseif ($marker === 0xeb)
					$credentials .= $data;
				elseif ($marker === 0xee && $size >= 14 && strncmp($data, 'Adobe', 5) === 0)
					$body .= "\xff\xee" . pack('n', 14) . substr($data, 0, 12); // says how the colours are stored
			}
			$at = $next;
		}

		return $scans ? array('jpg', $head, $body, $exif, array($xmp, $credentials)) : null;
	}

	/** Where the picture data that begins at $at ends. A file that was cut off ends with it, as browsers accept it too. */
	private static function scanEnd($bytes, $at, $length)
	{
		while (true) {
			$at = strpos($bytes, "\xff", $at);
			if ($at === false || $at + 1 >= $length)
				return $length;
			$after = ord($bytes[$at + 1]);
			if ($after === 0xff)
				$at++;
			elseif ($after === 0 || $after >= 0xd0 && $after <= 0xd7)
				$at += 2;
			else
				return $at;
		}
	}

	private static function splitPng($bytes)
	{
		$length = strlen($bytes);
		$head = substr($bytes, 0, 8);
		$body = $exif = $credentials = '';
		$xmp = null;
		$data = false;
		$at = 8;

		while ($at + 12 <= $length) {
			$size = unpack('N', substr($bytes, $at, 4))[1];
			$name = substr($bytes, $at + 4, 4);
			if (($at === 8) !== ($name === 'IHDR') || $size < 0) // PHP with 32 bits reads big numbers as negative ones
				return null;
			if ($size > $length - $at - 12) { // cut off
				if ($name === 'IDAT')
					$body .= substr($bytes, $at);
				break;
			}

			if ($name === 'IHDR')
				$head .= substr($bytes, $at, $size + 12);
			elseif (in_array($name, self::PNG_KEEP, true))
				$body .= substr($bytes, $at, $size + 12);
			elseif ($name === 'eXIf')
				$exif = substr($bytes, $at + 8, $size);
			elseif ($name === 'caBX')
				$credentials .= substr($bytes, $at + 8, $size);
			elseif ($name === 'iTXt' && $xmp === null && substr($bytes, $at + 8, 18) === "XML:com.adobe.xmp\0") // there is one at most
				$xmp = self::pngText(substr($bytes, $at + 26, max(0, $size - 18)));

			if ($name === 'IEND')
				break;
			$data = $data || $name === 'IDAT';
			$at += $size + 12;
		}

		return $data ? array('png', $head, $body, $exif, array((string)$xmp, $credentials)) : null;
	}

	/** The text of an iTXt chunk, after its keyword. */
	private static function pngText($data)
	{
		$parts = explode("\0", (string)substr($data, 2), 3); // language, translated keyword, text
		$text = isset($parts[2]) ? $parts[2] : '';
		if (substr($data, 0, 1) !== "\1")
			return $text;
		return function_exists('gzuncompress') ? (string)@gzuncompress($text, 1000000) : '';
	}

	/** @return array orientation, artist and copyright; everything else in the block is ignored */
	private static function readExif($exif)
	{
		$keep = array('orientation' => 1, 'artist' => '', 'copyright' => '');
		$order = substr($exif, 0, 4);
		if ($order === "II*\0")
			list($short, $long) = array('v', 'V');
		elseif ($order === "MM\0*")
			list($short, $long) = array('n', 'N');
		else
			return $keep;

		$length = strlen($exif);
		$at = $length >= 8 ? unpack($long, substr($exif, 4, 4))[1] : 0;
		if ($at < 8 || $at + 2 > $length)
			return $keep;

		$rows = unpack($short, substr($exif, $at, 2))[1];
		for ($row = $at + 2; $rows > 0 && $row + 12 <= $length; $rows--, $row += 12) {
			$tag = unpack($short . 'tag/' . $short . 'type/' . $long . 'count', substr($exif, $row, 8));
			if ($tag['tag'] === 0x0112 && $tag['type'] === 3) {
				$value = unpack($short, substr($exif, $row + 8, 2))[1];
				if ($value >= 1 && $value <= 8)
					$keep['orientation'] = $value;
			} elseif (($tag['tag'] === 0x013b || $tag['tag'] === 0x8298) && $tag['type'] === 2 && $tag['count'] <= self::LONGEST_LINE) {
				$from = $tag['count'] > 4 ? unpack($long, substr($exif, $row + 8, 4))[1] : $row + 8;
				if ($from < 8 || $from + $tag['count'] > $length)
					continue;
				$lines = explode("\0", substr($exif, $from, $tag['count'])); // copyright may have two: photographer and editor
				$keep[$tag['tag'] === 0x013b ? 'artist' : 'copyright'] = rtrim(implode("\0", array_slice($lines, 0, $tag['tag'] === 0x013b ? 1 : 2)), "\0 ");
			}
		}

		return $keep;
	}

	/** A block with only the notes that stay, or an empty text if there are none. */
	private static function writeExif($keep)
	{
		$rows = array();
		if ($keep['orientation'] > 1)
			$rows[] = array(0x0112, 3, 1, pack('vv', $keep['orientation'], 0));
		if ($keep['artist'] !== '')
			$rows[] = array(0x013b, 2, strlen($keep['artist']) + 1, $keep['artist'] . "\0");
		if ($keep['copyright'] !== '')
			$rows[] = array(0x8298, 2, strlen($keep['copyright']) + 1, $keep['copyright'] . "\0");
		if (!$rows)
			return '';

		$out = "II*\0" . pack('Vv', 8, count($rows));
		$long = '';
		$behind = 8 + 2 + 12 * count($rows) + 4;
		foreach ($rows as $row) {
			list($tag, $type, $count, $value) = $row;
			if (strlen($value) > 4) {
				$place = pack('V', $behind + strlen($long));
				$long .= $value . (strlen($value) % 2 ? "\0" : '');
				$value = $place;
			}
			$out .= pack('vvV', $tag, $type, $count) . str_pad($value, 4, "\0");
		}

		return $out . "\0\0\0\0" . $long;
	}

	/** IPTC's word for a picture that AI made or changed, from XMP or from Content Credentials. */
	private static function aiSource($marks)
	{
		foreach ($marks as $text) {
			if (strpos($text, 'digitalsourcetype/compositeWithTrainedAlgorithmicMedia') !== false)
				return 'compositeWithTrainedAlgorithmicMedia';
			if (strpos($text, 'digitalsourcetype/trainedAlgorithmicMedia') !== false)
				return 'trainedAlgorithmicMedia';
		}
		return null;
	}

	private static function xmp($source)
	{
		return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" '
			. 'Iptc4xmpExt:DigitalSourceType="http://cv.iptc.org/newscodes/digitalsourcetype/' . $source . '"/></rdf:RDF></x:xmpmeta>';
	}

	private static function segment($data)
	{
		return "\xff\xe1" . pack('n', strlen($data) + 2) . $data;
	}

	private static function chunk($name, $data)
	{
		return pack('N', strlen($data)) . $name . $data . pack('N', crc32($name . $data));
	}
}
