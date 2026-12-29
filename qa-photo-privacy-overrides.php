<?php

if (!defined('QA_VERSION')) {
	header('Location: ../../');
	exit;
}

/**
 * Pictures and other files in posts: clean and turn the photo before Question2Answer looks at it.
 */
function qa_upload_file($localfilename, $sourcefilename, $maxfilesize = null, $onlyimage = false, $imagemaxwidth = null, $imagemaxheight = null)
{
	require_once QA_INCLUDE_DIR . 'app/users.php';
	require_once QA_INCLUDE_DIR . 'app/limits.php';

	$photo = null;
	$filesize = @filesize($localfilename);
	$maxupload = isset($maxfilesize) ? min($maxfilesize, qa_get_max_upload_size()) : qa_get_max_upload_size();

	// Question2Answer refuses these itself, so they aren't worth the work
	if ($filesize > 0 && $filesize <= $maxupload && qa_user_permit_error(null, QA_LIMIT_UPLOADS) === false)
		$photo = qa_photo_privacy_apply(file_get_contents($localfilename), $imagemaxwidth, $imagemaxheight);

	$cleanfilename = isset($photo) ? tempnam(sys_get_temp_dir(), 'qa-photo') : false;
	if ($cleanfilename !== false && file_put_contents($cleanfilename, $photo) === strlen($photo))
		$localfilename = $cleanfilename;

	$result = qa_upload_file_base($localfilename, $sourcefilename, $maxfilesize, $onlyimage, $imagemaxwidth, $imagemaxheight);

	if ($cleanfilename !== false)
		unlink($cleanfilename);

	return $result;
}


/**
 * Profile pictures: Question2Answer makes a new file of them, so only turning is left to do.
 */
function qa_set_user_avatar($userid, $imagedata, $oldblobid = null)
{
	$size = qa_opt('avatar_store_size');
	$photo = qa_photo_privacy_apply($imagedata, $size, $size);

	return qa_set_user_avatar_base($userid, isset($photo) ? $photo : $imagedata, $oldblobid);
}
