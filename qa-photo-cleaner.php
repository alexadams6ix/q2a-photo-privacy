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
	/** PNG chunks that change how the picture looks. Every other optional chunk goes. */
	const PNG_KEEP = array('tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'mDCv', 'cLLI', 'cLLi', 'bKGD', 'hIST', 'pHYs', 'sPLT', 'acTL', 'fcTL', 'fdAT');

	/** The longest author or copyright line that is kept, in bytes. */
	const LONGEST_LINE = 1000;

	/** The clean file, or null if this is no JPEG or PNG. */
	public static function clean($bytes)
	{
		$parts = self::split($bytes);
		if (!isset($parts))
			return null;

		list($type, $pieces, $exif, $marks) = $parts;
		$keep = self::readExif($exif);
		$ai = self::aiSource($marks);

		if ($type === 'jpg') {
			$new = '';
			if ($exifnew = self::writeExif($keep))
				$new .= self::segment("Exif\0\0" . $exifnew);
			if ($ai)
				$new .= self::segment("http://ns.adobe.com/xap/1.0/\0" . self::xmp($ai));

			// JFIF's own block has to come first, if there is one
			$first = isset($pieces[1]) && substr($pieces[1], 0, 2) === "\xff\xe0" ? 2 : 1;
			array_splice($pieces, $first, 0, array($new));
			return implode('', $pieces);
		}

		$new = '';
		if ($exifnew = self::writeExif($keep))
			$new .= self::chunk('eXIf', $exifnew);
		if ($ai)
			$new .= self::chunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . self::xmp($ai));

		array_splice($pieces, 2, 0, array($new)); // after the signature and IHDR
		return implode('', $pieces);
	}

	/** How the picture has to be turned: 1 (not at all) to 8, as EXIF counts. */
	public static function orientation($bytes)
	{
		$parts = self::split($bytes);
		if (!isset($parts))
			return 1;

		$keep = self::readExif($parts[2]);
		return $keep['orientation'];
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

	/** @return array|null type, the pieces that stay, the EXIF block, and the texts that may say "made with AI" */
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
		$pieces = array("\xff\xd8");
		$exif = $xmp = $credentials = '';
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
				$pieces[] = "\xff\xd9";
				return $scans ? array('jpg', $pieces, $exif, array($xmp, $credentials)) : null; // what follows the end goes
			}
			if ($at + 4 > $length)
				break;

			$size = unpack('n', substr($bytes, $at + 2, 2))[1];
			$next = $at + 2 + $size;
			if ($size < 2 || $next > $length)
				break;

			if ($marker >= 0xe0 && $marker <= 0xef || $marker === 0xfe) {
				$data = substr($bytes, $at + 4, $size - 2);
				if ($marker === 0xe1 && $exif === '' && strncmp($data, "Exif\0", 5) === 0)
					$exif = (string)substr($data, 6);
				elseif ($marker === 0xe1 && strncmp($data, 'http://ns.adobe.com/', 20) === 0)
					$xmp .= $data;
				elseif ($marker === 0xeb)
					$credentials .= $data;

				$stays = $marker === 0xe0 && strncmp($data, "JFIF\0", 5) === 0
					|| $marker === 0xe2 && strncmp($data, "ICC_PROFILE\0", 12) === 0
					|| $marker === 0xee && strncmp($data, 'Adobe', 5) === 0;
				if ($stays)
					$pieces[] = $marker === 0xe0 ? "\xff\xe0" . pack('n', 16) . substr($data, 0, 12) . "\0\0" : substr($bytes, $at, $next - $at);
				$at = $next;
				continue;
			}

			if ($marker === 0xda) { // the picture itself: up to the next marker that is no restart
				$scans = true;
				while (true) {
					$next = strpos($bytes, "\xff", $next);
					if ($next === false || $next + 1 >= $length) { // cut off, as browsers accept it too
						$pieces[] = substr($bytes, $at);
						$at = $length;
						break;
					}
					$after = ord($bytes[$next + 1]);
					if ($after === 0 || $after >= 0xd0 && $after <= 0xd7) {
						$next += 2;
						continue;
					}
					if ($after === 0xff) {
						$next++;
						continue;
					}
					$pieces[] = substr($bytes, $at, $next - $at);
					$at = $next;
					break;
				}
				continue;
			}

			$pieces[] = substr($bytes, $at, $next - $at);
			$at = $next;
		}

		return $scans ? array('jpg', $pieces, $exif, array($xmp, $credentials)) : null;
	}

	private static function splitPng($bytes)
	{
		$length = strlen($bytes);
		$pieces = array(substr($bytes, 0, 8));
		$exif = $xmp = $credentials = '';
		$data = false;
		$at = 8;

		while ($at + 12 <= $length) {
			$size = unpack('N', substr($bytes, $at, 4))[1];
			$name = substr($bytes, $at + 4, 4);
			if (($at === 8) !== ($name === 'IHDR'))
				return null;
			if ($size > $length - $at - 12) { // cut off
				if ($name === 'IDAT')
					$pieces[] = substr($bytes, $at);
				break;
			}

			$chunk = substr($bytes, $at, $size + 12);
			if ($name === 'eXIf')
				$exif = substr($chunk, 8, $size);
			elseif ($name === 'iTXt' && strncmp(substr($chunk, 8, 18), "XML:com.adobe.xmp\0", 18) === 0)
				$xmp .= self::pngText(substr($chunk, 26, $size - 18));
			elseif ($name === 'caBX')
				$credentials .= substr($chunk, 8, $size);

			if (ord($name[0]) < 97 || in_array($name, self::PNG_KEEP, true)) // a capital letter: the picture needs it
				$pieces[] = $chunk;
			if ($name === 'IEND')
				return array('png', $pieces, $exif, array($xmp, $credentials));
			$data = $data || $name === 'IDAT';
			$at += $size + 12;
		}

		return $data ? array('png', $pieces, $exif, array($xmp, $credentials)) : null;
	}

	/** The text of an iTXt chunk, after its keyword. */
	private static function pngText($data)
	{
		$parts = explode("\0", (string)substr($data, 2), 3); // language, translated keyword, text
		$text = isset($parts[2]) ? $parts[2] : '';
		return substr($data, 0, 1) === "\1" ? (string)@gzuncompress($text, 1000000) : $text;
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
		$at = $length >= 8 ? unpack($long, substr($exif, 4, 4))[1] : $length;
		if ($at + 2 > $length)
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
				if ($from + $tag['count'] <= $length)
					$keep[$tag['tag'] === 0x013b ? 'artist' : 'copyright'] = rtrim(substr($exif, $from, $tag['count']), "\0 ");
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
