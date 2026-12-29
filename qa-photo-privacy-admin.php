<?php

if (!defined('QA_VERSION')) {
	header('Location: ../../');
	exit;
}

class qa_photo_privacy_admin
{
	private $options = array(
		'photo_privacy_clean' => 'Take the GPS position, the camera and all other notes out of uploaded JPEG and PNG files',
		'photo_privacy_turn' => 'Turn sideways photos upright when Question2Answer shrinks them (also profile pictures)',
	);

	public function option_default($option)
	{
		return isset($this->options[$option]) ? 1 : null;
	}

	public function admin_form(&$qa_content)
	{
		$saved = qa_clicked('photo_privacy_save');
		$fields = array();

		foreach ($this->options as $option => $label) {
			if ($saved)
				qa_opt($option, (int)qa_post_text($option . '_field'));

			$fields[] = array(
				'label' => $label,
				'type' => 'checkbox',
				'value' => qa_opt($option),
				'tags' => 'name="' . $option . '_field"',
			);
		}

		require_once QA_INCLUDE_DIR . 'util/image.php';
		$fields[] = array(
			'type' => 'static',
			'note' => 'Photos that are already on your site stay as they are. Kept on purpose: author, copyright, the colour profile, and the note that a picture was made with AI. '
				. 'When Question2Answer shrinks a picture, it drops these as well.'
				. (qa_has_gd_image() ? '' : ' Turning needs PHP\'s GD extension, which is missing here.'),
		);

		return array(
			'ok' => $saved ? 'Photo Privacy settings saved' : null,
			'fields' => $fields,
			'buttons' => array(
				array(
					'label' => 'Save Changes',
					'tags' => 'name="photo_privacy_save"',
				),
			),
		);
	}
}
