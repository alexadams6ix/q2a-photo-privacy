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
	if ($filesize > 0 && $filesize <= $maxupload && qa_user_permit_error(null, QA_LIMIT_UPLOADS) === false) {
		$bytes = file_get_contents($localfilename);
		if (preg_match('/\.(png|gif|jpe?g)$/i', $sourcefilename)) // it shrinks only files with these names
			$photo = qa_photo_privacy_apply($bytes, $imagemaxwidth, $imagemaxheight);
		if (!isset($photo) || strlen($photo) > $maxupload)
			$photo = qa_photo_privacy_apply($bytes, null, null);
		unset($bytes);
	}

	if (isset($photo)) {
		$localfilename = tempnam(sys_get_temp_dir(), 'qa-photo');
		register_shutdown_function(function () use ($localfilename) {
			if ($localfilename !== false && is_file($localfilename))
				unlink($localfilename);
		});
		if ($localfilename === false || file_put_contents($localfilename, $photo) !== strlen($photo))
			return array('error' => qa_lang('main/general_error')); // better no photo than one with its GPS position
		unset($photo);
	}

	return qa_upload_file_base($localfilename, $sourcefilename, $maxfilesize, $onlyimage, $imagemaxwidth, $imagemaxheight);
}


/**
 * Profile pictures: Question2Answer makes a new file of each one, small ones too, so only turning is left to do.
 */
function qa_set_user_avatar($userid, $imagedata, $oldblobid = null)
{
	$size = qa_opt('avatar_store_size');
	$photo = qa_photo_privacy_apply($imagedata, $size, $size, true);

	return qa_set_user_avatar_base($userid, isset($photo) ? $photo : $imagedata, $oldblobid);
}
