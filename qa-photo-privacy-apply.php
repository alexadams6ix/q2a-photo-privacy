<?php

if (!defined('QA_VERSION')) {
	header('Location: ../../');
	exit;
}

// Not in the overrides file: Question2Answer gives every function in there another name.

/**
 * The photo without its notes, and upright if Question2Answer is going to shrink it: that is where the note about turning gets lost.
 * Null if there is nothing to do or the file is no JPEG or PNG.
 */
function qa_photo_privacy_apply($imagedata, $maxwidth, $maxheight)
{
	require_once QA_INCLUDE_DIR . 'util/image.php';

	$clean = qa_opt('photo_privacy_clean') ? qa_photo_cleaner::clean($imagedata) : null;
	$orientation = qa_opt('photo_privacy_turn') && qa_has_gd_image() ? qa_photo_cleaner::orientation($imagedata) : 1;
	if ($orientation === 1 || !isset($maxwidth) && !isset($maxheight))
		return $clean;

	$size = @getimagesizefromstring($imagedata);
	if (!is_array($size))
		return $clean;

	list($width, $height) = $size;
	$sideways = $orientation >= 5;
	$newwidth = $sideways ? $height : $width; // as people see it
	$newheight = $sideways ? $width : $height;
	$shrinks = qa_image_constrain($newwidth, $newheight, isset($maxwidth) ? $maxwidth : $newwidth, isset($maxheight) ? $maxheight : $newheight);
	if (!$shrinks && (!isset($maxwidth) || $width <= $maxwidth) && (!isset($maxheight) || $height <= $maxheight))
		return $clean;

	$image = @imagecreatefromstring($imagedata);
	if ($image === false)
		return $clean;

	// shrink first: turning the small picture needs little memory
	qa_gd_image_resize($image, (int)max(1, $sideways ? $newheight : $newwidth), (int)max(1, $sideways ? $newwidth : $newheight));
	$image = $image ? qa_photo_cleaner::turn($image, $orientation) : null;

	return $image ? qa_gd_image_jpeg($image) : $clean;
}
