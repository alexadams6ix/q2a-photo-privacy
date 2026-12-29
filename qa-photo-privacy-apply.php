<?php

if (!defined('QA_VERSION')) {
	header('Location: ../../');
	exit;
}

// Not in the overrides file: Question2Answer gives every function in there another name.

/**
 * The photo without its notes, and upright if Question2Answer is going to make a new file of it: that is where the note about turning
 * gets lost. It does so with photos over the limits, and with profile pictures always ($newfile).
 * Null if there is nothing to do or the file is no JPEG or PNG.
 */
function qa_photo_privacy_apply($imagedata, $maxwidth, $maxheight, $newfile = false)
{
	require_once QA_INCLUDE_DIR . 'util/image.php';

	$clean = qa_photo_cleaner::clean($imagedata, $orientation);
	if (!qa_opt('photo_privacy_clean'))
		$clean = null;
	if ($orientation === 1 || !isset($maxwidth) && !isset($maxheight) || !qa_opt('photo_privacy_turn') || !qa_has_gd_image())
		return $clean;

	$size = @getimagesizefromstring($imagedata);
	if (!is_array($size))
		return $clean;

	list($width, $height) = $size;
	$sideways = $orientation >= 5;
	$newwidth = $sideways ? $height : $width; // as people see it
	$newheight = $sideways ? $width : $height;
	$shrinks = qa_image_constrain($newwidth, $newheight, isset($maxwidth) ? $maxwidth : $newwidth, isset($maxheight) ? $maxheight : $newheight);
	$fits = (!isset($maxwidth) || $width <= $maxwidth) && (!isset($maxheight) || $height <= $maxheight); // as it lies in the file
	if (!$newfile && $fits && (!$shrinks || $size[2] === IMAGETYPE_PNG)) // turning would cost a PNG its clear background
		return $clean;

	$image = @imagecreatefromstring($imagedata);
	if ($image === false)
		return $clean;

	// shrink first: turning the small picture needs little memory
	qa_gd_image_resize($image, (int)max(1, $sideways ? $newheight : $newwidth), (int)max(1, $sideways ? $newwidth : $newheight));
	$image = $image ? qa_photo_cleaner::turn($image, $orientation) : null;

	return $image ? qa_gd_image_jpeg($image) : $clean;
}
